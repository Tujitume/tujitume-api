<?php

namespace Tests\Feature\Surveys;

use App\Models\Communication\Notifications;
use App\Models\Programs\Program;
use App\Modules\Access\SystemRoles;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyBankQuestion;
use App\Modules\Surveys\Models\SurveyParticipant;

/**
 * Staff side: the switch, permissions (Q-16), tenant isolation, scope, question types (the round engine's list),
 * targets, publishing rules, locking after answers, the question bank, templates and the life of a survey, audited.
 */
class SurveyBuilderTest extends SurveysTestCase
{
    public function test_guests_are_refused_and_the_module_answers_404_while_off(): void
    {
        $this->getJson('/api/v1/surveys')->assertUnauthorized();
        $this->getJson('/api/v1/my/surveys')->assertUnauthorized();

        $this->as($this->orgUser)->getJson('/api/v1/surveys')->assertOk();

        $this->moduleOff('surveys');
        $this->as($this->orgUser)->getJson('/api/v1/surveys')->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->as($this->applicantUser)->getJson('/api/v1/my/surveys')->assertNotFound();

        config(['program_modules.modules.surveys' => true]);
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/surveys')->assertNotFound();
    }

    public function test_people_outside_the_team_never_reach_staff_routes(): void
    {
        $this->as($this->applicantUser)->getJson('/api/v1/surveys')->assertNotFound();
        $this->as($this->applicantUser)->postJson('/api/v1/surveys', ['title' => 'x'])->assertNotFound();
    }

