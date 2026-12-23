<?php

namespace Tests\Feature\Surveys;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationAuditLog;
use App\Models\Programs\ProgramApplication;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyParticipant;
use Tests\Feature\Access\AccessTestCase;

/**
 * The access engine and the surveys module switched on for the fixture organization. Helpers build a survey through
 * the API (as the owner) and make program participants who can answer it.
 */
abstract class SurveysTestCase extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->moduleOn('surveys');
        config(['mail.default' => 'array']);
    }

    /** A participant of the fixture program (an awarded application with an account) */
    protected function participant(array $user = [], string $status = 'awarded', $program = null): User
    {
        $person = User::factory()->create(['user_type_id' => 1] + $user);
        ProgramApplication::factory()->create([
            'program_id' => ($program ?? $this->program)->id, 'user_id' => $person->id, 'program_owner_id' => $this->orgUser->id,
            'current_round_id' => $this->round->id, 'status' => $status, 'sector' => 'Agriculture',
        ]);

        return $person->fresh();
    }

    protected function questions(): array
    {
        return [
            ['question_type' => 'rating', 'question_text' => 'How useful was the program?', 'is_required' => true,
                'translations' => ['sw' => ['text' => 'Programu ilikuwa na manufaa kiasi gani?']]],
            ['question_type' => 'multiple_choice', 'question_text' => 'Best part', 'options' => ['Training', 'Funding', 'Mentors'],
                'translations' => ['sw' => ['text' => 'Sehemu bora', 'options' => ['Mafunzo', 'Ufadhili', 'Washauri']]]],
            ['question_type' => 'long_text', 'question_text' => 'Anything else?',
                'translations' => ['sw' => ['text' => 'Kitu kingine?']]],
        ];
    }

    /** A draft survey made by the owner, sent to the fixture program's participants */
    protected function draftSurvey(array $settings = [], ?array $questions = null, ?array $targets = null): Survey
    {
        $res = $this->as($this->orgUser)->postJson('/api/v1/surveys', array_merge([
            'title' => 'End of program survey',
            'program_id' => $this->program->id,
            'languages' => ['en', 'sw'],
            'translations' => ['sw' => ['title' => 'Utafiti wa mwisho wa programu']],
            'questions' => $questions ?? $this->questions(),
        ], $settings));
        $res->assertCreated();
        $survey = Survey::findOrFail($res->json('data.id'));
        $this->as($this->orgUser)->putJson("/api/v1/surveys/{$survey->id}/targets", [
            'targets' => $targets ?? [['type' => 'program', 'id' => $this->program->id]],
        ])->assertOk();

        return $survey->fresh();
    }

    protected function openSurvey(array $settings = [], ?array $questions = null, ?array $targets = null): Survey
    {
        $survey = $this->draftSurvey($settings, $questions, $targets);
        $this->as($this->orgUser)->postJson("/api/v1/surveys/{$survey->id}/publish")->assertOk();

        return $survey->fresh();
    }

    protected function participation(Survey $survey, User $person): SurveyParticipant
    {
        return SurveyParticipant::where('survey_id', $survey->id)->where('user_id', $person->id)->firstOrFail();
    }

    /** Answers to questions() */
    protected function answersFor(Survey $survey, int $rating = 4, string $choice = 'Training', ?string $text = 'Great'): array
    {
        $ids = $survey->questions()->pluck('id')->all();

        return array_filter([(string) $ids[0] => $rating, (string) $ids[1] => $choice, (string) $ids[2] => $text], fn ($v) => $v !== null);
    }

    protected function answer(Survey $survey, User $person, array $body = []): \Illuminate\Testing\TestResponse
    {
        $p = $this->participation($survey, $person);

        return $this->as($person)->postJson("/api/v1/my/surveys/{$p->id}/submit", $body + ['answers' => $this->answersFor($survey)]);
    }

    protected function auditRows(string $action)
    {
        return OrganizationAuditLog::where('organization_id', $this->organization->id)->where('action', $action)->orderBy('id')->get();
    }
}
