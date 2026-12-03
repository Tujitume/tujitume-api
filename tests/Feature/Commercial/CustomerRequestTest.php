<?php

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Intake\RequestForm;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

/*
 * The private "Start a Pilot" / "Request a Proposal" form: starts filled in, saves a draft on the account, sends, and shows
 * where the request stands. Never a price.
 */

beforeEach(function () {
    $this->api = '/api/v1/commercial/org/requests';
    $this->orgUser->update(['first_name' => 'Amina', 'last_name' => 'Otieno', 'email' => 'amina@greenfund.org', 'phone' => '+254700000001']);
    $this->organization->update(['name' => 'Green Fund', 'display_name' => null, 'organization_type' => 'foundation', 'sector' => 'Agriculture', 'country' => 'KE', 'operating_countries' => ['Kenya', 'Uganda']]);
});

/** Every required answer of the proposal form. */
function cmProposalAnswers(array $o = []): array
{
    return array_replace(['org' => 'Green Fund', 'orgType' => 'foundation', 'country' => 'Kenya', 'contact' => 'Amina Otieno', 'email' => 'amina@greenfund.org', 'role' => 'Director',
        'problem' => 'Reduce screening time', 'period' => '12m', 'basis' => 'actual', 'programs' => '3', 'applications' => '4800', 'peakMonth' => '900', 'workflows' => ['intake', 'scoring', 'disbursement'],
        'rounds' => '2', 'staff' => '12', 'reviewers' => '20', 'reviewMode' => 'assisted', 'aiTasks' => ['summaries'], 'readiness' => 'broad', 'initialScope' => 'selected', 'initialPrograms' => '2',
        'success' => 'Two calls, 1,000 applications'], $o);
}

function cmPilotAnswers(array $o = []): array
{
    return array_replace(['org' => 'Green Fund', 'orgType' => 'foundation', 'country' => 'Kenya', 'contact' => 'Amina Otieno', 'email' => 'amina@greenfund.org', 'programType' => 'accelerator',
        'activePrograms' => 1, 'objectives' => 'Scale 50 agri SMEs', 'start' => '2027-01-15', 'durationMonths' => 3, 'applications' => 240, 'reviewers' => 6, 'users' => 10, 'documents' => 3,
        'workflows' => ['eligibility', 'scoring'], 'rounds' => 2, 'technology' => ['sso'], 'aiFeatures' => ['ai_reviews'], 'support' => ['training']], $o);
}

function cmSend(string $type, array $answers, array $o = [])
{
    return test()->postJson(test()->api."/{$type}", $o + ['answers' => $answers, 'acknowledged' => true]);
}

it('opens with everything the system already knows filled in', function () {
    $res = $this->actingAsOrgOwner()->getJson("{$this->api}/proposal")->assertOk()->assertJsonPath('data.state', 'new')->assertJsonPath('data.can_edit', true)->assertJsonPath('data.organization', 'Green Fund');
    expect($res->json('data.answers'))->toMatchArray(['org' => 'Green Fund', 'orgType' => 'foundation', 'country' => 'Kenya', 'regions' => 'Uganda', 'sector' => 'Agriculture', 'contact' => 'Amina Otieno', 'email' => 'amina@greenfund.org'])
        ->and(collect($res->json('data.schema'))->pluck('key')->all())->toBe(['organisation', 'capacity', 'workflows', 'ai', 'rollout']);
    $pilot = $this->getJson("{$this->api}/pilot")->assertOk();
    expect(collect($pilot->json('data.schema'))->pluck('key')->all())->toBe(['organization', 'program', 'volume', 'workflow', 'technology', 'ai', 'support'])
        ->and($pilot->json('data.answers.phone'))->toBe('+254700000001')->and(collect($pilot->json('data.schema.0.fields'))->firstWhere('id', 'orgType')['required'])->toBeTrue();
    $this->getJson("{$this->api}/other")->assertNotFound();
});

