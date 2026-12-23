<?php

namespace App\Modules\Surveys\Services;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyAnswer;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Models\SurveyQuestion;
use App\Modules\Surveys\Models\SurveyResponse;
use App\Modules\Surveys\Support\OrganizationRecords;
use App\Modules\Surveys\Support\SurveyQuestionTypes as Types;
use Illuminate\Support\Collection;

/**
 * Response rates, results per question (the data behind the charts), cohort and demographic comparisons, program
 * outcomes and the export. Anonymous surveys (Q-06): nothing is shown for fewer than 5 responses, a group of fewer
 * than 5 is hidden (and one more when the hidden ones together are still fewer than 5, so they cannot be worked out
 * by subtraction), no filters or dates narrow them, and no answer is ever shown with a time or a person. New
 * anonymous responses are added to results and exports 5 at a time (SurveyResponse::shownFor), so the results seen
 * before and after one person answers never differ by that one person's answers.
 */
class SurveyResults
{
    public const MIN_GROUP = 5;

    public const MAX_TEXTS = 100;

    // ── Response rate ─────────────────────────────────────────────────────────────────────────────────

    public function rate(Survey $survey): array
    {
        $rows = SurveyParticipant::where('survey_id', $survey->id)->where('status', '!=', 'removed')
            ->get(['id', 'user_id', 'source', 'status', 'session_key', 'completed_on', 'due_at']);
        $total = $rows->count();
        $completed = $rows->where('status', 'completed')->count();
        $count = fn (Collection $set) => [
            'asked' => $set->count(),
            'started' => $set->where('status', 'in_progress')->count(),
            'completed' => $set->where('status', 'completed')->count(),
            'rate' => $set->count() ? round(100 * $set->where('status', 'completed')->count() / $set->count(), 1) : 0.0,
        ];

        $bySource = [];
        foreach ($rows->groupBy('source') as $source => $set) {
            $bySource[] = ['source' => $source] + $count($set);
        }

        // Rates per cohort come from who was asked (the participants), never from the answers
        $byCohort = [];
        if (CohortDirectory::ready() && $total) {
            $names = Cohort::where('organization_id', $survey->organization_id)->pluck('name', 'id');
            $membership = [];
            foreach ($rows->pluck('user_id')->unique() as $userId) {
                foreach (CohortDirectory::cohortIdsOf((int) $userId, (int) $survey->organization_id) as $cohortId) {
                    $membership[$cohortId][] = (int) $userId;
                }
            }
            foreach ($membership as $cohortId => $userIds) {
                $byCohort[] = ['cohort' => ['id' => (int) $cohortId, 'name' => $names[$cohortId] ?? null]] + $count($rows->whereIn('user_id', $userIds));
            }
        }

        // Completions per day: from the participants for an identified survey; from the responses' day for an anonymous one
        $byDay = $survey->anonymous
            ? SurveyResponse::where('survey_id', $survey->id)->selectRaw('submitted_on as day, count(*) as c')->groupBy('submitted_on')->orderBy('submitted_on')->get()
                ->map(fn ($r) => ['day' => substr((string) $r->day, 0, 10), 'completed' => (int) $r->c])->values()->all()
            : $rows->where('status', 'completed')->filter(fn ($r) => $r->completed_on)->groupBy(fn ($r) => $r->completed_on->toDateString())
                ->map(fn ($set, $day) => ['day' => $day, 'completed' => $set->count()])->sortKeys()->values()->all();

        $sessions = [];
        if ($survey->trigger_type === 'after_session') {
            foreach ($rows->groupBy('session_key') as $sessionKey => $set) {
                $sessions[] = ['session_id' => (int) $sessionKey ?: null] + $count($set);
            }
        }

        return [
            'asked' => $total,
            'pending' => $rows->where('status', 'pending')->count(),
            'started' => $rows->where('status', 'in_progress')->count(),
            'completed' => $completed,
            'rate' => $total ? round(100 * $completed / $total, 1) : 0.0,
            'responses' => (int) SurveyResponse::where('survey_id', $survey->id)->count(),
            'overdue' => $rows->whereIn('status', ['pending', 'in_progress'])->filter(fn ($r) => $r->due_at && $r->due_at->isPast())->count(),
            'by_source' => $bySource,
            'by_cohort' => $byCohort,
            'by_session' => $sessions,
            'by_day' => $byDay,
        ];
    }

