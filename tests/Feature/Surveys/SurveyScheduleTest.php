<?php

namespace Tests\Feature\Surveys;

use App\Models\Communication\Notifications;
use App\Models\Programs\ProgramApplication;
use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Services\SurveyRunner;
use Illuminate\Support\Facades\Mail;

/**
 * Triggers (before, mid-program, after a session, at completion, follow-ups after 3, 6 or 12 months), the scheduled
 * run (opening, closing, newcomers, reminders), and reactions to cohorts and sessions. Everything is idempotent.
 */
class SurveyScheduleTest extends SurveysTestCase
{
    private function runSurveys(): array
    {
        return app(SurveyRunner::class)->run();
    }

    private function cohort(array $attributes = []): Cohort
    {
        return Cohort::create($attributes + ['organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'name' => 'Cohort A', 'status' => 'active']);
    }

    public function test_a_dated_survey_opens_and_closes_on_time_once(): void
    {
        $alice = $this->participant();
        $survey = $this->draftSurvey(['trigger_type' => 'mid_program', 'opens_at' => now()->addDays(2)->toDateTimeString(), 'closes_at' => now()->addDays(9)->toDateTimeString()]);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/publish")->assertOk()->assertJsonPath('data.status', 'scheduled');

        $this->assertSame(0, $this->runSurveys()['opened']);
        $this->travel(2)->days();
        $this->travel(1)->minutes();
        $stats = $this->runSurveys();
        $this->assertSame(1, $stats['opened']);
        $this->assertSame('open', $survey->fresh()->status);
        $this->assertSame([$alice->id], SurveyParticipant::where('survey_id', $survey->id)->pluck('user_id')->all());
        $row = $this->auditRows('survey_published')->last();
        $this->assertSame(['old' => 'scheduled', 'new' => 'open'], $row->changes['status']);
        $this->assertNull($row->actor_user_id);
        $this->assertSame(0, $this->runSurveys()['opened'], 'it opens once');

        $this->travel(8)->days();
        $this->assertSame(1, $this->runSurveys()['closed']);
        $this->assertSame('closed', $survey->fresh()->status);
        $this->assertSame(0, $this->runSurveys()['closed']);
    }

    public function test_a_follow_up_opens_three_six_or_twelve_months_after_its_anchor(): void
    {
        $this->participant();
        $missing = $this->draftSurvey(['trigger_type' => 'follow_up', 'follow_up_months' => 6]);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$missing->id}/publish")->assertStatus(422)->assertJsonStructure(['errors' => ['anchor_date']]);
        $this->as($this->orgUser)->patchJson("/api/v1/surveys/{$missing->id}", ['follow_up_months' => 4])->assertStatus(422);

        $survey = $this->draftSurvey(['trigger_type' => 'follow_up', 'follow_up_months' => 3, 'anchor_date' => now()->toDateString()]);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/publish")->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->assertSame(now()->startOfDay()->addMonthsNoOverflow(3)->toDateString(), $survey->fresh()->opens_at->toDateString());

        // From a cohort's end date
        $cohort = $this->cohort(['ends_on' => now()->addMonth()->toDateString()]);
        $fromCohort = $this->draftSurvey(['title' => 'Twelve months on', 'trigger_type' => 'follow_up', 'follow_up_months' => 12, 'anchor_cohort_id' => $cohort->id]);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$fromCohort->id}/publish")->assertOk();
        $this->assertSame(now()->addMonth()->startOfDay()->addMonthsNoOverflow(12)->toDateString(), $fromCohort->fresh()->opens_at->toDateString());

        $this->travel(3)->months();
        $this->travel(1)->hours();
        $this->runSurveys();
        $this->assertSame('open', $survey->fresh()->status);
        $this->assertSame('scheduled', $fromCohort->fresh()->status);
    }