    public function test_the_system_roles_get_what_q16_says(): void
    {
        $survey = $this->draftSurvey();
        $viewer = $this->member('viewer');
        $editor = $this->member('editor');
        $coach = $this->member('internal_reviewer');

        // Viewer: view (and export, D-014), nothing else
        $this->as($viewer)->getJson('/api/v1/surveys')->assertOk()->assertJsonCount(1, 'data.items');
        $this->as($viewer)->getJson("/api/v1/surveys/{$survey->id}")->assertOk();
        $this->as($viewer)->postJson('/api/v1/surveys', ['title' => 'Mine'])->assertForbidden();
        $this->as($viewer)->patchJson("/api/v1/surveys/{$survey->id}", ['title' => 'New'])->assertForbidden();

        // Editor: create, edit, publish; not delete
        $this->as($editor)->postJson('/api/v1/surveys', ['title' => 'Editor survey', 'program_id' => $this->program->id])->assertCreated();
        $this->as($editor)->patchJson("/api/v1/surveys/{$survey->id}", ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.title', 'Renamed');
        $this->as($editor)->postJson("/api/v1/surveys/{$survey->id}/publish")->assertOk()->assertJsonPath('data.status', 'open');
        $this->as($editor)->postJson("/api/v1/surveys/{$survey->id}/close")->assertOk();
        $this->as($editor)->deleteJson("/api/v1/surveys/{$survey->id}")->assertForbidden();

        // Business Coach: no staff permissions (they answer as respondents)
        $this->as($coach)->getJson('/api/v1/surveys')->assertForbidden();

        // Admin and Super Admin: everything
        $this->as($this->admin())->deleteJson("/api/v1/surveys/{$survey->id}")->assertOk();
        $this->assertSoftDeleted('surveys', ['id' => $survey->id]);
    }

    public function test_another_organizations_surveys_are_not_found(): void
    {
        [$otherOwner, $otherOrg] = $this->otherOrganization();
        $this->moduleOn('surveys', $otherOrg);
        $mine = $this->draftSurvey();

        $this->as($otherOwner)->getJson("/api/v1/surveys/{$mine->id}")->assertNotFound()->assertJsonPath('errors.code', 'not_found');
        $this->as($otherOwner)->patchJson("/api/v1/surveys/{$mine->id}", ['title' => 'x'])->assertNotFound();
        $this->as($otherOwner)->deleteJson("/api/v1/surveys/{$mine->id}")->assertNotFound();
        $this->as($otherOwner)->getJson("/api/v1/surveys/{$mine->id}/results")->assertNotFound();
        $this->as($otherOwner)->getJson("/api/v1/surveys/{$mine->id}/export")->assertNotFound();
        $this->as($otherOwner)->getJson('/api/v1/surveys')->assertOk()->assertJsonCount(0, 'data.items');

        // Their program cannot be used here either
        $theirProgram = Program::where('user_id', $otherOwner->id)->firstOrFail();
        $this->as($this->orgUser)->postJson('/api/v1/surveys', ['title' => 'x', 'program_id' => $theirProgram->id])->assertNotFound();
        $this->as($this->orgUser)->putJson("/api/v1/surveys/{$mine->id}/targets", ['targets' => [['type' => 'user', 'id' => $otherOwner->id]]])->assertNotFound();
    }

    public function test_a_role_given_for_one_program_sees_and_targets_only_that_program(): void
    {
        $second = $this->secondProgram();
        $role = $this->customRole(['surveys.view' => 'assignment', 'surveys.create' => 'assignment', 'surveys.edit' => 'assignment'], 'M&E Officer');
        // Base role Viewer (surveys.view everywhere); creating and editing come only from the role, for one program
        $officer = $this->member('viewer');
        $this->give($officer, $role, 'programs', [$this->program->id]);

        $mine = $this->draftSurvey();
        $other = $this->draftSurvey(['program_id' => $second->id], null, [['type' => 'program', 'id' => $second->id]]);

        // Create: in their program yes, organization-wide or another program no
        $this->as($officer)->postJson('/api/v1/surveys', ['title' => 'Mine', 'program_id' => $this->program->id])->assertCreated();
        $this->as($officer)->postJson('/api/v1/surveys', ['title' => 'Other', 'program_id' => $second->id])->assertForbidden();
        $this->as($officer)->postJson('/api/v1/surveys', ['title' => 'Org wide'])->assertForbidden();

        // Edit: their program's survey yes, the other no
        $this->as($officer)->patchJson("/api/v1/surveys/{$mine->id}", ['title' => 'Mine renamed'])->assertOk();
        $this->as($officer)->patchJson("/api/v1/surveys/{$other->id}", ['title' => 'No'])->assertForbidden();
    }

    public function test_a_program_scoped_role_lists_only_its_programs_surveys(): void
    {
        $second = $this->secondProgram();
        $role = $this->customRole(['surveys.view' => 'assignment'], 'Program Survey Reader');
        $person = \App\Models\Auth\User::factory()->create(['user_type_id' => 4, 'organization_id' => $this->organization->id]);
        \App\Models\Auth\OrganizationUserRole::create([
            'organization_id' => $this->organization->id, 'user_id' => $person->id, 'role_id' => $this->legacyRole('internal_reviewer')->id,
            'status' => 'active', 'accepted_at' => now(), 'invited_at' => now(),
        ]);
        $this->give($person, $role, 'programs', [$this->program->id]);
        $mine = $this->draftSurvey();
        $other = $this->draftSurvey(['program_id' => $second->id], null, [['type' => 'program', 'id' => $second->id]]);
        $template = $this->as($this->orgUser)->postJson('/api/v1/surveys', ['title' => 'Exit template', 'is_template' => true])->json('data.id');

        $ids = collect($this->as($person)->getJson('/api/v1/surveys')->assertOk()->json('data.items'))->pluck('id')->all();
        sort($ids);
        $this->assertSame([$mine->id, $template], $ids, 'their program and the organization\'s templates');
        $this->as($person)->getJson("/api/v1/surveys/{$other->id}")->assertForbidden();
    }

    public function test_question_types_come_from_the_round_engine_and_are_checked(): void
    {
        $types = collect($this->as($this->orgUser)->getJson('/api/v1/surveys/options')->assertOk()->json('data.question_types'))->pluck('value');
        $this->assertCount(count(config('options.question_types')) - 3, $types);
        $this->assertNotContains('knockout', $types);
        $this->assertNotContains('file_upload', $types);
        $this->assertNotContains('signature', $types);
        $this->assertContains('matrix', $types);

        $bad = fn (array $q) => $this->as($this->orgUser)->postJson('/api/v1/surveys', ['title' => 'x', 'questions' => [$q]]);
        $bad(['question_type' => 'knockout', 'question_text' => 'Eligible?'])->assertStatus(422)->assertJsonPath('errors.code', 'invalid');
        $bad(['question_type' => 'file_upload', 'question_text' => 'Upload'])->assertStatus(422);
        $bad(['question_type' => 'multiple_choice', 'question_text' => 'Pick', 'options' => ['Only one']])->assertStatus(422)->assertJsonStructure(['errors' => ['questions.0.options']]);
        $bad(['question_type' => 'matrix', 'question_text' => 'Grid', 'options' => ['row:A', 'col:Yes']])->assertStatus(422);
        $bad(['question_type' => 'linear_scale', 'question_text' => 'Scale', 'options' => ['min:5', 'max:2']])->assertStatus(422);
        $bad(['question_type' => 'dropdown', 'question_text' => 'Pick', 'options' => ['A', 'B'], 'translations' => ['sw' => ['text' => 'Chagua', 'options' => ['A']]]])->assertStatus(422);

        // Aliases of the engine are read as their stored type
        $res = $bad(['question_type' => 'checkboxes', 'question_text' => 'Which', 'options' => ['A', 'B']])->assertCreated();
        $this->assertSame('checkbox', $res->json('data.questions.0.question_type'));
    }

    public function test_targets_must_be_the_organizations_own(): void
    {
        $survey = $this->draftSurvey();
        $stranger = \App\Models\Auth\User::factory()->create(['user_type_id' => 1]);
        $put = fn (array $targets) => $this->as($this->orgUser)->putJson("/api/v1/surveys/{$survey->id}/targets", ['targets' => $targets]);

        $put([['type' => 'user', 'id' => $stranger->id]])->assertNotFound();
        $put([['type' => 'role', 'id' => 999999]])->assertNotFound();
        $put([['type' => 'cohort', 'id' => 999999]])->assertNotFound();
        $put([['type' => 'program', 'id' => $this->secondProgram()->id]])->assertStatus(422); // a program survey goes to its own program
        $put([['type' => 'nonsense', 'id' => 1]])->assertStatus(422);

        $participant = $this->participant();
        $put([
            ['type' => 'program', 'id' => $this->program->id, 'audience' => 'applicants'],
            ['type' => 'role', 'id' => $this->systemRole(SystemRoles::EDITOR)->id],
            ['type' => 'user', 'id' => $participant->id],
        ])->assertOk()->assertJsonCount(3, 'data.targets');
        $this->assertSame(['old' => ['program:'.$this->program->id], 'new' => ['program:'.$this->program->id, 'role:'.$this->systemRole(SystemRoles::EDITOR)->id, 'user:'.$participant->id]],
            $this->auditRows('survey_updated')->last()->changes['targets']);
    }

    public function test_publishing_checks_the_survey_and_asks_its_audience(): void
    {
        $alice = $this->participant(['first_name' => 'Alice']);
        $this->participant([], 'pending'); // an applicant, not a participant
        $editor = $this->member('editor');

        // Swahili offered but a question is not translated
        $survey = $this->draftSurvey([], [['question_type' => 'yes_no', 'question_text' => 'Would you recommend us?']]);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/publish")->assertStatus(422)
            ->assertJsonPath('errors.code', 'not_ready')->assertJsonStructure(['errors' => ['questions.0.translations.sw']]);

        // Anonymous surveys never link outcomes, and never ask for an email
        $anon = $this->draftSurvey(['anonymous' => true, 'link_outcomes' => true, 'consent_text' => 'I agree', 'languages' => ['en']],
            [['question_type' => 'email', 'question_text' => 'Your email']]);
        $res = $this->as($this->orgUser)->postJson("/api/v1/surveys/{$anon->id}/publish")->assertStatus(422);
        $this->assertArrayHasKey('link_outcomes', $res->json('errors'));
        $this->assertArrayHasKey('questions.0.question_type', $res->json('errors'));

        // Linking outcomes needs a consent statement
        $linked = $this->draftSurvey(['link_outcomes' => true, 'languages' => ['en']]);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$linked->id}/publish")->assertStatus(422)->assertJsonStructure(['errors' => ['consent_text']]);

        // Ready: it opens and the program's participants are asked and told
        $ready = $this->draftSurvey(['participation' => 'required']);
        $this->as($editor)->postJson("/api/v1/surveys/{$ready->id}/publish")->assertOk()->assertJsonPath('data.status', 'open');
        $this->assertSame([$alice->id], SurveyParticipant::where('survey_id', $ready->id)->pluck('user_id')->all());
        $this->assertTrue(Notifications::where('receiver_id', $alice->id)->where('type', 'survey_invited')->where('link', 'like', 'dashboard.entrepreneur.surveys?survey=@%')->exists());
        $row = $this->auditRows('survey_published')->last();
        $this->assertSame(['old' => 'draft', 'new' => 'open'], $row->changes['status']);
        $this->assertSame($editor->id, (int) $row->actor_user_id);

        // Publishing twice is refused
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$ready->id}/publish")->assertStatus(422)->assertJsonPath('errors.code', 'invalid_status');
    }

    public function test_a_future_opening_date_schedules_the_survey(): void
    {
        $survey = $this->draftSurvey(['opens_at' => now()->addDays(3)->toDateTimeString(), 'closes_at' => now()->addDays(10)->toDateTimeString()]);
        $this->participant();
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/publish")->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->assertSame(0, SurveyParticipant::where('survey_id', $survey->id)->count());

        // A closing date before the opening date is refused
        $this->as($this->orgUser)->postJson('/api/v1/surveys', ['title' => 'x', 'opens_at' => now()->addDays(5)->toDateTimeString(), 'closes_at' => now()->addDay()->toDateTimeString()])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['closes_at']]);
    }

    public function test_questions_lock_once_people_have_answered_but_wording_can_still_change(): void
    {
        $person = $this->participant();
        $survey = $this->openSurvey();
        $this->answer($survey, $person)->assertOk();
        $questions = collect($this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}")->json('data.questions'));

        $changedType = $questions->map(fn ($q) => ['id' => $q['id']])->all();
        $changedType[0]['question_type'] = 'number';
        $this->as($this->orgUser)->putJson("/api/v1/surveys/{$survey->id}/questions", ['questions' => $changedType])->assertStatus(422)->assertJsonPath('errors.code', 'has_responses');
        $this->as($this->orgUser)->putJson("/api/v1/surveys/{$survey->id}/questions", ['questions' => array_slice($questions->map(fn ($q) => ['id' => $q['id']])->all(), 1)])
            ->assertStatus(422)->assertJsonPath('errors.code', 'has_responses');

        $reworded = $questions->map(fn ($q) => ['id' => $q['id']])->all();
        $reworded[0]['question_text'] = 'How useful was the program for your business?';
        $this->as($this->orgUser)->putJson("/api/v1/surveys/{$survey->id}/questions", ['questions' => $reworded])->assertOk()
            ->assertJsonPath('data.questions.0.question_text', 'How useful was the program for your business?');

        $this->as($this->orgUser)->patchJson("/api/v1/surveys/{$survey->id}", ['anonymous' => true])->assertStatus(422);
    }

    public function test_the_question_bank_is_shared_in_the_organization(): void
    {
        $editor = $this->member('editor');
        $res = $this->as($editor)->postJson('/api/v1/surveys/bank', [
            'category' => 'Satisfaction', 'question_type' => 'linear_scale', 'question_text' => 'How likely are you to recommend the program?',
            'options' => ['min:0', 'max:10'], 'translations' => ['sw' => ['text' => 'Una uwezekano gani wa kupendekeza programu?']],
        ])->assertCreated();
        $bankId = $res->json('data.id');
        $this->as($this->member('viewer'))->getJson('/api/v1/surveys/bank')->assertOk()->assertJsonPath('data.items.0.id', $bankId)->assertJsonPath('data.categories.0', 'Satisfaction');

        // A survey copies it; the copy stays when the bank question is deleted
        $survey = $this->as($this->orgUser)->postJson('/api/v1/surveys', ['title' => 'NPS', 'questions' => [['bank_question_id' => $bankId, 'is_required' => true]]])
            ->assertCreated();
        $this->assertSame('linear_scale', $survey->json('data.questions.0.question_type'));
        $this->assertSame(['min:0', 'max:10'], $survey->json('data.questions.0.options'));
        $this->assertSame(1, SurveyBankQuestion::find($bankId)->times_used);

        // The builder sends a bank copy with its own wording: what it sent wins, the rest comes from the bank
        $edited = $this->as($this->orgUser)->postJson('/api/v1/surveys', ['title' => 'NPS 2', 'questions' => [[
            'bank_question_id' => $bankId, 'question_text' => 'Would you recommend the program to a friend?', 'is_required' => false,
        ]]])->assertCreated();
        $this->assertSame('Would you recommend the program to a friend?', $edited->json('data.questions.0.question_text'));
        $this->assertFalse($edited->json('data.questions.0.is_required'));
        $this->assertSame(['min:0', 'max:10'], $edited->json('data.questions.0.options'));
        $this->assertSame('Una uwezekano gani wa kupendekeza programu?', $edited->json('data.questions.0.translations.sw.text'));
        $this->assertSame(2, SurveyBankQuestion::find($bankId)->times_used);

        $this->as($editor)->deleteJson("/api/v1/surveys/bank/{$bankId}")->assertForbidden();
        $this->as($this->orgUser)->deleteJson("/api/v1/surveys/bank/{$bankId}")->assertOk();
        $this->assertSame(1, Survey::find($survey->json('data.id'))->questions()->count());
        $this->assertNotEmpty($this->auditRows('survey_deleted')->where('subject_type', 'survey_bank_question'));

        // Another organization's bank question
        [$otherOwner, $otherOrg] = $this->otherOrganization();
        $this->moduleOn('surveys', $otherOrg);
        $theirs = $this->as($otherOwner)->postJson('/api/v1/surveys/bank', ['question_type' => 'yes_no', 'question_text' => 'Theirs'])->json('data.id');
        $this->as($this->orgUser)->patchJson("/api/v1/surveys/bank/{$theirs}", ['question_text' => 'Mine now'])->assertNotFound();
        $this->as($this->orgUser)->postJson('/api/v1/surveys', ['title' => 'x', 'questions' => [['bank_question_id' => $theirs]]])->assertNotFound();
    }

    public function test_templates_are_copied_into_surveys_and_never_published(): void
    {
        $template = $this->as($this->orgUser)->postJson('/api/v1/surveys', [
            'title' => 'Post-training feedback', 'is_template' => true, 'trigger_type' => 'after_session', 'questions' => $this->questions(),
        ])->assertCreated()->json('data.id');
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$template}/publish")->assertStatus(422);
        $this->as($this->orgUser)->putJson("/api/v1/surveys/{$template}/targets", ['targets' => []])->assertStatus(422)->assertJsonPath('errors.code', 'template');

        $copy = $this->as($this->member('editor'))->postJson("/api/v1/surveys/{$template}/duplicate", ['title' => 'Workshop 1 feedback', 'program_id' => $this->program->id])
            ->assertCreated();
        $copy->assertJsonPath('data.is_template', false)->assertJsonPath('data.template_id', $template)->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.program.id', $this->program->id)->assertJsonPath('data.trigger.type', 'after_session')->assertJsonCount(3, 'data.questions');
        $this->assertSame(['old' => null, 'new' => $template], $this->auditRows('survey_created')->last()->changes['copied_from']);
    }

    public function test_close_archive_and_delete_follow_the_life_of_a_survey(): void
    {
        $survey = $this->openSurvey();
        $this->as($this->orgUser)->deleteJson("/api/v1/surveys/{$survey->id}")->assertStatus(422)->assertJsonPath('errors.code', 'close_first');
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/archive")->assertStatus(422)->assertJsonPath('errors.code', 'close_first');

        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame(['old' => 'open', 'new' => 'closed'], $this->auditRows('survey_closed')->last()->changes['status']);

        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/reopen", ['closes_at' => now()->subDay()->toDateTimeString()])->assertStatus(422);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/reopen", ['closes_at' => now()->addWeek()->toDateTimeString()])->assertOk()->assertJsonPath('data.status', 'open');
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/close")->assertOk();

        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->as($this->orgUser)->patchJson("/api/v1/surveys/{$survey->id}", ['title' => 'x'])->assertStatus(422)->assertJsonPath('errors.code', 'archived');
        $this->assertSame(['old' => 'closed', 'new' => 'archived'], $this->auditRows('survey_archived')->last()->changes['status']);

        $this->as($this->orgUser)->deleteJson("/api/v1/surveys/{$survey->id}")->assertOk();
        $this->assertSame(['old' => 'archived', 'new' => 'deleted'], $this->auditRows('survey_deleted')->last()->changes['status']);
    }

    public function test_settings_changes_are_audited_with_old_and_new_values(): void
    {
        $survey = $this->draftSurvey();
        $created = $this->auditRows('survey_created')->last();
        $this->assertSame(['old' => null, 'new' => 'End of program survey'], $created->changes['title']);

        $this->as($this->orgUser)->patchJson("/api/v1/surveys/{$survey->id}", [
            'title' => 'Exit survey', 'participation' => 'required', 'reminder_days' => [7, 3], 'consent_text' => 'You may stop at any time.',
        ])->assertOk()->assertJsonPath('data.reminder_days', [3, 7]);
        $changes = $this->auditRows('survey_updated')->last()->changes;
        $this->assertSame(['old' => 'End of program survey', 'new' => 'Exit survey'], $changes['title']);
        $this->assertSame(['old' => 'optional', 'new' => 'required'], $changes['participation']);
        $this->assertSame(['old' => false, 'new' => true], $changes['consent_text_set']);
        $this->assertArrayNotHasKey('consent_text', $changes, 'texts people agree to are not copied into the log');
    }
}
