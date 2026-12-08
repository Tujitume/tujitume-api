<?php

use App\Models\Auth\User;
use App\Models\Finance\LiprPayment;
use App\Models\Kyc\KycVerification;
use App\Models\Organizations\Organization;
use App\Models\Programs\MilestoneSupplier;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\SupplierDirectory;
use App\Service\LiprMpesa\LiprAuthService;
use App\Service\LiprMpesa\LiprPaymentService;

uses(Tests\Feature\Programs\ProgramTestCase::class);

/*
 * The five critical findings fixed with Test Mode (docs/qa/FINDINGS.md):
 * F-001 program visibility, F-1402 round application lists, F-1404 milestone suppliers (open to anyone signed in),
 * F-214 direct program wallet deposit never credited, F-900 paybill/till payouts never released the milestone.
 */

/** The owner of another organization, set up like the program's own (KYC, plan), so only the access check refuses. */
function otherOrganizationOwner($test): User
{
    $user = User::factory()->create(['user_type_id' => 4]);
    $organization = Organization::factory()->create(['owner_user_id' => $user->id]);
    $user->update(['organization_id' => $organization->id]);
    KycVerification::create(['user_id' => $user->id, 'organization_id' => $organization->id, 'verification_type' => 'organization',
        'status' => 'verified', 'submitted_at' => now(), 'reviewed_at' => now()]);
    \App\Models\Business\BusinessSubscriptions::create(['plan' => 'gold', 'investor_id' => $user->id, 'amount' => 29.99,
        'start_date' => now(), 'expire_date' => now()->addYear(), 'token_remaining' => 30, 'trial' => 0, 'active' => 1]);

    return $user;
}

/** A milestone of the test application with one paybill supplier. */
function milestoneWithPaybillSupplier($test): ProgramMilestone
{
    $milestone = ProgramMilestone::factory()->create([
        'app_id' => $test->application->id, 'sequence_order' => 1, 'status' => 'approved', 'is_template' => false, 'amount' => 50000,
    ]);
    $directory = SupplierDirectory::factory()->create([
        'legal_name' => 'Kericho Tools Ltd', 'payment_method' => 'mpesa_paybill',
        'mpesa_paybill_number' => '400200', 'mpesa_paybill_account' => 'GL-001', 'bank_account_number' => '0123456789',
    ]);
    MilestoneSupplier::create([
        'milestone_id' => $milestone->id, 'supplier_id' => $directory->id, 'assignment_type' => 'primary', 'is_locked' => false,
        'payment_route' => 'direct_to_supplier', 'conflict_of_interest_declared' => false, 'added_by' => 'program_owner',
    ]);

    return $milestone;
}

function walletDepositRow($test, string $ref, string $status, ?string $purpose = null): LiprPayment
{
    return LiprPayment::create(['reference_id' => $ref, 'transaction_id' => 'T-'.$ref, 'user_id' => $test->orgUser->id,
        'status' => $status, 'purpose' => $purpose ?? 'program_wallet_deposit:'.$test->wallet->id, 'amount' => 1000, 'amount_usd' => 7.7]);
}

it('F-001: lets only the program team toggle its visibility', function () {
    $this->actingAs(otherOrganizationOwner($this), 'sanctum')
        ->getJson("/api/v1/programs/visibility/{$this->program->id}")
        ->assertForbidden()->assertJsonPath('code', 'forbidden');
    expect((int) $this->program->fresh()->visible)->toBe(1);

    $this->actingAs($this->applicantUser, 'sanctum')->getJson("/api/v1/programs/visibility/{$this->program->id}")->assertForbidden();
    expect((int) $this->program->fresh()->visible)->toBe(1);

    $this->actingAs($this->orgUser, 'sanctum')->getJson("/api/v1/programs/visibility/{$this->program->id}")->assertOk();
    expect((int) $this->program->fresh()->visible)->toBe(0);
    $this->getJson('/api/v1/programs/visibility/999999')->assertNotFound();
});

it('F-1402: lets only the program team list a round\'s applications', function () {
    $other = otherOrganizationOwner($this);
    foreach (['active', 'advanced', 'not_selected'] as $list) {
        $this->actingAs($other, 'sanctum')->getJson("/api/v1/programs/rounds/{$this->round->id}/applications/{$list}")
            ->assertForbidden()->assertJsonMissing(['user_id' => $this->applicantUser->id]);
        $this->actingAs($this->applicantUser, 'sanctum')->getJson("/api/v1/programs/rounds/{$this->round->id}/applications/{$list}")
            ->assertForbidden();
        $this->actingAs($this->orgUser, 'sanctum')->getJson("/api/v1/programs/rounds/{$this->round->id}/applications/{$list}")
            ->assertOk();
    }
    $this->actingAs($this->orgUser, 'sanctum')->getJson("/api/v1/programs/rounds/{$this->round->id}/applications/active")
        ->assertJsonPath('total', 1);
});