it('has exactly the fields of the proposal page, with their conditions', function () {
    $ids = array_keys(RequestForm::fields('proposal'));
    expect($ids)->toBe(['org', 'orgType', 'country', 'regions', 'sector', 'contact', 'email', 'role', 'decisionRole', 'problem',
        'period', 'months', 'basis', 'periodNote', 'programs', 'cycles', 'concurrent', 'duration', 'applications', 'awards', 'peakMonth', 'peakReview', 'activeBeneficiaries', 'growth', 'seasonality',
        'programTypes', 'workflows', 'staff', 'reviewers', 'rounds', 'reviewsPerApp', 'variability', 'approvals', 'milestones', 'payments', 'verificationActions', 'verificationMode', 'fieldOwner', 'supplierNeeds', 'reporting',
        'reviewMode', 'aiTasks', 'aiApplications', 'documents', 'pages', 'scans', 'languages', 'aiControl', 'systems', 'integrations', 'integrationDetails', 'migration', 'records', 'dataNeeds',
        'readiness', 'initialScope', 'initialPrograms', 'initialApps', 'initialMonths', 'start', 'initialWorkflows', 'success', 'support', 'response', 'supportContext', 'procurement', 'budget', 'constraints']);
    expect(array_keys(array_filter(RequestForm::fields('proposal'), fn ($f) => ! empty($f['required']))))->toBe(['org', 'orgType', 'country', 'contact', 'email', 'role', 'problem', 'period', 'months', 'basis', 'readiness', 'initialScope', 'success']);
});

it('validates what was sent, ignores questions that are not shown, and stores codes', function () {
    $this->actingAsOrgOwner();
    cmSend('proposal', cmProposalAnswers(), ['acknowledged' => false])->assertStatus(422)->assertJsonPath('errors.code', 'acknowledgement_required');
    $res = cmSend('proposal', cmProposalAnswers(['org' => '', 'email' => 'nope', 'programs' => '-1', 'applications' => '1.5', 'period' => 'custom', 'orgType' => 'x', 'workflows' => ['hack'], 'start' => '2027-02-31']))
        ->assertStatus(422)->assertJsonPath('errors.code', 'validation_failed');
    expect(array_keys($res->json('errors.fields')))->toEqualCanonicalizing(['org', 'email', 'programs', 'applications', 'months', 'orgType', 'workflows', 'start']);
    expect(Lead::count())->toBe(0);

    // "months" is asked only for a custom period, AI questions only when AI is wanted
    // the length the page allows is the one that is checked
    expect(collect(RequestForm::schema('proposal'))->pluck('fields')->collapse()->firstWhere('id', 'email')['max_length'])->toBe(190);
    $email = str_repeat('a', 64).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.org'; // 190
    cmSend('proposal', cmProposalAnswers(['email' => 'x'.substr($email, 1, 63).'@x'.substr($email, 65)]))->assertStatus(422)->assertJsonPath('errors.fields.email.0', 'Enter a valid email address.');
    cmSend('proposal', cmProposalAnswers(['email' => $email, 'months' => '5', 'reviewMode' => 'human', 'problem' => '<b>Less</b> paper', 'unknown' => 'x']))->assertCreated();
    $answers = Lead::sole()->qualification['answers'];
    expect($answers)->not->toHaveKeys(['months', 'aiTasks', 'unknown'])->and($answers['problem'])->toBe('Less paper')->and($answers['programs'])->toBe(3)->and($answers['workflows'])->toBe(['intake', 'scoring', 'disbursement']);
});

it('sends the request: reference, columns staff search by, the scope, one thank-you and a notice to staff', function () {
    $this->staff(['manage'], 'sales@tujitume.test');
    $this->actingAsOrgOwner();
    $res = cmSend('proposal', cmProposalAnswers())->assertCreated()->assertJsonPath('data.state', 'submitted')->assertJsonPath('data.can_edit', true);
    expect(json_encode($res->json()))->not->toMatch('/(USD|KES)\s?\d|\$\s?\d|amount_minor|price_minor/i');
    $this->assertNoInternalData($res->json());

    $lead = Lead::sole();
    expect($lead->only(['source', 'status', 'org_name', 'country', 'contact_role', 'organization_id', 'requested_by_user_id']))->toBe(['source' => 'request_proposal', 'status' => 'scoping', 'org_name' => 'Green Fund', 'country' => 'Kenya',
        'contact_role' => 'Director', 'organization_id' => $this->organization->id, 'requested_by_user_id' => $this->orgUser->id])->and($lead->form_submitted_at)->not->toBeNull();
    $scope = $lead->latestScope();
    expect($scope->created_by)->toBeNull()->and($scope->volumes['normal']['ai_actions']['application_review'])->toBe(400)->and($scope->inclusions)->toContain('Application intake');
    expect(collect(CommercialNotifier::$sent)->pluck('event')->all())->toBe(['commercial.lead_received', 'commercial.new_lead']);

    // changing it while nothing was prepared yet: same request, scope made again, customer not thanked twice
    cmSend('proposal', cmProposalAnswers(['applications' => '2400']))->assertCreated();
    expect(Lead::count())->toBe(1)->and($lead->fresh()->latestScope()->volumes['normal']['ai_actions']['application_review'])->toBe(200);
    expect(collect(CommercialNotifier::$sent)->pluck('event')->countBy()->all())->toBe(['commercial.lead_received' => 1, 'commercial.new_lead' => 2]);
});

