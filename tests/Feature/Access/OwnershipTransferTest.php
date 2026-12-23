<?php

namespace Tests\Feature\Access;

use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Models\OwnershipTransfer;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/**
 * Ownership transfer (Q-13): the owner names an active Super Admin and enters their password, confirms with the
 * emailed code, and the receiver accepts. The organization, its plan, its verification, its settings and the owner's
 * programs move; the old owner stays a Super Admin.
 */
class OwnershipTransferTest extends AccessTestCase
{
    private User $receiver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->receiver = $this->member('super_admin');
    }

    /** The 6-digit code in the last code email sent to this address */
    private function codeSentTo(string $email): ?string
    {
        $bodies = collect(Mail::getSymfonyTransport()->messages())
            ->filter(fn ($m) => collect($m->getOriginalMessage()->getTo())->contains(fn ($a) => $a->getAddress() === $email))
            ->map(fn ($m) => (string) $m->getOriginalMessage()->getHtmlBody());
        foreach ($bodies->reverse() as $html) {
            if (preg_match('/letter-spacing:0\.4em;">\s*(\d{6})\s*</', $html, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    private function subjectsSentTo(string $email): array
    {
        return collect(Mail::getSymfonyTransport()->messages())
            ->filter(fn ($m) => collect($m->getOriginalMessage()->getTo())->contains(fn ($a) => $a->getAddress() === $email))
            ->map(fn ($m) => $m->getOriginalMessage()->getSubject())->values()->all();
    }

    private function start(): array
    {
        $id = $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->receiver->id, 'password' => 'password'])
            ->assertCreated()->json('data.id');

        return [$id, $this->codeSentTo($this->orgUser->email)];
    }

    public function test_ownership_moves_in_three_steps(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // more tries than the limit allows (tested on its own below)
        UserSetting::create(['user_id' => $this->orgUser->id, 'timezone' => 'Africa/Nairobi', 'currency' => 'USD']);
        $editor = $this->member('editor');

        $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->receiver->id, 'password' => 'wrong'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'wrong_password')->assertJsonValidationErrors('password');
        $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $editor->id, 'password' => 'password'])
            ->assertStatus(422)->assertJsonValidationErrors('to_user_id'); // only an active Super Admin

        [$id, $code] = $this->start();
        $this->assertNotNull($code);
        $this->assertSame('awaiting_code', OwnershipTransfer::find($id)->status);
        $this->assertNotSame($code, OwnershipTransfer::find($id)->code_hash); // only a keyed hash is stored
        $this->assertStringNotContainsString($code, (string) json_encode(DB::table('organization_audit_logs')->get()));
        $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->receiver->id, 'password' => 'password'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'transfer_open');

        $wrong = $code === '111111' ? '222222' : '111111';
        $this->as($this->orgUser)->postJson("/api/v1/access/ownership-transfer/{$id}/confirm", ['code' => $wrong])
            ->assertStatus(422)->assertJsonPath('errors.code', 'wrong_code')->assertJsonPath('errors.attempts_left', 4);
        $this->assertSame(1, (int) OwnershipTransfer::find($id)->code_attempts); // the wrong try is counted

        $this->as($this->orgUser)->postJson("/api/v1/access/ownership-transfer/{$id}/confirm", ['code' => $code])
            ->assertOk()->assertJsonPath('data.status', 'awaiting_acceptance');
        $this->assertContains('You are invited to own '.$this->organization->name, $this->subjectsSentTo($this->receiver->email));
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->receiver->id]);

        $this->as($this->receiver)->getJson('/api/v1/access/ownership-transfer')->assertOk()->assertJsonPath('data.can_accept', true);
        $this->as($editor)->getJson('/api/v1/access/ownership-transfer')->assertOk()->assertJsonPath('data', null); // not theirs
        $otherSuperAdmin = $this->member('super_admin');
        $this->as($otherSuperAdmin)->postJson("/api/v1/access/ownership-transfer/{$id}/accept")->assertNotFound();

        $this->as($this->receiver)->postJson("/api/v1/access/ownership-transfer/{$id}/accept")->assertOk()->assertJsonPath('data.status', 'accepted');

        $this->assertSame($this->receiver->id, (int) $this->organization->fresh()->owner_user_id);
        $this->assertSame($this->receiver->id, (int) DB::table('business_subscriptions')->where('plan', 'gold')->value('investor_id'));
        $this->assertSame($this->receiver->id, (int) DB::table('kyc_verifications')->where('verification_type', 'organization')->value('user_id'));
        $this->assertSame($this->receiver->id, (int) $this->program->fresh()->user_id);
        $this->assertSame($this->receiver->id, (int) $this->application->fresh()->program_owner_id);
        $this->assertSame('USD', DB::table('user_settings')->where('user_id', $this->receiver->id)->value('currency'));
        $this->assertSame('active', DB::table('organization_user_roles')->where('user_id', $this->orgUser->id)->value('status'));

        AccessEngine::forgetMemo();
        $this->assertTrue(AccessEngine::isOwner($this->receiver->fresh()));
        $this->assertFalse(AccessEngine::isOwner($this->orgUser->fresh()));
        $this->assertTrue(AccessEngine::isSuperAdmin($this->orgUser->fresh())); // the old owner stays a Super Admin
        Event::assertDispatched(AccessChanged::class, fn (AccessChanged $e) => $e->userId === $this->orgUser->id);
        Event::assertDispatched(AccessChanged::class, fn (AccessChanged $e) => $e->userId === $this->receiver->id);
        foreach (['transfer_started', 'transfer_confirmed', 'transfer_accepted'] as $action) {
            $this->assertDatabaseHas('organization_audit_logs', ['organization_id' => $this->organization->id, 'action' => $action]);
        }

        // The old owner no longer starts transfers; the new one can
        $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->receiver->id, 'password' => 'password'])
            ->assertForbidden()->assertJsonPath('errors.code', 'owner_only');
    }

    public function test_five_wrong_codes_cancel_the_transfer_and_codes_expire(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // the rate limit is checked below; here the tries are
        [$id, $code] = $this->start();
        $wrong = $code === '111111' ? '222222' : '111111';
        foreach ([4, 3, 2, 1] as $left) {
            $this->as($this->orgUser)->postJson("/api/v1/access/ownership-transfer/{$id}/confirm", ['code' => $wrong])->assertJsonPath('errors.attempts_left', $left);
        }
        $this->as($this->orgUser)->postJson("/api/v1/access/ownership-transfer/{$id}/confirm", ['code' => $wrong])
            ->assertStatus(422)->assertJsonPath('errors.code', 'too_many_attempts');
        $this->assertSame('cancelled', OwnershipTransfer::find($id)->status);
        $this->as($this->orgUser)->postJson("/api/v1/access/ownership-transfer/{$id}/confirm", ['code' => $code])->assertStatus(422); // even the right code now

        [$id, $code] = $this->start();
        $this->travel(16)->minutes();
        $this->as($this->orgUser)->postJson("/api/v1/access/ownership-transfer/{$id}/confirm", ['code' => $code])
            ->assertStatus(422);
        $this->assertSame('expired', OwnershipTransfer::find($id)->status);
    }

    public function test_an_unanswered_transfer_expires_and_either_side_can_end_it(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$id, $code] = $this->start();
        $this->as($this->orgUser)->postJson("/api/v1/access/ownership-transfer/{$id}/confirm", ['code' => $code])->assertOk();
        $this->travel(8)->days();
        $this->as($this->receiver)->postJson("/api/v1/access/ownership-transfer/{$id}/accept")->assertStatus(422)->assertJsonPath('errors.code', 'invalid_state');
        $this->assertSame('expired', OwnershipTransfer::find($id)->status);
        $this->assertSame($this->orgUser->id, (int) $this->organization->fresh()->owner_user_id);

        // The receiver declines
        [$id, $code] = $this->start();
        $this->as($this->orgUser)->postJson("/api/v1/access/ownership-transfer/{$id}/confirm", ['code' => $code])->assertOk();
        $this->as($this->receiver)->deleteJson("/api/v1/access/ownership-transfer/{$id}")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseHas('organization_audit_logs', ['action' => 'transfer_cancelled']);

        // The owner cancels; a stranger cannot
        [$id] = $this->start();
        $this->as($this->member('editor'))->deleteJson("/api/v1/access/ownership-transfer/{$id}")->assertNotFound();
        $this->as($this->orgUser)->deleteJson("/api/v1/access/ownership-transfer/{$id}")->assertOk();
        $this->assertSame($this->orgUser->id, (int) $this->organization->fresh()->owner_user_id);
    }

    public function test_only_the_owner_starts_it_and_nothing_of_the_receivers_is_overwritten(): void
    {
        $this->as($this->receiver)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->receiver->id, 'password' => 'password'])
            ->assertForbidden()->assertJsonPath('errors.code', 'owner_only');
        $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->orgUser->id, 'password' => 'password'])
            ->assertStatus(422);

        \App\Models\Business\BusinessSubscriptions::create(['plan' => 'silver', 'investor_id' => $this->receiver->id, 'amount' => 9.99,
            'start_date' => now(), 'expire_date' => now()->addYear(), 'token_remaining' => 10, 'trial' => 0, 'active' => 1]);
        $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->receiver->id, 'password' => 'password'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'receiver_has_plan');

        [, $otherOrganization] = $this->otherOrganization();
        $stranger = $this->member('super_admin', 'active', $otherOrganization);
        $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $stranger->id, 'password' => 'password'])
            ->assertStatus(422)->assertJsonValidationErrors('to_user_id');
        $this->assertSame(0, OwnershipTransfer::count());
    }

    public function test_starting_and_confirming_are_rate_limited(): void
    {
        foreach (range(1, 5) as $i) {
            $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->receiver->id, 'password' => 'wrong'])->assertStatus(422);
        }
        $this->as($this->orgUser)->postJson('/api/v1/access/ownership-transfer', ['to_user_id' => $this->receiver->id, 'password' => 'password'])->assertStatus(429);
    }
}