    // ── Results and comparisons ───────────────────────────────────────────────────────────────────────

    /**
     * @param  string|null  $groupBy  one of Segments::DIMENSIONS, or "outcome" (see outcomes())
     * @param  array  $filters  cohort_id, program_id, session_id, language, from, to (identified surveys only)
     */
    public function results(Survey $survey, ?string $groupBy = null, array $filters = [], bool $outcomes = false): array
    {
        $questions = $survey->questions()->get();
        $query = SurveyResponse::shownFor($survey);
        if ($outcomes) {
            $query->where('consent_given', true)->whereNotNull('application_id');
        }
        if (! $survey->anonymous) {
            foreach (['cohort_id', 'program_id', 'session_id'] as $key) {
                if (isset($filters[$key]) && is_numeric($filters[$key])) {
                    $query->where($key, (int) $filters[$key]);
                }
            }
            if (! empty($filters['language'])) {
                $query->where('language', (string) $filters['language']);
            }
            if (! empty($filters['from'])) {
                $query->where('submitted_on', '>=', $filters['from']);
            }
            if (! empty($filters['to'])) {
                $query->where('submitted_on', '<=', $filters['to']);
            }
        }
        $responses = $query->get();
        $n = $responses->count();
        $out = [
            'anonymous' => (bool) $survey->anonymous,
            'min_group' => $survey->anonymous ? self::MIN_GROUP : null,
            'responses' => $n,
            // Anonymous: the newest responses (fewer than 5) wait until 5 can be shown together
            'waiting' => $survey->anonymous ? SurveyResponse::where('survey_id', $survey->id)->where('released', false)->count() : 0,
            'suppressed' => $survey->anonymous && $n < self::MIN_GROUP,
            'group_by' => $groupBy,
            'questions' => [],
            'groups' => [],
        ];
        if ($out['suppressed'] || $n === 0) {
            return $out;
        }

        $answers = SurveyAnswer::whereIn('response_id', $responses->pluck('id'))->get(['response_id', 'question_id', 'value'])
            ->groupBy('question_id');
        foreach ($questions as $question) {
            $out['questions'][] = $this->aggregate($question, $answers->get($question->id, collect()), $n, true, (bool) $survey->anonymous);
        }

        if ($groupBy) {
            $out['groups'] = $this->groups($survey, $questions, $responses, $answers, $groupBy);
        }

        return $out;
    }

    /** Results by program outcome (the application's status), from identified responses whose respondent consented */
    public function outcomes(Survey $survey): array
    {
        return $this->results($survey, 'outcome', [], true);
    }

    private function groups(Survey $survey, Collection $questions, Collection $responses, Collection $answersByQuestion, string $groupBy): array
    {
        $valueOf = $this->dimension($groupBy, $responses);
        $buckets = $responses->groupBy(fn ($r) => (string) ($valueOf($r) ?? ''));
        $labels = $this->labels($groupBy, $buckets->keys()->filter()->all());

        $sizes = $buckets->map->count();
        $hidden = [];
        if ($survey->anonymous) {
            foreach ($sizes as $key => $size) {
                if ($size < self::MIN_GROUP) {
                    $hidden[$key] = true;
                }
            }
            // Hidden groups together still under 5: hide the smallest shown group too, so subtraction gives nothing away
            while ($hidden && array_sum(array_intersect_key($sizes->all(), $hidden)) < self::MIN_GROUP) {
                $shown = $sizes->reject(fn ($s, $k) => isset($hidden[$k]))->sort();
                if ($shown->isEmpty()) {
                    break;
                }
                $hidden[$shown->keys()->first()] = true;
            }
        }

        $groups = [];
        foreach ($buckets as $key => $set) {
            $group = ['key' => $key === '' ? null : $key, 'label' => $key === '' ? null : ($labels[$key] ?? $key), 'responses' => $set->count()];
            if (isset($hidden[$key])) {
                $groups[] = $group + ['suppressed' => true, 'questions' => []];

                continue;
            }
            $ids = $set->pluck('id')->flip();
            $group['suppressed'] = false;
            $group['questions'] = [];
            foreach ($questions as $question) {
                if (in_array($question->question_type, Types::TEXT_TYPES, true)) {
                    continue; // comparisons are for counted answers
                }
                $subset = $answersByQuestion->get($question->id, collect())->filter(fn ($a) => isset($ids[$a->response_id]));
                $group['questions'][] = $this->aggregate($question, $subset, $set->count(), false, (bool) $survey->anonymous);
            }
            $groups[] = $group;
        }
        usort($groups, fn ($a, $b) => $b['responses'] <=> $a['responses']);

        return $groups;
    }

