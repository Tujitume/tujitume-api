<?php

use App\Models\Auth\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Programs\ProgramTestCase;

uses(ProgramTestCase::class);

function pendingItem($t, User $user, string $type): ?array
{
    Cache::flush();
    $res = $t->actingAs($user, 'sanctum')->getJson('/api/v1/pending-tasks?fresh=1');

    return collect($res->json('data.groups'))->flatMap(fn ($g) => $g['items'])->firstWhere('type', $type);
}

it('says who started the wait and since when for a checkpoint the owner must verify', function () {
    $this->application->update(['startup_name' => 'Duka Hub']);
    $submitted = now()->subDays(2)->startOfSecond();
    DB::table('m_e_checkpoints')->insert(['app_id' => $this->application->id, 'program_id' => $this->program->id, 'checkpoint_name' => 'Q1 report', 'type' => 'monitoring', 'status' => 'submitted', 'created_at' => $submitted, 'updated_at' => $submitted]);

    $item = pendingItem($this, $this->orgUser, 'owner.checkpoint');

    expect($item['by'])->toBe('Duka Hub');
    // It says which application it is about, so "View more" can show that application's activity
    expect($item['about'])->toBe('application:'.$this->application->id);
    expect(Carbon::parse($item['since'])->equalTo($submitted))->toBeTrue();
    expect($item['since'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/');
});

it('names the inviter on a team invitation', function () {
    $inviter = User::factory()->create(['user_type_id' => 4, 'first_name' => 'Owen', 'last_name' => 'Smith']);
    $invited = now()->subHours(5)->startOfSecond();
    DB::table('organization_user_roles')->insert(['organization_id' => $this->organization->id, 'user_id' => $this->applicantUser->id, 'role_id' => (\App\Models\Auth\Role::find(10002) ?? \App\Models\Auth\Role::forceCreate(['id' => 10002, 'name' => 'editor', 'access_types' => '[]']))->id,
        'status' => 'pending', 'invited_by_user_id' => $inviter->id, 'invited_at' => $invited, 'created_at' => now(), 'updated_at' => now()]);

    $item = pendingItem($this, $this->applicantUser, 'team.invitation');

    expect($item['by'])->toBe('Owen Smith');
    expect(Carbon::parse($item['since'])->equalTo($invited))->toBeTrue();
});

it('has a time but no "by" when the system started the wait (a failed payout)', function () {
    $this->application->update(['status' => 'approved']);
    $ms = DB::table('program_milestones')->insertGetId(['app_id' => $this->application->id, 'sequence_order' => 1, 'title' => 'Seed', 'amount' => 100, 'status' => 'disbursing', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('disbursements')->insert(['milestone_id' => $ms, 'wallet_id' => $this->wallet->id, 'recipient_type' => 'supplier', 'amount' => 100, 'currency' => 'KES', 'payment_method' => 'mpesa_mobile', 'status' => 'failed', 'failure_reason' => 'Wrong number', 'created_at' => now(), 'updated_at' => now()]);

    $item = pendingItem($this, $this->orgUser, 'owner.disbursement_failed');

    expect($item)->not->toHaveKey('by');
    expect($item['about'])->toMatch('/^application:\d+$/');
    expect($item['since'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/');
});

it('names the program organization on work waiting for the applicant', function () {
    $this->application->update(['status' => 'approved', 'funding_setup_status' => 'awaiting_applicant_revision']);

    $item = pendingItem($this, $this->applicantUser, 'applicant.funding');

    expect($item['by'])->toBe($this->organization->name);
    expect($item['since'])->not->toBeNull();
});