it('F-1404: shows a milestone\'s suppliers to its own people, and where they are paid to the program team only', function () {
    $milestone = milestoneWithPaybillSupplier($this);
    $url = "/api/v1/programs/milestones/{$milestone->id}/suppliers";

    $refused = $this->actingAs(otherOrganizationOwner($this), 'sanctum')->getJson($url)->assertForbidden();
    expect($refused->getContent())->not->toContain('400200')->not->toContain('Kericho Tools');

    $applicant = $this->actingAs($this->applicantUser, 'sanctum')->getJson($url)->assertOk();
    expect($applicant->json('suppliers.0.supplier_directory.legal_name'))->toBe('Kericho Tools Ltd');
    expect($applicant->getContent())->not->toContain('400200')->not->toContain('0123456789')->not->toContain('mpesa_paybill_number');

    $team = $this->actingAs($this->orgUser, 'sanctum')->getJson($url)->assertOk();
    expect($team->json('suppliers.0.supplier_directory.mpesa_paybill_number'))->toBe('400200');
});

it('F-214: credits a confirmed program wallet deposit once, to the wallet it was made for', function () {
    $this->wallet->forceFill(['status' => 'inactive', 'balance' => 0, 'total_deposited' => 0])->save();
    $url = "/api/v1/programs/wallets/{$this->wallet->id}/deposit-status";
    walletDepositRow($this, 'PWD-1', 'Successful'); // as the LIPR callback stores it

    $this->actingAs(otherOrganizationOwner($this), 'sanctum')->postJson($url, ['reference_id' => 'PWD-1'])->assertForbidden();
    expect((float) $this->wallet->fresh()->balance)->toBe(0.0);

    $this->actingAs($this->orgUser, 'sanctum')->postJson($url, ['reference_id' => 'PWD-1'])
        ->assertOk()->assertJsonPath('success', true)->assertJsonPath('status', 'completed');
    $wallet = $this->wallet->fresh();
    expect((float) $wallet->balance)->toBe(1000.0)
        ->and((float) $wallet->total_deposited)->toBe(1000.0)
        ->and($wallet->status)->toBe('active')
        ->and(LiprPayment::where('reference_id', 'PWD-1')->value('status'))->toBe('completed');

    // Asking again credits nothing more
    $this->postJson($url, ['reference_id' => 'PWD-1'])->assertOk()->assertJsonPath('status', 'completed');
    expect((float) $this->wallet->fresh()->balance)->toBe(1000.0);
});

it('F-214: says pending, failed, or refuses a payment made for something else', function () {
    $url = "/api/v1/programs/wallets/{$this->wallet->id}/deposit-status";
    $before = (float) $this->wallet->fresh()->balance;
    $this->actingAs($this->orgUser, 'sanctum');

    $this->postJson($url, ['reference_id' => 'NOT-YET'])->assertOk()->assertJsonPath('status', 'pending');
    walletDepositRow($this, 'PWD-WAIT', 'pending');
    $this->postJson($url, ['reference_id' => 'PWD-WAIT'])->assertOk()->assertJsonPath('status', 'pending');
    walletDepositRow($this, 'PWD-NO', 'Failed');
    $this->postJson($url, ['reference_id' => 'PWD-NO'])->assertOk()->assertJsonPath('status', 'failed');
    walletDepositRow($this, 'CAP-1', 'Successful', 'capital_milestone');
    $this->postJson($url, ['reference_id' => 'CAP-1'])->assertStatus(422);
    walletDepositRow($this, 'PWD-OTHER', 'Successful', 'program_wallet_deposit:999999');
    $this->postJson($url, ['reference_id' => 'PWD-OTHER'])->assertStatus(422);

    expect((float) $this->wallet->fresh()->balance)->toBe($before)
        ->and(LiprPayment::where('reference_id', 'CAP-1')->value('status'))->toBe('Successful');
});

it('F-900: starts paybill and till milestone payouts with the milestone callback; other payouts keep the generic one', function () {
    $sent = [];
    $lipr = Mockery::mock(LiprPaymentService::class, [Mockery::mock(LiprAuthService::class)])->makePartial();
    $lipr->shouldReceive('disburse')->andReturnUsing(function ($type, $fields) use (&$sent) {
        $sent[] = [$type, $fields];

        return ['data' => [['success' => true, 'reference' => 'R'.count($sent)]]];
    });

    $lipr->toPaybill('ORG-MAIN', '400200', 'GL-001', 1000, 42);
    $lipr->toTill('ORG-MAIN', '5566', 1000, 43);
    $lipr->toPaybill('USER-WALLET', '400200', 'GL-001', 1000); // a withdrawal

    expect($sent[0][1]['resultUrl'])->toContain('/lipr-callback/transfer-to-supplier')
        ->and($sent[0][1]['metadata'])->toBe(['listingId' => 42])
        ->and($sent[0][1]['recipients'][0])->toMatchArray(['businessNumber' => '400200', 'account' => 'GL-001'])
        ->and($sent[1][0])->toBe('to_till')
        ->and($sent[1][1]['resultUrl'])->toContain('/lipr-callback/transfer-to-supplier')
        ->and($sent[1][1]['metadata'])->toBe(['listingId' => 43])
        ->and($sent[2][1]['resultUrl'])->not->toContain('transfer-to-supplier')
        ->and($sent[2][1])->not->toHaveKey('metadata');
});