it('keeps a scope that staff edited when the customer changes the request', function () {
    $this->actingAsOrgOwner();
    cmSend('proposal', cmProposalAnswers())->assertCreated();
    $lead = Lead::sole();
    $this->actingAsStaff($this->staff(['manage']))->postJson("/api/v1/commercial/admin/leads/{$lead->id}/scopes", ['summary' => 'Agreed on the call'])->assertCreated();
    $this->actingAsOrgOwner();
    cmSend('proposal', cmProposalAnswers(['applications' => '2400']))->assertCreated();
    expect($lead->fresh()->latestScope()->summary)->toBe('Agreed on the call');
});

it('saves a draft on the account, restores it on any device and clears it', function () {
    $this->actingAsOrgOwner()->putJson("{$this->api}/pilot/draft", ['answers' => ['org' => 'Green Fund', 'objectives' => 'Half written', 'applications' => 'abc', 'x' => 1], 'step' => 2])->assertOk()->assertJsonStructure(['data' => ['draft_saved_at', 'reference']]);
    $show = $this->getJson("{$this->api}/pilot")->assertJsonPath('data.state', 'draft')->assertJsonPath('data.step', 2)->assertJsonPath('data.answers.objectives', 'Half written');
    expect($show->json('data.answers'))->not->toHaveKeys(['applications', 'x']);
    $this->getJson('/api/v1/commercial/org/ai-status')->assertOk()->assertJsonPath('data.request.type', 'pilot')->assertJsonPath('data.request.state', 'draft');

    $this->deleteJson("{$this->api}/pilot/draft")->assertOk()->assertJsonPath('data.state', 'new')->assertJsonPath('data.answers.org', 'Green Fund');
    expect(Lead::count())->toBe(1);
    cmSend('pilot', cmPilotAnswers())->assertCreated();
    expect(Lead::count())->toBe(1)->and(Lead::sole()->draft)->toBeNull();
});

it('fills one form from the answers of the other', function () {
    $this->actingAsOrgOwner();
    cmSend('pilot', cmPilotAnswers())->assertCreated();
    $a = $this->getJson("{$this->api}/proposal")->assertOk()->json('data.answers');
    expect($a)->toMatchArray(['orgType' => 'foundation', 'problem' => 'Scale 50 agri SMEs', 'initialPrograms' => 1, 'initialApps' => 240, 'initialMonths' => 3, 'staff' => 10, 'reviewers' => 6, 'rounds' => 2,
        'workflows' => ['eligibility', 'scoring'], 'integrations' => ['sso'], 'reviewMode' => 'assisted', 'support' => ['staff_training'], 'start' => '2027-01-15']);
});

it('shows where the request stands and locks it once staff prepare the proposal', function () {
    $this->actingAsOrgOwner();
    cmSend('proposal', cmProposalAnswers())->assertCreated();
    $lead = Lead::sole();
    $state = function (string $expected, bool $editable) {
        $row = collect($this->getJson($this->api)->assertOk()->json('data.items'))->firstWhere('type', 'proposal');
        expect([$row['state'], $row['can_edit']])->toBe([$expected, $editable]);

        return $row;
    };
    $state('submitted', true);
    $lead->update(['status' => 'proposal_draft']);
    expect($state('in_review', false)['proposal'])->toBeNull();
    cmSend('proposal', cmProposalAnswers())->assertStatus(409)->assertJsonPath('errors.code', 'request_locked');
    $this->putJson("{$this->api}/proposal/draft", ['answers' => []])->assertStatus(409);

    $lead->update(['status' => 'proposal_sent']);
    Proposal::create(['lead_id' => $lead->id, 'number' => 'PRP-2026-0001', 'version' => 1, 'status' => 'sent', 'currency' => 'USD', 'billing_period' => 'monthly', 'share_token' => str_repeat('a', 48), 'sent_at' => now(), 'valid_until' => '2026-12-31']);
    $row = $state('proposal_sent', false);
    expect($row['proposal'])->toMatchArray(['number' => 'PRP-2026-0001', 'valid_until' => '2026-12-31'])->and($row['proposal']['url'])->toEndWith('/proposal/'.str_repeat('a', 48));
    $this->assertNoInternalData($row);
    $lead->update(['status' => 'contracted']);
    $state('accepted', false);
    $lead->update(['status' => 'launched']);
    expect($state('active', false)['can_start_new'])->toBeTrue();

    // running: a new request opens its own record, filled from the last one
    expect($this->getJson("{$this->api}/proposal")->json('data.answers.problem'))->toBe('Reduce screening time');
    cmSend('proposal', cmProposalAnswers(['problem' => 'Expand']))->assertCreated();
    expect(Lead::count())->toBe(2);

    // closed by staff: nothing is shown, and a new one may be sent
    Lead::latest('id')->first()->update(['status' => 'lost']);
    $row = $state('new', true);
    expect($row['reference'])->toBeNull();
});

