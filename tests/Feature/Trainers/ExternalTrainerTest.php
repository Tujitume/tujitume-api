<?php

namespace Tests\Feature\Trainers;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationProvider;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerContract;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Services\TrainerService;

/**
 * External trainers (Q-03 b, Q-05, D-017): invited by email, accepted with a service provider account, linked to the
 * organization's provider list, and their own side (my/trainer): profile, availability, assignments, deliverables and
 * contracts, nothing else of the organization.
 */
class ExternalTrainerTest extends TrainersTestCase
{
    private function inviteToken(string $email, ?string $name = null): array
    {
        [$trainer, $token] = app(TrainerService::class)->invite($this->orgUser, (int) $this->organization->id, $email, $name, ['headline' => 'Marketing']);

        return [$trainer, $token];
    }

    public function test_inviting_an_email_without_an_account_then_accepting_with_a_new_provider_account(): void
    {
        $this->as($this->orgUser)->postJson('/api/v1/trainers/invite', ['email' => 'wanjiru@example.com', 'name' => 'Wanjiru', 'topics' => ['Branding']])
            ->assertCreated()->assertJsonPath('data.status', 'invited')->assertJsonPath('data.name', 'Wanjiru');
        $this->assertSame(['old' => null, 'new' => 'wanjiru@example.com'], $this->auditChanges('trainer_invited')['email']);
        $trainer = Trainer::where('invite_email', 'wanjiru@example.com')->firstOrFail();
        $this->assertNull($trainer->user_id);
        $this->assertNotNull($trainer->invite_token_hash);

        // Inviting again gives a new link, not a second record
        [, $token] = $this->inviteToken('Wanjiru@Example.com');
        $this->assertSame(1, Trainer::where('invite_email', 'wanjiru@example.com')->count());

        // She creates a service provider account and accepts with the emailed link
        $provider = User::factory()->create(['user_type_id' => 3, 'email' => 'wanjiru@example.com']);
        $this->as($provider)->getJson('/api/v1/my/trainer')->assertOk()->assertJsonCount(1, 'data.invitations')
            ->assertJsonPath('data.invitations.0.organization.id', (int) $this->organization->id);
        $this->as($provider)->postJson('/api/v1/my/trainer/invitations/accept', ['token' => $token])->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.topics', ['Branding']);

        $this->assertTrue(OrganizationProvider::has((int) $this->organization->id, (int) $provider->id), 'linked to the provider list');
        $this->assertSame(['old' => 'invited', 'new' => 'active'], $this->auditChanges('trainer_invite_accepted')['status']);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->orgUser->id, 'link' => 'dashboard.programOrg.trainers']);
        $this->as($provider)->getJson('/api/v1/my/trainer')->assertJsonCount(1, 'data.items')->assertJsonCount(0, 'data.invitations');

        // The link works once
        $other = $this->provider(false);
        $this->as($other)->postJson('/api/v1/my/trainer/invitations/accept', ['token' => $token])->assertNotFound();
    }

    public function test_an_existing_provider_is_told_in_app_and_accepts_from_their_page(): void
    {
        $provider = $this->provider(false, 'otieno@example.com');
        $this->as($this->orgUser)->postJson('/api/v1/trainers/invite', ['email' => 'otieno@example.com'])->assertCreated();
        $trainer = Trainer::where('invite_email', 'otieno@example.com')->firstOrFail();
        $this->assertSame((int) $provider->id, (int) $trainer->user_id);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $provider->id, 'link' => 'dashboard.serviceProvider.trainerWork']);

        // Someone else cannot accept it by id
        $stranger = $this->provider(false);
        $this->as($stranger)->postJson('/api/v1/my/trainer/invitations/accept', ['trainer_id' => $trainer->id])->assertNotFound();
        $this->as($stranger)->postJson("/api/v1/my/trainer/invitations/{$trainer->id}/decline")->assertNotFound();

        $this->as($provider)->postJson('/api/v1/my/trainer/invitations/accept', ['trainer_id' => $trainer->id])->assertOk();
        $this->assertSame('active', $trainer->fresh()->status);
    }

    public function test_invitation_safeguards(): void
    {
        // Another kind of account cannot be an external trainer
        $this->as($this->orgUser)->postJson('/api/v1/trainers/invite', ['email' => $this->applicantUser->email])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_a_provider');

        // An entrepreneur account with the invited email cannot accept
        [$trainer, $token] = $this->inviteToken('later@example.com');
        $entrepreneur = User::factory()->create(['user_type_id' => 1]);
        $this->as($entrepreneur)->postJson('/api/v1/my/trainer/invitations/accept', ['token' => $token])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_a_provider');

        // Expired
        $trainer->update(['invite_expires_at' => now()->subDay()]);
        $this->as($this->provider(false))->postJson('/api/v1/my/trainer/invitations/accept', ['token' => $token])
            ->assertStatus(422)->assertJsonPath('errors.code', 'invite_expired');

        // Resend gives a new link and a new expiry
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/resend-invite")->assertOk();
        $this->assertTrue($trainer->fresh()->invite_expires_at->isFuture());
        // Not for an accepted trainer
        $active = $this->externalTrainer();
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$active->id}/resend-invite")->assertStatus(422)->assertJsonPath('errors.code', 'not_invited');
        // Already a trainer
        $this->as($this->orgUser)->postJson('/api/v1/trainers/invite', ['email' => $active->user->email])
            ->assertStatus(422)->assertJsonPath('errors.code', 'already_trainer');
        // Work waits for acceptance
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/assignments", ['program_id' => $this->program->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_active');
    }

    public function test_declining(): void
    {
        $provider = $this->provider(false, 'decline@example.com');
        [$trainer] = $this->inviteToken('decline@example.com');
        $this->as($provider)->postJson("/api/v1/my/trainer/invitations/{$trainer->id}/decline")->assertOk();
        $this->assertSame('declined', $trainer->fresh()->status);
        $this->assertSame(['old' => 'invited', 'new' => 'declined'], $this->auditChanges('trainer_invite_declined')['status']);
        $this->assertFalse(OrganizationProvider::has((int) $this->organization->id, (int) $provider->id));
        // They can be invited again
        $this->as($this->orgUser)->postJson('/api/v1/trainers/invite', ['email' => 'decline@example.com'])->assertCreated();
        $this->assertSame('invited', $trainer->fresh()->status);
    }

    public function test_the_trainer_sees_only_their_own_side(): void
    {
        $provider = $this->provider();
        $trainer = $this->externalTrainer($provider);
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/assignments", ['program_id' => $this->program->id, 'role' => 'co_facilitator'])->assertCreated();
        $this->assertDatabaseHas('notifications', ['receiver_id' => $provider->id, 'link' => 'dashboard.serviceProvider.trainerWork']);
        TrainerContract::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'title' => 'Draft fee', 'fee_amount' => 100, 'currency' => 'KES', 'basis' => 'fixed', 'status' => 'draft']);
        TrainerContract::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'title' => 'Workshop fee', 'fee_amount' => 25000, 'currency' => 'KES', 'basis' => 'per_day', 'status' => 'active', 'notes' => 'internal note']);

        $this->as($provider)->getJson("/api/v1/my/trainer/{$trainer->id}")->assertOk()
            ->assertJsonPath('data.assignments.0.role', 'co_facilitator')
            ->assertJsonPath('data.organization.id', (int) $this->organization->id);
        $contracts = $this->as($provider)->getJson("/api/v1/my/trainer/{$trainer->id}/contracts")->assertOk()->json('data.items');
        $this->assertSame(['Workshop fee'], array_column($contracts, 'title'), 'drafts are hidden');
        $this->assertArrayNotHasKey('notes', $contracts[0], 'staff notes are not shown');

        // Their profile and availability
        $this->as($provider)->patchJson("/api/v1/my/trainer/{$trainer->id}", ['bio' => 'I teach marketing.', 'expertise' => ['Marketing'], 'status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.expertise', ['Marketing'])->assertJsonPath('data.status', 'active');
        $this->as($provider)->putJson("/api/v1/my/trainer/{$trainer->id}/availability", ['timezone' => 'Africa/Kampala', 'slots' => [['weekday' => 2, 'starts_at' => '09:00', 'ends_at' => '12:00']]])
            ->assertOk()->assertJsonPath('data.timezone', 'Africa/Kampala')->assertJsonPath('data.slots.0.weekday', 2);
        $this->assertSame($provider->id, $this->auditRow('trainer_availability_updated')->actor_user_id);

        // Nothing of the organization's staff side
        $this->as($provider)->getJson('/api/v1/trainers')->assertNotFound();
        $this->as($provider)->getJson("/api/v1/trainers/{$trainer->id}")->assertNotFound();

        // Another person's record is not found
        $other = $this->externalTrainer();
        $this->as($provider)->getJson("/api/v1/my/trainer/{$other->id}")->assertNotFound();
        $this->as($provider)->getJson("/api/v1/my/trainer/{$other->id}/deliverables")->assertNotFound();

        // The module switched off for the organization: hidden
        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'trainers', false, null);
        $this->as($provider)->getJson("/api/v1/my/trainer/{$trainer->id}")->assertNotFound();
        $this->as($provider)->getJson('/api/v1/my/trainer')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_deliverables_submitted_by_the_trainer_and_reviewed_by_staff(): void
    {
        $provider = $this->provider();
        $trainer = $this->externalTrainer($provider);
        $id = $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/deliverables", [
            'title' => 'Session report', 'due_on' => now()->addDays(3)->toDateString(), 'program_id' => $this->program->id,
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('notifications', ['receiver_id' => $provider->id]);

        // Staff cannot review before submission; the trainer must send something
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/deliverables/{$id}/review", ['decision' => 'accept'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_submitted');
        $this->as($provider)->postJson("/api/v1/my/trainer/{$trainer->id}/deliverables/{$id}/submit", [])->assertStatus(422);
        // A file while uploads are off (no virus scanner, Q-17)
        $this->as($provider)->post("/api/v1/my/trainer/{$trainer->id}/deliverables/{$id}/submit", [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('report.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('errors.code', 'uploads_off');

        $this->as($provider)->postJson("/api/v1/my/trainer/{$trainer->id}/deliverables/{$id}/submit", ['submission_url' => 'https://docs.example.com/report'])
            ->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.submission.on_time', true);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->orgUser->id, 'link' => 'dashboard.programOrg.trainers']);
        $this->as($provider)->postJson("/api/v1/my/trainer/{$trainer->id}/deliverables/{$id}/submit", ['submission_url' => 'https://x.example.com'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'already_submitted');

        // Returning needs a comment
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/deliverables/{$id}/review", ['decision' => 'return'])->assertStatus(422);
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/deliverables/{$id}/review", ['decision' => 'return', 'comment' => 'Add the attendance list.'])
            ->assertOk()->assertJsonPath('data.status', 'returned');
        $this->assertSame(['old' => 'submitted', 'new' => 'returned'], $this->auditChanges('trainer_deliverable_returned')['status']);
        $this->as($provider)->getJson("/api/v1/my/trainer/{$trainer->id}/deliverables")->assertJsonPath('data.items.0.review.comment', 'Add the attendance list.');

        $this->as($provider)->postJson("/api/v1/my/trainer/{$trainer->id}/deliverables/{$id}/submit", ['submission_note' => 'Attendance list added.'])->assertOk();
        $this->as($this->member('viewer'))->postJson("/api/v1/trainers/{$trainer->id}/deliverables/{$id}/review", ['decision' => 'accept'])->assertForbidden();
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/deliverables/{$id}/review", ['decision' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->assertSame(['old' => 'submitted', 'new' => 'accepted'], $this->auditChanges('trainer_deliverable_accepted')['status']);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('notifications')->where('receiver_id', $provider->id)->where('text', 'like', '%was accepted%')->count());
    }

    public function test_nobody_accepts_their_own_deliverable(): void
    {
        // The owner is also an internal trainer
        $trainer = $this->internalTrainer($this->orgUser);
        $deliverable = TrainerDeliverable::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'title' => 'Plan',
            'status' => 'submitted', 'submitted_at' => now(), 'created_by' => $this->orgUser->id]);
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/deliverables/{$deliverable->id}/review", ['decision' => 'accept'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'self_review');
        $this->as($this->member('super_admin'))->postJson("/api/v1/trainers/{$trainer->id}/deliverables/{$deliverable->id}/review", ['decision' => 'accept'])->assertOk();

        // The internal trainer reaches their own side too, while still on the team
        $this->as($this->orgUser)->getJson("/api/v1/my/trainer/{$trainer->id}")->assertOk();
    }

    public function test_an_internal_trainer_whose_membership_ended_loses_their_side(): void
    {
        $member = $this->member('viewer');
        $trainer = $this->internalTrainer($member);
        $this->as($member)->getJson("/api/v1/my/trainer/{$trainer->id}")->assertOk();
        \App\Models\Auth\OrganizationUserRole::where('user_id', $member->id)->update(['status' => 'revoked']);
        \App\Modules\Access\AccessEngine::forgetMemo();
        $this->as($member->fresh())->getJson("/api/v1/my/trainer/{$trainer->id}")->assertStatus(403);
    }
}