    public function test_a_completion_survey_opens_when_the_program_or_cohort_completes(): void
    {
        $this->participant();
        $cohort = $this->cohort();
        $byCohort = $this->draftSurvey(['trigger_type' => 'program_completion', 'anchor_cohort_id' => $cohort->id]);
        $byProgram = $this->draftSurvey(['title' => 'Program done', 'trigger_type' => 'program_completion']);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$byCohort->id}/publish")->assertJsonPath('data.status', 'scheduled');
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$byProgram->id}/publish")->assertJsonPath('data.status', 'scheduled');

        $this->runSurveys();
        $this->assertSame('scheduled', $byCohort->fresh()->status);

        $cohort->update(['status' => 'completed']);
        $this->runSurveys();
        $this->assertSame('open', $byCohort->fresh()->status);
        $this->assertSame('scheduled', $byProgram->fresh()->status);

        $this->program->update(['status' => 'completed']);
        $this->runSurveys();
        $this->assertSame('open', $byProgram->fresh()->status);
    }

    public function test_session_feedback_asks_the_people_who_attended(): void
    {
        $alice = $this->participant();
        $bob = $this->participant();
        $survey = $this->draftSurvey(['trigger_type' => 'after_session', 'respond_within_days' => 3], null, []);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/publish")->assertOk()->assertJsonPath('data.status', 'open');
        $this->assertSame(0, SurveyParticipant::where('survey_id', $survey->id)->count(), 'nobody until a session ends');

        $runner = app(SurveyRunner::class);
        $this->assertSame(1, $runner->sessionCompleted((int) $this->organization->id, (int) $this->program->id, 71, [$alice->id]));
        $this->assertSame(0, $runner->sessionCompleted((int) $this->organization->id, (int) $this->program->id, 71, [$alice->id]), 'the same session twice asks nobody again');
        // Another session of the program: a new feedback for each person who attended it
        $this->assertSame(2, $runner->sessionCompleted((int) $this->organization->id, (int) $this->program->id, 72, [$alice->id, $bob->id]));
        // Another program's session: not this survey
        $this->assertSame(0, $runner->sessionCompleted((int) $this->organization->id, (int) $this->secondProgram()->id, 73, [$alice->id]));

        $rows = SurveyParticipant::where('survey_id', $survey->id)->orderBy('id')->get();
        $this->assertSame([71, 72, 72], $rows->pluck('session_key')->all());
        $this->assertSame('session', $rows[0]->source);
        $this->assertSame(now()->addDays(3)->toDateString(), $rows[0]->due_at->toDateString());
        $this->assertSame(3, Notifications::where('type', 'survey_invited')->count());

        // The calendar's own event reaches the survey (Phase 4)
        if (class_exists(\App\Modules\Calendar\Events\SessionCompleted::class)) {
            event(new \App\Modules\Calendar\Events\SessionCompleted((int) $this->organization->id, (int) $this->program->id, 74, [], [$bob->id]));
            $this->assertTrue(SurveyParticipant::where('survey_id', $survey->id)->where('session_key', 74)->where('user_id', $bob->id)->exists());
        }

        // Each session's answers are told apart
        $p = SurveyParticipant::where('survey_id', $survey->id)->where('session_key', 71)->firstOrFail();
        $this->as($alice)->postJson("/api/v1/my/surveys/{$p->id}/submit", ['answers' => $this->answersFor($survey)])->assertOk();
        $this->assertSame(71, (int) \App\Modules\Surveys\Models\SurveyResponse::firstOrFail()->session_id);
    }

    public function test_reminders_go_to_people_who_have_not_answered_each_once(): void
    {
        Mail::fake();
        $alice = $this->participant();
        $bob = $this->participant();
        $survey = $this->openSurvey(['reminder_days' => [2, 5], 'participation' => 'required']);
        $this->answer($survey, $bob)->assertOk();

        $this->assertSame(0, $this->runSurveys()['reminded']);
        $this->travel(2)->days();
        $this->travel(1)->minutes();
        $this->assertSame(1, $this->runSurveys()['reminded']);
        $this->assertSame(0, $this->runSurveys()['reminded'], 'the same reminder never goes twice');
        $this->assertSame(1, Notifications::where('receiver_id', $alice->id)->where('type', 'survey_reminder')->count());
        $this->assertSame(0, Notifications::where('receiver_id', $bob->id)->where('type', 'survey_reminder')->count());
        $this->assertSame(['old' => null, 'new' => 1], $this->auditRows('survey_reminder_sent')->last()->changes['reminders']);

        $this->travel(3)->days();
        $this->assertSame(1, $this->runSurveys()['reminded']);
        $this->assertSame(2, $this->participation($survey, $alice)->reminders_sent);
        $this->travel(10)->days();
        $this->assertSame(0, $this->runSurveys()['reminded'], 'no more than the schedule says');

        // "Remind now": once a day at most
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/remind")->assertOk()->assertJsonPath('data.sent', 1);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/remind")->assertOk()->assertJsonPath('data.sent', 0);
        $this->as($this->member('viewer'))->postJson("/api/v1/surveys/{$survey->id}/remind")->assertForbidden();
    }

    public function test_cohort_changes_ask_newcomers_and_stop_asking_people_who_left(): void
    {
        $alice = $this->participant();
        $bob = $this->participant();
        $cohort = $this->cohort();
        $member = CohortMember::create(['cohort_id' => $cohort->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'user_id' => $alice->id, 'joined_at' => now()]);
        $survey = $this->openSurvey([], null, [['type' => 'cohort', 'id' => $cohort->id]]);
        $this->assertSame([$alice->id], SurveyParticipant::where('survey_id', $survey->id)->pluck('user_id')->all());

        CohortMember::create(['cohort_id' => $cohort->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'user_id' => $bob->id, 'joined_at' => now()]);
        event(new CohortMembershipChanged((int) $this->organization->id, (int) $this->program->id, (int) $cohort->id, $bob->id, null, CohortMembershipChanged::JOINED));
        $this->assertSame('pending', $this->participation($survey, $bob)->status);

        $member->update(['left_at' => now(), 'left_reason' => 'Dropped out']);
        event(new CohortMembershipChanged((int) $this->organization->id, (int) $this->program->id, (int) $cohort->id, $alice->id, null, CohortMembershipChanged::LEFT));
        $this->assertSame('removed', $this->participation($survey, $alice)->status);
        $this->as($alice)->getJson('/api/v1/my/surveys')->assertJsonCount(0, 'data.items');
    }

    public function test_newcomers_to_a_program_are_asked_by_the_scheduled_run(): void
    {
        $this->participant();
        $survey = $this->openSurvey();
        $late = $this->participant([], 'pending');
        $this->runSurveys();
        $this->assertFalse(SurveyParticipant::where('survey_id', $survey->id)->where('user_id', $late->id)->exists(), 'an applicant is not a participant');

        ProgramApplication::where('user_id', $late->id)->update(['status' => 'awarded']);
        $this->assertSame(1, $this->runSurveys()['added']);
        $this->assertTrue(SurveyParticipant::where('survey_id', $survey->id)->where('user_id', $late->id)->exists());
    }

    public function test_the_scheduled_run_does_nothing_while_the_module_is_off(): void
    {
        $this->participant();
        $survey = $this->draftSurvey(['opens_at' => now()->addDay()->toDateTimeString()]);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/publish")->assertOk();
        $this->travel(2)->days();

        $this->moduleOff('surveys');
        $this->assertSame(['opened' => 0, 'closed' => 0, 'added' => 0, 'reminded' => 0, 'logged' => 0], $this->runSurveys());
        $this->assertSame('scheduled', $survey->fresh()->status);

        // On for the platform, off for this organization
        config(['program_modules.modules.surveys' => true]);
        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'surveys', false, null);
        $this->runSurveys();
        $this->assertSame('scheduled', $survey->fresh()->status);

        $this->artisan('surveys:run')->assertSuccessful();
    }
}