it('lets members read the request but only the account administrator fill it in, and isolates organizations', function () {
    $this->actingAsOrgOwner();
    cmSend('pilot', cmPilotAnswers())->assertCreated();

    $member = User::factory()->create(['user_type_id' => 4, 'organization_id' => $this->organization->id]);
    OrganizationUserRole::create(['organization_id' => $this->organization->id, 'user_id' => $member->id, 'role_id' => 10003, 'status' => 'active']);
    $this->actingAs($member, 'sanctum')->getJson("{$this->api}/pilot")->assertOk()->assertJsonPath('data.can_manage', false)->assertJsonPath('data.state', 'submitted');
    cmSend('pilot', cmPilotAnswers())->assertForbidden()->assertJsonPath('errors.code', 'not_account_admin');
    $this->putJson("{$this->api}/pilot/draft", ['answers' => []])->assertForbidden();
    $this->deleteJson("{$this->api}/pilot/draft")->assertForbidden();

    $otherOwner = User::factory()->create(['user_type_id' => 4]);
    $other = Organization::factory()->create(['owner_user_id' => $otherOwner->id]);
    $otherOwner->update(['organization_id' => $other->id]);
    $this->actingAs($otherOwner, 'sanctum')->getJson("{$this->api}/pilot")->assertOk()->assertJsonPath('data.state', 'new')->assertJsonPath('data.reference', null);

    $this->actingAsApplicant()->getJson("{$this->api}/pilot")->assertForbidden();
    $this->app['auth']->forgetGuards();
    $this->getJson("{$this->api}/pilot")->assertUnauthorized();
});

it('never links a trial organization to the request: it stays with the account', function () {
    $this->organization->forceFill(['is_trial' => true])->save();
    $this->actingAsOrgOwner();
    cmSend('pilot', cmPilotAnswers())->assertCreated();
    expect(Lead::sole()->organization_id)->toBeNull()->and(Lead::sole()->account_user_id)->toBe($this->orgUser->id);
    $this->getJson("{$this->api}/pilot")->assertJsonPath('data.state', 'submitted');
});

it('completes the profile of an organization that had none', function () {
    $this->organization->update(['organization_type' => 'other', 'sector' => null]);
    $this->actingAsOrgOwner();
    cmSend('proposal', cmProposalAnswers(['orgType' => 'ngo', 'sector' => 'Health']))->assertCreated();
    expect($this->organization->fresh()->only(['organization_type', 'sector']))->toBe(['organization_type' => 'ngo', 'sector' => 'Health']);
});

it('starts from the organization\'s own activity when it already works on Tujitume', function () {
    \App\Models\Programs\ProgramApplication::query()->update(['status' => 'approved', 'created_at' => now()->subMonths(2)]);
    $a = $this->actingAsOrgOwner()->getJson("{$this->api}/proposal")->assertOk()->json('data.answers');
    expect($a)->toMatchArray(['period' => '12m', 'basis' => 'actual', 'programs' => 1, 'applications' => 1, 'awards' => 1, 'peakMonth' => 1]);
});

it('tells the customer about figures that do not add up only by noting them for staff', function () {
    $this->actingAsOrgOwner();
    cmSend('proposal', cmProposalAnswers(['concurrent' => 9, 'peakMonth' => 9000, 'aiApplications' => 9000]))->assertCreated();
    $res = $this->actingAsStaff($this->staff(['manage']))->getJson('/api/v1/commercial/admin/leads/'.Lead::sole()->id)->assertOk();
    expect($res->json('data.brief.warnings'))->toHaveCount(3)->and(collect($res->json('data.brief.sections'))->pluck('label')->all())->toContain('Usual capacity');
});
