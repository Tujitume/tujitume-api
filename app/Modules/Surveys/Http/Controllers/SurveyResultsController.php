<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Models\SurveyResponse;
use App\Modules\Surveys\Services\SurveyResults;
use App\Modules\Surveys\Support\OrganizationRecords;
use App\Modules\Surveys\Support\Segments;
use App\Modules\Surveys\Support\SurveyPayload;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Response rate, results and comparisons, individual responses (identified surveys only), program outcomes (with
 * consent) and the export (audited, Q-06).
 */
class SurveyResultsController extends SurveysBaseController
{
    public function __construct(private SurveyResults $results)
    {
    }

    /** GET surveys/{survey}/participants?status= : who was asked and whether they answered (never what) */
    public function participants(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.view');
        $data = $request->validate(['status' => ['nullable', Rule::in(SurveyParticipant::STATUSES)], 'page' => ['nullable', 'integer', 'min:1']]);
        $query = SurveyParticipant::where('survey_id', $survey->id)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s), fn ($q) => $q->where('status', '!=', 'removed'))
            ->orderBy('id');
        $total = (clone $query)->count();
        $page = (int) ($data['page'] ?? 1);
        $rows = $query->forPage($page, 50)->get();
        $people = User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $this->ok('Participants.', [
            'items' => $rows->map(fn (SurveyParticipant $p) => [
                'id' => (int) $p->id,
                'person' => ['id' => (int) $p->user_id, 'name' => OrganizationRecords::personName($people[$p->user_id] ?? null)],
                'source' => $p->source,
                'session_id' => $p->sessionId(),
                'status' => $p->status,
                'status_meta' => SurveyPayload::statusMeta('survey_participant', (string) $p->status),
                'invited_at' => $p->invited_at,
                'due_at' => $p->due_at,
                // An anonymous survey keeps no date of answering
                'completed_on' => $survey->anonymous ? null : $p->completed_on?->toDateString(),
                'reminders_sent' => (int) $p->reminders_sent,
                'last_reminded_at' => $p->last_reminded_at,
            ])->values()->all(),
            'meta' => ['page' => $page, 'per_page' => 50, 'total' => $total],
            'rate' => $this->results->rate($survey),
        ]);
    }

    /** GET surveys/{survey}/results?group_by=&cohort_id=&program_id=&session_id=&language=&from=&to= */
    public function results(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.view');
        $data = $request->validate([
            'group_by' => ['nullable', Rule::in(Segments::DIMENSIONS)],
            'cohort_id' => ['nullable', 'integer'],
            'program_id' => ['nullable', 'integer'],
            'session_id' => ['nullable', 'integer'],
            'language' => ['nullable', 'string', 'max:5'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        return $this->ok('Results.', [
            'rate' => $this->results->rate($survey),
            'results' => $this->results->results($survey, $data['group_by'] ?? null, $data),
            'filters_applied' => ! $survey->anonymous,
        ]);
    }

    /** GET surveys/{survey}/outcomes: results by the respondents' program outcome (identified, consenting responses) */
    public function outcomes(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.view');
        if ($survey->anonymous || ! $survey->link_outcomes) {
            throw new AccessRefused('This survey is not linked to program results.', 'not_linked', 422);
        }

        return $this->ok('Outcomes.', [
            'consenting' => SurveyResponse::where('survey_id', $survey->id)->where('consent_given', true)->whereNotNull('application_id')->count(),
            'results' => $this->results->outcomes($survey),
        ]);
    }

    /** GET surveys/{survey}/responses?page= : each response with its respondent (identified surveys only) */
    public function responses(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.view');
        if ($survey->anonymous) {
            throw new AccessRefused('An anonymous survey shows results only, never single responses.', 'anonymous', 403);
        }
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1']]);

        return $this->ok('Responses.', $this->results->responses($survey, (int) ($data['page'] ?? 1)));
    }

    /** GET surveys/{survey}/export : a CSV of the responses (audited) */
    public function export(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.export');
        $count = SurveyResponse::shownFor($survey)->count();
        if ($survey->anonymous && $count < SurveyResults::MIN_GROUP) {
            throw new AccessRefused('An anonymous survey can be exported once it has '.SurveyResults::MIN_GROUP.' responses.', 'too_few_responses', 422, ['min_group' => SurveyResults::MIN_GROUP]);
        }
        ['header' => $header, 'rows' => $rows] = $this->results->exportRows($survey);
        AccessAudit::log((int) $survey->organization_id, $request->user(), 'survey_exported', 'survey', (int) $survey->id, $survey->title, [
            'format' => ['old' => null, 'new' => 'csv'],
            'rows' => ['old' => null, 'new' => count($rows)],
            'anonymous' => ['old' => null, 'new' => (bool) $survey->anonymous],
        ]);

        $name = 'survey-'.$survey->id.'-'.now()->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