    /** @return \Closure(SurveyResponse): mixed */
    private function dimension(string $groupBy, Collection $responses): \Closure
    {
        if ($groupBy === 'outcome') {
            $statuses = ProgramApplication::whereIn('id', $responses->pluck('application_id')->filter())->pluck('status', 'id');

            return fn ($r) => $statuses[$r->application_id] ?? null;
        }
        $column = [
            'cohort' => 'cohort_id', 'program' => 'program_id', 'session' => 'session_id', 'gender' => 'gender', 'age_band' => 'age_band',
            'sector' => 'sector', 'stage' => 'stage', 'location' => 'location', 'language' => 'language',
        ][$groupBy] ?? null;

        return fn ($r) => $column ? $r->{$column} : null;
    }

    private function labels(string $groupBy, array $keys): array
    {
        if (! $keys) {
            return [];
        }

        return match ($groupBy) {
            'cohort' => CohortDirectory::ready() ? Cohort::withTrashed()->whereIn('id', $keys)->pluck('name', 'id')->all() : [],
            'program' => Program::whereIn('id', $keys)->pluck('program_title', 'id')->all(),
            default => [],
        };
    }

    /** One question's counts (the data a chart needs) */
    private function aggregate(SurveyQuestion $question, Collection $answers, int $responses, bool $withTexts, bool $anonymous): array
    {
        $type = (string) $question->question_type;
        $values = $answers->map(fn (SurveyAnswer $a) => $a->decoded())->filter(fn ($v) => $v !== null && $v !== '' && $v !== [])->values();
        $answered = $values->count();
        $base = [
            'question_id' => (int) $question->id, 'type' => $type, 'text' => $question->question_text,
            'answered' => $answered, 'skipped' => max(0, $responses - $answered),
        ];
        $pct = fn (int $c, int $of) => $of ? round(100 * $c / $of, 1) : 0.0;

        if (in_array($type, array_merge(Types::SINGLE_CHOICE, ['yes_no', 'true_false']), true)) {
            $choices = match ($type) {
                'yes_no' => ['yes', 'no'],
                'true_false' => [true, false],
                default => Types::optionValues((array) $question->options),
            };
            $options = [];
            foreach ($choices as $choice) {
                $c = $values->filter(fn ($v) => $v === $choice || (is_scalar($v) && ! is_bool($choice) && (string) $v === (string) $choice))->count();
                $options[] = ['value' => $choice, 'count' => $c, 'percent' => $pct($c, $answered)];
            }

            return $base + ['chart' => 'bar', 'options' => $options];
        }

        if ($type === 'checkbox') {
            $options = [];
            foreach (Types::optionValues((array) $question->options) as $choice) {
                $c = $values->filter(fn ($v) => is_array($v) && in_array($choice, $v, true))->count();
                $options[] = ['value' => $choice, 'count' => $c, 'percent' => $pct($c, $answered)];
            }

            return $base + ['chart' => 'bar', 'multiple' => true, 'options' => $options];
        }

        if ($type === 'ranking') {
            $options = [];
            foreach (Types::optionValues((array) $question->options) as $choice) {
                $positions = $values->map(fn ($v) => is_array($v) ? array_search($choice, $v, true) : false)->filter(fn ($p) => $p !== false)->map(fn ($p) => $p + 1);
                $options[] = ['value' => $choice, 'count' => $positions->count(), 'average_rank' => $positions->count() ? round($positions->avg(), 2) : null,
                    'first' => $positions->filter(fn ($p) => $p === 1)->count()];
            }
            usort($options, fn ($a, $b) => ($a['average_rank'] ?? 999) <=> ($b['average_rank'] ?? 999));

            return $base + ['chart' => 'ranking', 'options' => $options];
        }

        if (in_array($type, Types::SCALE_TYPES, true)) {
            [$min, $max] = Types::scale($type, (array) $question->options);
            $numbers = $values->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (int) $v);
            $points = [];
            for ($p = $min; $p <= $max; $p++) {
                $c = $numbers->filter(fn ($v) => $v === $p)->count();
                $points[] = ['value' => $p, 'count' => $c, 'percent' => $pct($c, $answered)];
            }

            return $base + ['chart' => 'scale', 'min' => $min, 'max' => $max, 'average' => $numbers->count() ? round($numbers->avg(), 2) : null, 'options' => $points];
        }

