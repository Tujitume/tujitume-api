<?php

namespace Tests\Feature\Surveys;

use App\Models\Communication\Notifications;
use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\SystemRoles;
use App\Modules\Surveys\Models\SurveyAnswer;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Models\SurveyResponse;
use App\Modules\Surveys\Services\SurveyRunner;
use Illuminate\Support\Facades\DB;

/**
 * Respondents: "My surveys", the form in their language, save and resume, one submission, answers checked by type,
 * consent, and anonymity (Q-06): an anonymous response cannot be linked to the person in the API, the audit or logs.
 */
class SurveyRespondTest extends SurveysTestCase
{
    public function test_my_surveys_lists_only_the_persons_own_open_and_completed_surveys(): void
    {
        $alice = $this->participant();
        $bob = $this->participant();
        $survey = $this->openSurvey(['closes_at' => now()->addDays(3)->toDateTimeString()]);
        $other = $this->openSurvey(['title' => 'Second survey']);

        $res = $this->as($alice)->getJson('/api/v1/my/surveys')->assertOk();
        $this->assertCount(2, $res->json('data.items'));
        $this->assertSame(['open' => 2, 'due' => 1, 'completed' => 0, 'missed' => 0], $res->json('data.counts'));
        $this->as($alice)->getJson('/api/v1/my/surveys?status=due')->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.survey_id', $survey->id);

        $this->answer($survey, $alice)->assertOk()->assertJsonPath('data.state', 'completed');
        $this->as($alice)->getJson('/api/v1/my/surveys?status=completed')->assertJsonCount(1, 'data.items');

        // Someone else's participation is not found
        $bobs = $this->participation($other, $bob);
        $this->as($alice)->getJson("/api/v1/my/surveys/{$bobs->id}")->assertNotFound();
        $this->as($alice)->postJson("/api/v1/my/surveys/{$bobs->id}/submit", ['answers' => $this->answersFor($other)])->assertNotFound();

        // The organization switches surveys off: nothing is shown or answerable
        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'surveys', false, null);
        $this->as($bob)->getJson('/api/v1/my/surveys')->assertOk()->assertJsonCount(0, 'data.items');
        $this->as($bob)->getJson("/api/v1/my/surveys/{$bobs->id}")->assertNotFound();
    }

    public function test_the_form_comes_in_the_language_the_respondent_picks(): void
    {
        $alice = $this->participant();
        $survey = $this->openSurvey();
        $p = $this->participation($survey, $alice);

        $sw = $this->as($alice)->getJson("/api/v1/my/surveys/{$p->id}?lang=sw")->assertOk();
        $sw->assertJsonPath('data.language', 'sw')->assertJsonPath('data.title', 'Utafiti wa mwisho wa programu')
            ->assertJsonPath('data.questions.0.text', 'Programu ilikuwa na manufaa kiasi gani?')
            ->assertJsonPath('data.questions.0.scale', ['min' => 1, 'max' => 5])
            ->assertJsonPath('data.questions.1.options.0', ['value' => 'Training', 'label' => 'Mafunzo']);
        $this->as($alice)->getJson("/api/v1/my/surveys/{$p->id}?lang=fr")->assertJsonPath('data.language', 'en')->assertJsonPath('data.title', 'End of program survey');

        // An answer given in Swahili is stored as the English option, so every language counts together
        $ids = $survey->questions()->pluck('id')->all();
        $this->answer($survey, $alice, ['answers' => [(string) $ids[0] => 5, (string) $ids[1] => 'Training'], 'language' => 'sw'])->assertOk();
        $response = SurveyResponse::where('survey_id', $survey->id)->firstOrFail();
        $this->assertSame('sw', $response->language);
        $this->assertSame('"Training"', SurveyAnswer::where('response_id', $response->id)->where('question_id', $ids[1])->value('value'));
    }

    public function test_answers_are_saved_and_resumed_and_the_draft_is_kept_encrypted(): void
    {
        $alice = $this->participant();
        $survey = $this->openSurvey();
        $p = $this->participation($survey, $alice);
        $ids = $survey->questions()->pluck('id')->all();

        $this->as($alice)->putJson("/api/v1/my/surveys/{$p->id}/draft", ['answers' => [(string) $ids[2] => 'My secret thoughts', '999999' => 'ignored'], 'language' => 'sw'])
            ->assertOk()->assertJsonPath('data.started', true)->assertJsonPath('data.draft.answers.'.$ids[2], 'My secret thoughts');
        $this->assertStringNotContainsString('My secret thoughts', (string) DB::table('survey_participants')->where('id', $p->id)->value('draft'));
        $this->assertSame('in_progress', $p->fresh()->status);

        $resume = $this->as($alice)->getJson("/api/v1/my/surveys/{$p->id}")->assertOk();
        $resume->assertJsonPath('data.language', 'sw')->assertJsonPath('data.draft.answers.'.$ids[2], 'My secret thoughts');
        $this->assertArrayNotHasKey('999999', (array) $resume->json('data.draft.answers'));

        $this->answer($survey, $alice)->assertOk();
        $this->assertNull(DB::table('survey_participants')->where('id', $p->id)->value('draft'), 'the draft is deleted at submission');
    }

    public function test_answers_are_checked_against_their_type_and_required_questions(): void
    {
        $alice = $this->participant();
        $survey = $this->openSurvey();
        $p = $this->participation($survey, $alice);
        $ids = $survey->questions()->pluck('id')->all();
        $submit = fn (array $answers) => $this->as($alice)->postJson("/api/v1/my/surveys/{$p->id}/submit", ['answers' => $answers]);

        $submit([(string) $ids[1] => 'Training'])->assertStatus(422)->assertJsonPath('errors.code', 'missing_answers')->assertJsonStructure(['errors' => ['answers.'.$ids[0]]]);
        $submit([(string) $ids[0] => 9])->assertStatus(422)->assertJsonStructure(['errors' => ['answers.'.$ids[0]]]);
        $submit([(string) $ids[0] => 3, (string) $ids[1] => 'Free lunch'])->assertStatus(422)->assertJsonStructure(['errors' => ['answers.'.$ids[1]]]);
        $this->assertSame(0, SurveyResponse::count());

        $submit([(string) $ids[0] => 3])->assertOk();
        $this->assertSame(1, SurveyResponse::count());
        $this->assertSame(1, SurveyAnswer::count(), 'skipped optional questions store nothing');
    }

    public function test_every_survey_type_is_checked_and_stored_for_counting(): void
    {
        $alice = $this->participant();
        $questions = [
            ['question_type' => 'checkbox', 'question_text' => 'Which', 'options' => ['A', 'B', 'C'], 'is_required' => true],
            ['question_type' => 'ranking', 'question_text' => 'Order', 'options' => ['A', 'B', 'C'], 'is_required' => true],
            ['question_type' => 'matrix', 'question_text' => 'Grid', 'options' => ['row:Trainers', 'row:Venue', 'col:Good', 'col:Bad'], 'is_required' => true],
            ['question_type' => 'yes_no', 'question_text' => 'Again?', 'is_required' => true],
            ['question_type' => 'true_false', 'question_text' => 'True?', 'is_required' => true],
            ['question_type' => 'number', 'question_text' => 'Jobs created', 'is_required' => true],
            ['question_type' => 'percentage', 'question_text' => 'Share', 'is_required' => true],
            ['question_type' => 'date', 'question_text' => 'When', 'is_required' => true],
            ['question_type' => 'email', 'question_text' => 'Email', 'is_required' => true],
            ['question_type' => 'url', 'question_text' => 'Site', 'is_required' => true],
            ['question_type' => 'location', 'question_text' => 'Where', 'is_required' => true],
        ];
        $survey = $this->openSurvey(['languages' => ['en']], $questions);
        $p = $this->participation($survey, $alice);
        $ids = $survey->questions()->pluck('id')->all();
        $good = [
            $ids[0] => ['A', 'C'], $ids[1] => ['C', 'A', 'B'], $ids[2] => ['Trainers' => 'Good', 'Venue' => 'Bad'], $ids[3] => 'yes', $ids[4] => false,
            $ids[5] => '12', $ids[6] => 40, $ids[7] => '2026-12-01', $ids[8] => 'alice@example.com', $ids[9] => 'https://alice.example',
            $ids[10] => ['country' => 'Kenya', 'region' => 'Nairobi'],
        ];
        $bad = [
            0 => ['A', 'Z'], 1 => ['A', 'A'], 2 => ['Trainers' => 'Great'], 3 => 'maybe', 4 => 'perhaps', 5 => 'twelve', 6 => 140,
            7 => '01/12/2026', 8 => 'not-an-email', 9 => 'javascript:alert(1)',
        ];
        foreach ($bad as $i => $value) {
            $answers = $good;
            $answers[$ids[$i]] = $value;
            $this->as($alice)->postJson("/api/v1/my/surveys/{$p->id}/submit", ['answers' => $answers])->assertStatus(422)
                ->assertJsonStructure(['errors' => ['answers.'.$ids[$i]]]);
        }
        $this->as($alice)->postJson("/api/v1/my/surveys/{$p->id}/submit", ['answers' => $good])->assertOk();
        $stored = SurveyAnswer::all()->keyBy('question_id')->map(fn ($a) => $a->decoded());
        $this->assertSame(['A', 'C'], $stored[$ids[0]]);
        $this->assertFalse($stored[$ids[4]]);
        $this->assertSame(12, $stored[$ids[5]]);
    }

    public function test_one_submission_only(): void
    {
        $alice = $this->participant();
        $survey = $this->openSurvey();
        $this->answer($survey, $alice)->assertOk();
        $this->answer($survey, $alice)->assertStatus(409)->assertJsonPath('errors.code', 'already_submitted');
        $p = $this->participation($survey, $alice);
        $this->as($alice)->putJson("/api/v1/my/surveys/{$p->id}/draft", ['answers' => []])->assertStatus(409);
        $this->assertSame(1, SurveyResponse::count());
        $this->assertSame(1, (int) $survey->fresh()->responses_count);
    }

    public function test_an_identified_response_names_the_respondent_and_is_audited(): void
    {
        $alice = $this->participant(['gender' => 'Female', 'dob' => now()->subYears(30)->toDateString()]);
        $survey = $this->openSurvey();
        $this->answer($survey, $alice)->assertOk();

        $response = SurveyResponse::firstOrFail();
        $this->assertSame($alice->id, (int) $response->user_id);
        $this->assertSame('female', $response->gender);
        $this->assertSame('25_34', $response->age_band);
        $this->assertSame('Agriculture', $response->sector);
        $this->assertNotNull($this->participation($survey, $alice)->completed_on);

        $row = $this->auditRows('survey_response_submitted')->last();
        $this->assertSame($alice->id, (int) $row->actor_user_id);
        $this->assertSame(['old' => 0, 'new' => 1], $row->changes['responses']);
        $this->assertStringNotContainsString('Great', json_encode($row->changes), 'answers never go to the audit log');
    }

    public function test_an_anonymous_response_cannot_be_linked_to_the_person(): void
    {
        $alice = $this->participant();
        $survey = $this->openSurvey(['anonymous' => true]);
        $this->answer($survey, $alice, ['answers' => $this->answersFor($survey, 2, 'Mentors', 'A very personal remark')])->assertOk();

        $response = SurveyResponse::firstOrFail();
        $this->assertNull($response->user_id);
        $this->assertNull($response->application_id);
        $this->assertSame(36, strlen($response->id), 'a random key, not a running number');
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('survey_responses', 'created_at'), 'no time of answering');
        $p = $this->participation($survey, $alice);
        $this->assertSame('completed', $p->status);
        $this->assertNull($p->completed_on, 'no day of answering on the person either');

        // The audit log has no entry naming the respondent, and no answer anywhere
        $this->assertCount(0, $this->auditRows('survey_response_submitted'));
        $everything = OrganizationAuditLog::where('organization_id', $this->organization->id)->get()->map(fn ($r) => json_encode($r->changes))->implode(' ');
        $this->assertStringNotContainsString('A very personal remark', $everything);

        // The staff never see single responses, and the participants list shows no date
        $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/responses")->assertForbidden()->assertJsonPath('errors.code', 'anonymous');
        $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/participants")->assertOk()->assertJsonPath('data.items.0.completed_on', null);

        // The scheduled run logs only the count, with nobody named
        app(SurveyRunner::class)->run();
        $row = $this->auditRows('survey_response_submitted')->last();
        $this->assertNull($row->actor_user_id);
        $this->assertSame(['old' => 0, 'new' => 1], $row->changes['responses']);
        app(SurveyRunner::class)->run();
        $this->assertCount(1, $this->auditRows('survey_response_submitted'), 'once per new total');
    }

    public function test_consent_decides_whether_a_response_is_linked_to_program_outcomes(): void
    {
        $alice = $this->participant();
        $bob = $this->participant();
        $survey = $this->openSurvey(['link_outcomes' => true, 'consent_text' => 'I agree that my answers may be compared with my program results.',
            'translations' => ['sw' => ['title' => 'Utafiti', 'consent_text' => 'Ninakubali majibu yangu yalinganishwe na matokeo yangu.']]]);

        $form = $this->as($alice)->getJson('/api/v1/my/surveys/'.$this->participation($survey, $alice)->id.'?lang=sw')->assertOk();
        $form->assertJsonPath('data.consent_text', 'Ninakubali majibu yangu yalinganishwe na matokeo yangu.')->assertJsonPath('data.link_outcomes', true);

        $this->answer($survey, $alice, ['consent' => true])->assertOk();
        $this->answer($survey, $bob, ['consent' => false])->assertOk();
        $linked = SurveyResponse::where('user_id', $alice->id)->first();
        $notLinked = SurveyResponse::where('user_id', $bob->id)->first();
        $this->assertTrue($linked->consent_given);
        $this->assertNotNull($linked->application_id);
        $this->assertFalse($notLinked->consent_given);
        $this->assertNull($notLinked->application_id);

        // A survey can make consent a condition of taking part
        $strict = $this->openSurvey(['title' => 'Strict', 'consent_required' => true, 'consent_text' => 'I agree to take part.',
            'translations' => ['sw' => ['title' => 'Kali', 'consent_text' => 'Ninakubali kushiriki.']]]);
        $this->answer($strict, $alice)->assertStatus(422)->assertJsonPath('errors.code', 'consent_required');
        $this->answer($strict, $alice, ['consent' => true])->assertOk();
    }

    public function test_a_closed_or_overdue_survey_takes_no_answers(): void
    {
        $alice = $this->participant();
        $bob = $this->participant();
        $survey = $this->openSurvey(['respond_within_days' => 2]);
        $this->participation($survey, $bob)->forceFill(['due_at' => now()->subMinute()])->save();
        $this->answer($survey, $bob)->assertStatus(422)->assertJsonPath('errors.code', 'past_due');
        $this->as($bob)->getJson('/api/v1/my/surveys?status=missed')->assertJsonCount(1, 'data.items');

        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/close")->assertOk();
        $this->answer($survey, $alice)->assertStatus(422)->assertJsonPath('errors.code', 'closed');
    }

    public function test_staff_coaches_and_providers_answer_surveys_sent_to_their_role_or_by_name(): void
    {
        $editor = $this->member('editor');
        $coach = \App\Models\Auth\User::factory()->create(['user_type_id' => 6]);
        \App\Models\Programs\Rounds\RoundReviewer::create(['round_id' => $this->round->id, 'user_id' => $coach->id, 'acceptance_status' => 'accepted']);
        $survey = $this->openSurvey(['participation' => 'required', 'program_id' => null], null, [
            ['type' => 'role', 'id' => $this->systemRole(SystemRoles::EDITOR)->id],
            ['type' => 'user', 'id' => $coach->id],
        ]);

        $this->assertEqualsCanonicalizing([$editor->id, $coach->id], SurveyParticipant::where('survey_id', $survey->id)->pluck('user_id')->all());
        $this->assertTrue(Notifications::where('receiver_id', $editor->id)->where('link', 'like', 'dashboard.programOrg.mySurveys?survey=@%')->exists());
        $this->assertTrue(Notifications::where('receiver_id', $coach->id)->where('link', 'like', 'dashboard.businessCoach.surveys?survey=@%')->exists());

        $this->as($editor)->getJson('/api/v1/my/surveys')->assertOk()->assertJsonCount(1, 'data.items');
        $this->answer($survey, $coach)->assertOk();

        // Required surveys wait in the pending-task inbox until answered
        \Illuminate\Support\Facades\Cache::flush();
        $types = collect($this->as($editor)->getJson('/api/v1/pending-tasks?fresh=1')->assertOk()->json('data.groups'))->flatMap(fn ($g) => collect($g['items'])->pluck('type'))->all();
        $this->assertContains('surveys.to_answer', $types);
    }
}
