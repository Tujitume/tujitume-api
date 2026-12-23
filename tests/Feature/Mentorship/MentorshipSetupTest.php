<?php

namespace Tests\Feature\Mentorship;

use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramImport;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\Rounds\RoundReviewer;

/** Milestone Setup with mentorship milestones: create, edit, delete, the funding period, activation and the award choice. */
class MentorshipSetupTest extends MentorshipTestCase
{
    public function test_the_owner_adds_a_mentorship_milestone(): void
    {
        $res = $this->addMilestone($this->mentorshipData(['topics' => 'Cash book, invoices', 'coach_fee_per_session' => 1500, 'estimated_completion_date' => '2027-03-01']))
            ->assertCreated()
            ->assertJsonPath('data.milestone_type', 'mentorship')
            ->assertJsonPath('data.coach_user_id', $this->coach->id)
            ->assertJsonPath('data.sessions_required', 2)
            ->assertJsonPath('data.completion_questions.0.id', 'q1')
            ->assertJsonPath('data.completion_questions.1.id', 'q2');
        $milestone = ProgramMilestone::findOrFail($res->json('data.id'));
        $this->assertSame(0.0, (float) $milestone->amount);
        $this->assertSame('locked', $milestone->fund_release_status);
        $this->assertTrue((bool) $milestone->is_template);
        $this->assertFalse((bool) $milestone->mprv_required);
        $this->assertEquals(1500.0, (float) $milestone->coach_fee_per_session);
        $this->assertSame('in_progress', $this->application->fresh()->funding_setup_status);

        // The coach picker lists the program's coaches
        $this->as($this->orgUser)->getJson("/api/v1/mentorship/programs/{$this->program->id}/coaches")->assertOk()
            ->assertJsonPath('data.items.0.id', $this->coach->id);
    }

