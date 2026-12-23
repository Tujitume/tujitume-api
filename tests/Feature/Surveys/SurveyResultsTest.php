<?php

namespace Tests\Feature\Surveys;

use App\Models\Programs\ProgramApplication;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;

/**
 * Response rate, charts data, cohort and demographic comparisons, outcomes with consent, individual responses and the
 * audited export; for anonymous surveys the 5-or-more rule (Q-06), with no way round it by subtraction or filters.
 */
class SurveyResultsTest extends SurveysTestCase
{
    private function cohort(string $name, array $people): Cohort
    {
        $cohort = Cohort::create(['organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'name' => $name, 'status' => 'active']);
        foreach ($people as $person) {
            $application = ProgramApplication::where('program_id', $this->program->id)->where('user_id', $person->id)->first();
            CohortMember::create(['cohort_id' => $cohort->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id,
                'application_id' => $application?->id, 'user_id' => $person->id, 'joined_at' => now()]);
        }

        return $cohort;
    }

    public function test_results_count_every_answer_for_the_charts(): void
    {
        $people = [$this->participant(), $this->participant(), $this->participant(), $this->participant()];
        $survey = $this->openSurvey();
        $this->answer($survey, $people[0], ['answers' => $this->answersFor($survey, 5, 'Training', 'Loved it')])->assertOk();
        $this->answer($survey, $people[1], ['answers' => $this->answersFor($survey, 4, 'Training', null)])->assertOk();
        $this->answer($survey, $people[2], ['answers' => $this->answersFor($survey, 3, 'Funding', 'More money')])->assertOk();

        $res = $this->as($this->member('viewer'))->getJson("/api/v1/surveys/{$survey->id}/results")->assertOk();
        $res->assertJsonPath('data.rate.asked', 4)->assertJsonPath('data.rate.completed', 3)->assertJsonPath('data.rate.rate', 75);
        $res->assertJsonPath('data.results.responses', 3)->assertJsonPath('data.results.suppressed', false);

        $rating = $res->json('data.results.questions.0');
        $this->assertSame('scale', $rating['chart']);
        $this->assertEquals(4, $rating['average']);
        $this->assertSame([0, 0, 1, 1, 1], array_column($rating['options'], 'count'));

        $choice = $res->json('data.results.questions.1');
        $this->assertSame(['Training' => 2, 'Funding' => 1, 'Mentors' => 0], array_combine(array_column($choice['options'], 'value'), array_column($choice['options'], 'count')));

        $text = $res->json('data.results.questions.2');
        $this->assertSame(2, $text['answered']);
        $this->assertSame(1, $text['skipped']);
        $this->assertEqualsCanonicalizing(['Loved it', 'More money'], $text['answers']);

        // Filters narrow an identified survey's results
        $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/results?language=sw")->assertJsonPath('data.results.responses', 0);
    }

    public function test_results_compare_cohorts_and_demographics(): void
    {
        $women = [$this->participant(['gender' => 'female']), $this->participant(['gender' => 'F'])];
        $man = $this->participant(['gender' => 'Male']);
        $this->cohort('Cohort A', $women);
        $this->cohort('Cohort B', [$man]);
        $survey = $this->openSurvey();
        foreach ($women as $w) {
            $this->answer($survey, $w, ['answers' => $this->answersFor($survey, 5)])->assertOk();
        }
        $this->answer($survey, $man, ['answers' => $this->answersFor($survey, 2)])->assertOk();

        $byCohort = $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/results?group_by=cohort")->assertOk()->json('data.results.groups');
        $this->assertSame(['Cohort A', 'Cohort B'], array_column($byCohort, 'label'));
        $this->assertEquals(5, $byCohort[0]['questions'][0]['average']);
        $this->assertEquals(2, $byCohort[1]['questions'][0]['average']);

        $byGender = $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/results?group_by=gender")->json('data.results.groups');
        $this->assertSame(['female' => 2, 'male' => 1], array_combine(array_column($byGender, 'key'), array_column($byGender, 'responses')));

        // The response rate per cohort comes from who was asked
        $rate = $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/participants")->json('data.rate.by_cohort');
        $this->assertSame([2, 1], array_column($rate, 'completed'));
    }

    public function test_anonymous_results_need_five_responses_per_group_and_cannot_be_subtracted(): void
    {
        $women = [];
        for ($i = 0; $i < 9; $i++) {
            $women[] = $this->participant(['gender' => 'female']);
        }
        $men = [];
        for ($i = 0; $i < 5; $i++) {
            $men[] = $this->participant(['gender' => 'male']);
        }
        $other = $this->participant(['gender' => 'non-binary']);
        $late = $this->participant(['gender' => 'female']);
        $survey = $this->openSurvey(['anonymous' => true]);

        foreach (array_slice($women, 0, 4) as $w) {
            $this->answer($survey, $w)->assertOk();
        }
        $few = $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/results")->assertOk();
        $few->assertJsonPath('data.results.suppressed', true)->assertJsonPath('data.results.responses', 0)->assertJsonPath('data.results.waiting', 4)
            ->assertJsonPath('data.results.questions', [])->assertJsonPath('data.results.min_group', 5);
        $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/export")->assertStatus(422)->assertJsonPath('errors.code', 'too_few_responses');

        foreach (array_merge(array_slice($women, 4), $men, [$other]) as $person) {
            $this->answer($survey, $person)->assertOk();
        }
        $res = $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/results?group_by=gender&language=sw")->assertOk();
        $res->assertJsonPath('data.results.suppressed', false)->assertJsonPath('data.results.responses', 15)->assertJsonPath('data.results.waiting', 0)
            ->assertJsonPath('data.filters_applied', false);
        $groups = collect($res->json('data.results.groups'))->keyBy('key');
        $this->assertFalse($groups['female']['suppressed']);
        $this->assertTrue($groups['other']['suppressed'], 'a group of one is hidden');
        $this->assertTrue($groups['male']['suppressed'], 'and the next smallest too, so 15 - 9 - 5 cannot reveal the one');
        $this->assertSame([], $groups['other']['questions']);

        // One more answer changes nothing shown, so comparing before and after reveals nothing about that person
        $this->answer($survey, $late)->assertOk();
        $after = $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/results?group_by=gender")->assertOk();
        $after->assertJsonPath('data.results.responses', 15)->assertJsonPath('data.results.waiting', 1);
        $this->assertSame($res->json('data.results.questions'), $after->json('data.results.questions'));
        $this->assertSame(16, $after->json('data.rate.completed'));
    }

    public function test_an_anonymous_export_has_no_names_no_dates_and_is_audited(): void
    {
        $people = [];
        for ($i = 0; $i < 5; $i++) {
            $people[] = $this->participant(['first_name' => 'Person'.$i, 'email' => "person{$i}@example.com"]);
        }
        $sixth = $this->participant();
        $survey = $this->openSurvey(['anonymous' => true]);
        foreach ($people as $person) {
            $this->answer($survey, $person)->assertOk();
        }

        $res = $this->as($this->member('viewer'))->get("/api/v1/surveys/{$survey->id}/export")->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringContainsString('How useful was the program?', $csv);
        foreach ($people as $person) {
            $this->assertStringNotContainsString($person->email, $csv);
            $this->assertStringNotContainsString($person->first_name, $csv);
        }
        $this->assertStringNotContainsString(now()->toDateString(), $csv);
        $this->assertCount(6, array_filter(explode("\n", trim($csv))), 'a header and five rows');

        $row = $this->auditRows('survey_exported')->last();
        $this->assertSame(['old' => null, 'new' => 5], $row->changes['rows']);
        $this->assertSame(['old' => null, 'new' => true], $row->changes['anonymous']);

        $this->as($this->member('internal_reviewer'))->get("/api/v1/surveys/{$survey->id}/export")->assertForbidden();

        // A sixth answer waits for four more before it is in an export
        $this->answer($survey, $sixth)->assertOk();
        $again = $this->as($this->orgUser)->get("/api/v1/surveys/{$survey->id}/export")->assertOk()->streamedContent();
        $this->assertCount(6, array_filter(explode("\n", trim($again))));
    }

    public function test_an_identified_export_and_the_response_list_name_the_respondents(): void
    {
        $alice = $this->participant(['first_name' => 'Alice', 'last_name' => 'Wanjiru']);
        $survey = $this->openSurvey();
        $this->answer($survey, $alice, ['answers' => $this->answersFor($survey, 4, 'Training', '=HYPERLINK("http://x")')])->assertOk();

        $csv = $this->as($this->orgUser)->get("/api/v1/surveys/{$survey->id}/export")->assertOk()->streamedContent();
        $this->assertStringContainsString('Alice Wanjiru', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv, 'a formula is never run by a spreadsheet');

        $list = $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/responses")->assertOk();
        $list->assertJsonPath('data.items.0.respondent.name', 'Alice Wanjiru')->assertJsonPath('data.meta.total', 1);
        $qid = $survey->questions()->value('id');
        $this->assertSame(4, $list->json('data.items.0.answers.'.$qid));
    }

    public function test_outcomes_use_only_responses_whose_respondent_consented(): void
    {
        $awarded = [$this->participant(), $this->participant()];
        $completed = $this->participant([], 'completed');
        $refuses = $this->participant();
        $survey = $this->openSurvey(['link_outcomes' => true, 'consent_text' => 'Compare my answers with my results.',
            'translations' => ['sw' => ['title' => 'Utafiti', 'consent_text' => 'Linganisha majibu yangu na matokeo yangu.']]]);
        foreach ($awarded as $p) {
            $this->answer($survey, $p, ['consent' => true, 'answers' => $this->answersFor($survey, 5)])->assertOk();
        }
        $this->answer($survey, $completed, ['consent' => true, 'answers' => $this->answersFor($survey, 1)])->assertOk();
        $this->answer($survey, $refuses, ['consent' => false])->assertOk();

        $res = $this->as($this->orgUser)->getJson("/api/v1/surveys/{$survey->id}/outcomes")->assertOk();
        $res->assertJsonPath('data.consenting', 3)->assertJsonPath('data.results.responses', 3);
        $groups = collect($res->json('data.results.groups'))->keyBy('key');
        $this->assertSame(2, $groups['awarded']['responses']);
        $this->assertEquals(1, $groups['completed']['questions'][0]['average']);

        $plain = $this->openSurvey(['title' => 'Not linked']);
        $this->as($this->orgUser)->getJson("/api/v1/surveys/{$plain->id}/outcomes")->assertStatus(422)->assertJsonPath('errors.code', 'not_linked');
    }
}