        if (in_array($type, ['number', 'currency', 'percentage'], true)) {
            $numbers = $values->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (float) $v)->sort()->values();

            return $base + ['chart' => 'number', 'stats' => $numbers->isEmpty() ? null : [
                'average' => round($numbers->avg(), 2), 'min' => $numbers->first(), 'max' => $numbers->last(),
                'median' => round((float) $numbers->median(), 2), 'total' => round($numbers->sum(), 2),
            ]];
        }

        if (in_array($type, ['date', 'datetime'], true)) {
            $months = $values->filter(fn ($v) => is_string($v) && strlen($v) >= 7)->map(fn ($v) => substr($v, 0, 7))->countBy()->sortKeys();

            return $base + ['chart' => 'timeline', 'options' => $months->map(fn ($c, $m) => ['value' => $m, 'count' => $c])->values()->all()];
        }

        if ($type === 'time') {
            $hours = $values->filter(fn ($v) => is_string($v))->map(fn ($v) => substr($v, 0, 2))->countBy()->sortKeys();

            return $base + ['chart' => 'bar', 'options' => $hours->map(fn ($c, $h) => ['value' => $h.':00', 'count' => $c])->values()->all()];
        }

        if ($type === 'location') {
            $places = $values->map(fn ($v) => is_array($v) ? ($v['country'] ?? $v['region'] ?? $v['location'] ?? null) : null)->filter()->countBy()->sortDesc()->take(20);

            return $base + ['chart' => 'bar', 'options' => $places->map(fn ($c, $p) => ['value' => $p, 'count' => $c, 'percent' => $pct($c, $answered)])->values()->all()];
        }

        if ($type === 'matrix') {
            $m = Types::matrix((array) $question->options);
            $rows = [];
            foreach ($m['rows'] as $row) {
                $columns = [];
                foreach ($m['columns'] as $column) {
                    $c = $values->filter(fn ($v) => is_array($v) && ($v[$row] ?? null) === $column)->count();
                    $columns[] = ['value' => $column, 'count' => $c];
                }
                $rows[] = ['row' => $row, 'columns' => $columns];
            }

            return $base + ['chart' => 'matrix', 'rows' => $rows];
        }

        // Text: the answers themselves (anonymous: in random order, never with a person or a time)
        $texts = $values->filter(fn ($v) => is_scalar($v))->map(fn ($v) => (string) $v);
        if ($anonymous) {
            $texts = $texts->shuffle();
        }

        return $base + ['chart' => 'text', 'answers' => $withTexts ? $texts->take(self::MAX_TEXTS)->values()->all() : []];
    }

    // ── Individual responses (identified surveys only) ────────────────────────────────────────────────

    public function responses(Survey $survey, int $page = 1, int $perPage = 25): array
    {
        $query = SurveyResponse::where('survey_id', $survey->id)->orderByDesc('submitted_on')->orderBy('id');
        $total = (clone $query)->count();
        $rows = $query->forPage(max(1, $page), $perPage)->get();
        $people = User::whereIn('id', $rows->pluck('user_id')->filter())->get()->keyBy('id');
        $answers = SurveyAnswer::whereIn('response_id', $rows->pluck('id'))->get()->groupBy('response_id');
        $cohorts = CohortDirectory::ready() ? Cohort::withTrashed()->whereIn('id', $rows->pluck('cohort_id')->filter())->pluck('name', 'id') : collect();

        return [
            'items' => $rows->map(fn (SurveyResponse $r) => [
                'id' => $r->id,
                'respondent' => $r->user_id ? ['id' => (int) $r->user_id, 'name' => OrganizationRecords::personName($people[$r->user_id] ?? null)] : null,
                'submitted_on' => $r->submitted_on?->toDateString(),
                'language' => $r->language,
                'consent_given' => (bool) $r->consent_given,
                'cohort' => $r->cohort_id ? ['id' => (int) $r->cohort_id, 'name' => $cohorts[$r->cohort_id] ?? null] : null,
                'session_id' => $r->session_id ? (int) $r->session_id : null,
                'answers' => ($answers[$r->id] ?? collect())->mapWithKeys(fn (SurveyAnswer $a) => [(string) $a->question_id => $a->decoded()])->all(),
            ])->values()->all(),
            'meta' => ['page' => max(1, $page), 'per_page' => $perPage, 'total' => $total],
        ];
    }

    // ── Export ────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{header:list<string>, rows:list<list<string>>} */
    public function exportRows(Survey $survey): array
    {
        $questions = $survey->questions()->get();
        $responses = SurveyResponse::shownFor($survey)->orderBy('id')->get(); // a random key: no order of arrival
        $answers = SurveyAnswer::whereIn('response_id', $responses->pluck('id'))->get()->groupBy('response_id');
        $questionHeaders = $questions->map(fn ($q, $i) => 'Q'.($i + 1).' '.$q->question_text)->all();

        if ($survey->anonymous) {
            $header = $questionHeaders;
            $rows = $responses->map(function ($r) use ($questions, $answers) {
                $mine = ($answers[$r->id] ?? collect())->keyBy('question_id');

                return $questions->map(fn ($q) => $this->cell($mine->get($q->id)?->decoded()))->all();
            })->shuffle()->values()->all();

            return ['header' => $header, 'rows' => $rows];
        }

        $people = User::whereIn('id', $responses->pluck('user_id')->filter())->get()->keyBy('id');
        $cohorts = CohortDirectory::ready() ? Cohort::withTrashed()->whereIn('id', $responses->pluck('cohort_id')->filter())->pluck('name', 'id') : collect();
        $programs = Program::whereIn('id', $responses->pluck('program_id')->filter())->pluck('program_title', 'id');
        $header = array_merge(['Response', 'Submitted on', 'Respondent', 'Email', 'Language', 'Consent', 'Program', 'Cohort', 'Session'], $questionHeaders);
        $rows = $responses->sortByDesc(fn ($r) => $r->submitted_on?->toDateString())->map(function ($r) use ($questions, $answers, $people, $cohorts, $programs) {
            $mine = ($answers[$r->id] ?? collect())->keyBy('question_id');
            $person = $people[$r->user_id] ?? null;

            return array_merge([
                $r->id, (string) $r->submitted_on?->toDateString(), (string) OrganizationRecords::personName($person), (string) ($person?->email ?? ''),
                (string) $r->language, $r->consent_given ? 'yes' : 'no', (string) ($programs[$r->program_id] ?? ''), (string) ($cohorts[$r->cohort_id] ?? ''),
                $r->session_id ? (string) $r->session_id : '',
            ], $questions->map(fn ($q) => $this->cell($mine->get($q->id)?->decoded()))->all());
        })->values()->all();

        return ['header' => $header, 'rows' => array_map(fn ($row) => array_map([$this, 'safe'], $row), $rows)];
    }

    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            $isList = array_keys($value) === range(0, count($value) - 1);

            return $this->safe($isList ? implode('; ', array_map('strval', $value)) : implode('; ', array_map(fn ($k, $v) => $k.': '.$v, array_keys($value), $value)));
        }

        return $this->safe((string) $value);
    }

    /** A cell a spreadsheet will not run as a formula */
    public function safe(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