    public function test_a_mentorship_milestone_is_checked(): void
    {
        $this->addMilestone($this->mentorshipData(['coach_user_id' => null]))->assertStatus(422)->assertJsonValidationErrors('coach_user_id');
        // Not a coach of the program, invited but not accepted, or a service provider: refused
        $stranger = $this->person('Africa/Nairobi', 6);
        $this->addMilestone($this->mentorshipData(['coach_user_id' => $stranger->id]))->assertStatus(422)->assertJsonValidationErrors('coach_user_id');
        $invited = $this->coachOf($this->program, 6, 'pending');
        $this->addMilestone($this->mentorshipData(['coach_user_id' => $invited->id]))->assertStatus(422)->assertJsonValidationErrors('coach_user_id');
        $provider = $this->coachOf($this->program, 3);
        $this->addMilestone($this->mentorshipData(['coach_user_id' => $provider->id]))->assertStatus(422)->assertJsonValidationErrors('coach_user_id');

        foreach (['title', 'description', 'expected_outcomes', 'sessions_required', 'session_minutes', 'session_format', 'session_place'] as $field) {
            $this->addMilestone($this->mentorshipData([$field => null]))->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->addMilestone($this->mentorshipData(['session_minutes' => 45]))->assertStatus(422)->assertJsonValidationErrors('session_minutes');
        $this->addMilestone($this->mentorshipData(['session_place' => 'in_person']))->assertStatus(422)->assertJsonValidationErrors('session_address');
        $this->addMilestone($this->mentorshipData(['completion_questions' => [['question' => 'Upload?', 'type' => 'file_upload']]]))->assertStatus(422);

        // Funding fields are not taken
        $this->addMilestone($this->mentorshipData(['amount' => 500, 'mprv_required' => true, 'purpose_type' => 'capex']))->assertStatus(422)
            ->assertJsonPath('errors.code', 'not_for_mentorship')->assertJsonPath('errors.amount.0', 'Not used by a mentorship milestone.');
        // What the applicant may edit is for hybrid plans only
        $this->addMilestone($this->mentorshipData(['allowed_edits' => ['title']]))->assertStatus(422)->assertJsonValidationErrors('allowed_edits');
        // The target date is not before the target date of the milestone before it
        $this->funding(['target_completion_date' => '2027-04-01']);
        $this->addMilestone($this->mentorshipData(['estimated_completion_date' => '2027-03-01']))->assertStatus(422)->assertJsonValidationErrors('estimated_completion_date');
        $this->addMilestone($this->mentorshipData(['target_completion_date' => '2027-04-02']))->assertCreated()->assertJsonPath('data.sequence_order', 2);
        // An unknown kind of milestone is refused
        $this->addMilestone(['milestone_type' => 'loan'] + $this->fundingData())->assertStatus(422)->assertJsonValidationErrors('milestone_type');
        $this->assertSame(2, ProgramMilestone::where('app_id', $this->application->id)->count());
    }

    public function test_with_the_switch_off_mentorship_is_refused_and_funding_answers_as_before(): void
    {
        $this->moduleOff('mentorship');
        $this->addMilestone($this->mentorshipData())->assertStatus(422)->assertJsonValidationErrors('milestone_type');
        $res = $this->addMilestone($this->fundingData())->assertCreated();
        $this->assertArrayNotHasKey('milestone_type', $res->json('data'));
        $this->assertArrayNotHasKey('coach_user_id', $res->json('data'));

        $list = $this->as($this->orgUser)->getJson($this->templatesUrl())->assertOk();
        $this->assertArrayNotHasKey('milestone_type', $list->json('data.0'));
        $this->assertArrayNotHasKey('not_chosen_at', $list->json('data.0'));
        $this->assertArrayNotHasKey('award_option', $list->json('summary'));
        $this->assertArrayNotHasKey('mentorship', $list->json('summary'));
        // The module's own routes are not there
        $this->as($this->orgUser)->getJson("/api/v1/mentorship/programs/{$this->program->id}/coaches")->assertNotFound();
        $this->as($this->applicantUser)->getJson('/api/v1/my/mentorship/coaching')->assertNotFound();
    }

    public function test_a_funding_milestone_runs_over_a_period_and_editing_keeps_the_target_date(): void
    {
        $this->addMilestone($this->fundingData(['start_date' => '2027-02-01', 'target_completion_date' => '2027-01-15']))->assertStatus(422)
            ->assertJsonValidationErrors('target_completion_date');
        $milestone = $this->funding(['start_date' => '2027-02-01', 'target_completion_date' => '2027-03-01']);
        $this->assertSame('2027-02-01', substr((string) $milestone->start_date, 0, 10));
        $this->assertSame('2027-03-01', substr((string) $milestone->estimated_completion_date, 0, 10));

        // The edit form sends target_completion_date: it used to be dropped
        $this->as($this->orgUser)->patchJson("/api/v1/programs/milestones/templates/{$milestone->id}", ['target_completion_date' => '2027-04-01'])->assertOk();
        $this->assertSame('2027-04-01', substr((string) $milestone->fresh()->estimated_completion_date, 0, 10));
        $this->as($this->orgUser)->patchJson("/api/v1/programs/milestones/templates/{$milestone->id}", ['estimated_completion_date' => '2027-04-10'])->assertOk();
        $this->assertSame('2027-04-10', substr((string) $milestone->fresh()->estimated_completion_date, 0, 10));
        // The start stays before the end
        $this->as($this->orgUser)->patchJson("/api/v1/programs/milestones/templates/{$milestone->id}", ['start_date' => '2027-05-01'])->assertStatus(422)
            ->assertJsonValidationErrors('target_completion_date');
    }

    public function test_the_owner_edits_and_deletes_a_mentorship_milestone(): void
    {
        $milestone = $this->mentorship();
        $other = $this->coachOf($this->program, 7);
        $url = "/api/v1/programs/milestones/templates/{$milestone->id}";

        $this->as($this->orgUser)->patchJson($url, ['sessions_required' => 4, 'coach_user_id' => $other->id, 'title' => 'Sales coaching', 'target_completion_date' => '2027-05-01'])
            ->assertOk()->assertJsonPath('data.sessions_required', 4)->assertJsonPath('data.coach_user_id', $other->id);
        $fresh = $milestone->fresh();
        $this->assertSame('Sales coaching', $fresh->title);
        $this->assertSame('2027-05-01', substr((string) $fresh->estimated_completion_date, 0, 10));
        $this->as($this->orgUser)->patchJson($url, ['coach_user_id' => $this->person()->id])->assertStatus(422)->assertJsonValidationErrors('coach_user_id');
        $this->as($this->orgUser)->patchJson($url, ['amount' => 300])->assertStatus(422)->assertJsonPath('errors.code', 'not_for_mentorship');
        $this->as($this->orgUser)->patchJson($url, ['session_place' => 'in_person'])->assertStatus(422)->assertJsonValidationErrors('session_address');

        // A Viewer cannot add one (the route needs funding.edit)
        $this->addMilestone($this->mentorshipData(), $this->member('viewer'))->assertForbidden();
        // An Editor can (mentorship.create)
        $this->addMilestone($this->mentorshipData(), $this->member('editor'))->assertCreated();

        $this->as($this->orgUser)->deleteJson($url)->assertOk();
        $this->assertNull(ProgramMilestone::find($milestone->id));
    }

    public function test_activation_of_a_mixed_plan_keeps_money_locked_until_the_mentorship_is_done(): void
    {
        $mentorship = $this->mentorship();
        $funding = $this->funding(['amount' => 5000]);

        $this->activate()->assertOk();
        $mentorship->refresh();
        $funding->refresh();
        $this->assertFalse((bool) $mentorship->is_template);
        $this->assertSame('locked', $mentorship->fund_release_status);
        $this->assertSame('locked', $funding->fund_release_status, 'the funding milestone waits for the mentorship milestone');
        $this->assertFalse($funding->canReleaseInSequence());
        $this->assertSame(1, $funding->waitingFor()?->sequence_order);
        $this->assertStringContainsString('Mentorship milestone open', (string) $this->noticesTo($this->applicantUser)->implode(' | '));
        $this->assertStringContainsString('New mentorship to lead', (string) $this->noticesTo($this->coach)->implode(' | '));

        // No money moves for a mentorship milestone, by any route
        $this->as($this->orgUser)->postJson("/api/v1/programs/milestones/{$mentorship->id}/release-funds", ['type' => 'pay_from_wallet'])->assertStatus(422);
        $this->as($this->orgUser)->postJson("/api/v1/programs/milestones/{$funding->id}/release-funds", ['type' => 'pay_from_wallet'])->assertStatus(422);
    }

    public function test_a_plan_of_mentorship_only_has_no_money_checks(): void
    {
        $this->mentorship();
        $progress = $this->as($this->orgUser)->getJson($this->templatesUrl())->assertOk()->json('summary.dealroom_progress.funding_setup');
        $this->assertContains('allocation', $progress['completed_steps']);
        $this->assertContains('budget', $progress['completed_steps']);

        $this->activate()->assertOk();
        $application = $this->application->fresh();
        $this->assertSame('completed', $application->funding_setup_status);
        $this->assertSame(0.0, (float) $application->awarded_amount);
        // Nothing to hold in escrow
        $milestone = ProgramMilestone::where('app_id', $this->application->id)->first();
        $this->assertSame('locked', $milestone->fund_release_status);
    }

    public function test_activation_needs_the_module_and_a_coach_still_on_the_program(): void
    {
        $milestone = $this->mentorship();
        $this->moduleOff('mentorship');
        $this->activate()->assertStatus(422)->assertJsonPath('errors.code', 'mentorship_off');
        $this->moduleOn('mentorship');
        RoundReviewer::where('user_id', $this->coach->id)->update(['acceptance_status' => 'declined']);
        $this->activate()->assertStatus(422)->assertJsonPath('errors.code', 'coach_not_available')->assertJsonPath('errors.milestone_id', $milestone->id);
        $this->assertSame('in_progress', $this->application->fresh()->funding_setup_status);
    }

    public function test_the_awardee_chooses_in_a_locked_plan_and_the_other_kind_is_set_aside(): void
    {
        $funding = $this->funding(['amount' => 5000]);
        $mentorship = $this->mentorship();
        $this->as($this->orgUser)->patchJson("/api/v1/mentorship/applications/{$this->application->id}/award-option", ['award_option' => 'choice'])
            ->assertOk()->assertJsonPath('data.award_option', 'choice');
        $this->activate()->assertStatus(422)->assertJsonPath('errors.code', 'award_choice_required');

        // The applicant cannot choose until the plan is with them; the owner sends it (also in locked mode)
        $choose = fn (string $choice) => $this->as($this->applicantUser)->postJson("/api/v1/my/mentorship/applications/{$this->application->id}/award-choice", ['choice' => $choice]);
        $choose('mentorship')->assertStatus(422)->assertJsonPath('errors.code', 'plan_not_with_you');
        $this->as($this->orgUser)->postJson("/api/v1/programs/applications/{$this->application->id}/milestones/submit-plan")->assertOk();
        $this->assertStringContainsString('Choose your award', (string) $this->noticesTo($this->applicantUser)->implode(' | '));

        $seen = $this->as($this->applicantUser)->getJson($this->templatesUrl())->assertOk();
        $this->assertSame('choice', $seen->json('summary.award_option'));
        $this->assertTrue($seen->json('summary.mentorship.has_funding'));
        $this->assertTrue($seen->json('summary.mentorship.has_mentorship'));
        $this->assertArrayNotHasKey('coach_fee_per_session', collect($seen->json('data'))->firstWhere('id', $mentorship->id));

        $choose('loan')->assertStatus(422);
        $choose('mentorship')->assertOk()->assertJsonPath('data.award_choice', 'mentorship')->assertJsonPath('data.funding_setup_status', 'awaiting_owner_review');
        $this->assertNull(ProgramMilestone::find($funding->id), 'set aside: left out of everything');
        $this->assertNotNull(ProgramMilestone::withoutGlobalScope('chosen')->find($funding->id)->not_chosen_at);
        $list = $this->as($this->orgUser)->getJson($this->templatesUrl())->assertOk();
        $this->assertSame([$mentorship->id], collect($list->json('data'))->pluck('id')->all());
        $this->assertSame($funding->id, $list->json('summary.not_chosen.0.id'));
        $this->assertSame(0, (int) $list->json('summary.total_allocated'));
        $this->assertCount(1, $this->audit('mentorship_award_chosen'));
        $this->assertStringContainsString('chose mentorship', (string) $this->noticesTo($this->orgUser)->implode(' | '));

        $this->activate()->assertOk();
        $this->assertSame(0.0, (float) $this->application->fresh()->awarded_amount);
        $this->assertTrue((bool) ProgramMilestone::withoutGlobalScope('chosen')->find($funding->id)->is_template, 'the set-aside milestone is never activated');
        // Escrow is refused: the plan has no funding milestones
        $this->assertFalse(ProgramMilestone::where('app_id', $this->application->id)->where('milestone_type', '!=', 'mentorship')->exists());

        // The owner's deal room list counts only the chosen milestone, also in its raw filters
        $awarded = fn (array $query) => collect($this->as($this->orgUser)
            ->getJson('/api/v1/programs/owner/awarded-applications?'.http_build_query(['page' => 1, 'per_page' => 10] + $query))
            ->assertOk()->json('data.items'));
        $this->assertSame(1, $awarded([])->firstWhere('id', $this->application->id)['milestone_count']);
        $this->assertContains($this->application->id, $awarded(['filters' => ['milestones' => '1~']])->pluck('id')->all());
        $this->assertNotContains($this->application->id, $awarded(['filters' => ['milestones' => '2~']])->pluck('id')->all());
    }

    public function test_in_a_hybrid_plan_the_applicant_chooses_before_sending_the_plan_back(): void
    {
        $this->application->update(['planning_mode' => 'hybrid']);
        $funding = $this->funding(['amount' => 5000]);
        $mentorship = $this->mentorship();
        $this->as($this->orgUser)->patchJson("/api/v1/mentorship/applications/{$this->application->id}/award-option", ['award_option' => 'choice'])->assertOk();
        $this->as($this->orgUser)->postJson("/api/v1/programs/applications/{$this->application->id}/milestones/submit-plan")->assertOk();

        $submit = fn () => $this->as($this->applicantUser)->postJson("/api/v1/programs/applications/{$this->application->id}/milestones/submit-plan");
        $submit()->assertStatus(422)->assertJsonPath('errors.code', 'award_choice_required');
        $this->as($this->applicantUser)->postJson("/api/v1/my/mentorship/applications/{$this->application->id}/award-choice", ['choice' => 'funding'])
            ->assertOk()->assertJsonPath('data.funding_setup_status', 'awaiting_applicant_revision');
        $submit()->assertOk();
        $this->assertNull(ProgramMilestone::find($mentorship->id));

        $this->activate()->assertOk();
        $this->assertSame('approved', $funding->fresh()->fund_release_status, 'the first chosen milestone opens for release');
        // Changing the option after activation is refused
        $this->as($this->orgUser)->patchJson("/api/v1/mentorship/applications/{$this->application->id}/award-option", ['award_option' => 'all'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'plan_active');
    }

    public function test_the_plan_changing_after_the_choice_asks_again(): void
    {
        $this->funding(['amount' => 5000]);
        $this->mentorship();
        $this->as($this->orgUser)->patchJson("/api/v1/mentorship/applications/{$this->application->id}/award-option", ['award_option' => 'choice'])->assertOk();
        $this->as($this->orgUser)->postJson("/api/v1/programs/applications/{$this->application->id}/milestones/submit-plan")->assertOk();
        $this->as($this->applicantUser)->postJson("/api/v1/my/mentorship/applications/{$this->application->id}/award-choice", ['choice' => 'funding'])->assertOk();

        $this->funding(['amount' => 1000, 'title' => 'Marketing']);
        $application = $this->application->fresh();
        $this->assertNull($application->award_choice);
        $this->assertSame(0, ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)->whereNotNull('not_chosen_at')->count());
    }

    public function test_another_organization_gets_404(): void
    {
        $milestone = $this->mentorship();
        [$owner, $organization, $program] = $this->otherOrganization();
        $this->moduleOn('mentorship', $organization);
        $this->moduleOn('meetings', $organization);

        $this->as($owner)->getJson("/api/v1/mentorship/milestones/{$milestone->id}")->assertNotFound();
        $this->as($owner)->getJson("/api/v1/mentorship/programs/{$this->program->id}/coaches")->assertNotFound();
        $this->as($owner)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/approve")->assertNotFound();
        $this->as($owner)->patchJson("/api/v1/mentorship/applications/{$this->application->id}/award-option", ['award_option' => 'choice'])->assertNotFound();
        // Another applicant
        $this->activate()->assertOk();
        $this->as($this->person())->getJson("/api/v1/my/mentorship/milestones/{$milestone->id}")->assertNotFound();
        $this->as($this->person())->postJson("/api/v1/my/mentorship/applications/{$this->application->id}/award-choice", ['choice' => 'funding'])->assertNotFound();
        // The program's own team sees it
        $this->as($this->member('viewer'))->getJson("/api/v1/mentorship/milestones/{$milestone->id}")->assertOk()
            ->assertJsonPath('data.progress.sessions_required', 2);
    }

    public function test_an_import_brings_in_a_mentorship_milestone_with_its_coach(): void
    {
        config(['mail.default' => 'array']);
        \App\Models\ProgramIndustry::firstOrCreate(['name' => 'Training'], ['url' => 'training']);
        $program = ['program_title' => 'Coached Program', 'industry' => 'Training', 'disbursement_type' => 'beneficiary', 'total_program_amount' => 5000000, 'funding_per_business' => 250000,
            'application_start_date' => '2026-01-10', 'application_deadline' => '2026-02-28', 'program_type' => 'single_round', 'total_rounds' => 1, 'use_match_score' => false];
        $coach = ['email' => 'peter.coach@example.org', 'first_name' => 'Peter', 'last_name' => 'Otieno', 'reviewer_type' => 'external', 'reviewer_fee' => 0, 'reviewer_payment_basis' => 'flat_round_fee'];
        $rounds = [['round_number' => 1, 'round_name' => 'Application', 'status' => 'finished', 'assignment_type' => 'external', 'scoring_criteria' => [], 'questions' => [],
            'applications' => [['email' => 'amina@example.org', 'first_name' => 'Amina', 'last_name' => 'Hassan', 'awarded' => true, 'answers' => []]], 'coaches' => [$coach]]];
        $plan = [
            ['code' => 'P1', 'program' => $program, 'rounds' => $rounds, 'milestones' => [
                ['awardee' => 'amina@example.org', 'order' => 1, 'type' => 'mentorship', 'title' => 'Coaching', 'description' => 'Four sessions', 'coach' => 'Peter.Coach@example.org', 'sessions' => 4, 'session_minutes' => 90, 'format' => 'group'],
                ['awardee' => 'amina@example.org', 'order' => 2, 'title' => 'Tools', 'description' => 'Buy tools', 'amount' => 20000],
            ]],
            // A coach who is not on the program's rounds is refused
            ['code' => 'P2', 'program' => ['program_title' => 'Second'] + $program, 'rounds' => $rounds, 'milestones' => [
                ['awardee' => 'amina@example.org', 'order' => 1, 'type' => 'mentorship', 'title' => 'Coaching', 'coach' => 'nobody@example.org', 'sessions' => 2],
            ]],
        ];
        $id = $this->as($this->orgUser)->postJson('/api/v1/programs/imports', ['mode' => 'many', 'stage' => 'disbursement'])->json('data.id');
        $this->as($this->orgUser)->postJson("/api/v1/programs/imports/{$id}/start", ['plan' => $plan])->assertOk();
        $results = ProgramImport::find($id)->progress['results'];
        $this->assertSame('created', $results['P1']['status'], json_encode($results));
        $this->assertSame('failed', $results['P2']['status']);
        $this->assertStringContainsString('must be a Business Coach', $results['P2']['message']);

        $application = ProgramApplication::where('program_id', $results['P1']['program_id'])->first();
        $milestones = ProgramMilestone::where('app_id', $application->id)->orderBy('sequence_order')->get();
        $this->assertSame('mentorship', $milestones[0]->getAttributes()['milestone_type']);
        $this->assertSame(4, (int) $milestones[0]->sessions_required);
        $this->assertSame(90, (int) $milestones[0]->session_minutes);
        $this->assertSame('group', $milestones[0]->session_format);
        $this->assertSame(\App\Models\Auth\User::where('email', 'peter.coach@example.org')->value('id'), (int) $milestones[0]->coach_user_id);
        $this->assertSame('locked', $milestones[0]->fund_release_status);
        $this->assertSame('locked', $milestones[1]->fund_release_status, 'the funding milestone waits for the mentorship one');
        $this->assertSame(20000.0, (float) $application->fresh()->awarded_amount);

        // With the switch off, a mentorship row is refused
        $this->moduleOff('mentorship');
        $id2 = $this->as($this->orgUser)->postJson('/api/v1/programs/imports', ['mode' => 'many', 'stage' => 'disbursement'])->json('data.id');
        $this->as($this->orgUser)->postJson("/api/v1/programs/imports/{$id2}/start", ['plan' => [$plan[0]]])->assertOk();
        $this->assertStringContainsString('not switched on', ProgramImport::find($id2)->progress['results']['P1']['message'] ?? '');
    }
}
