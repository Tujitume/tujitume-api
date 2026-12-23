<?php

namespace App\Modules\Surveys\Services;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Modules;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyAnswer;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Models\SurveyQuestion;
use App\Modules\Surveys\Models\SurveyResponse;
use App\Modules\Surveys\Support\Segments;
use App\Modules\Surveys\Support\SurveyLanguages;
use App\Modules\Surveys\Support\SurveyQuestionTypes as Types;
use Illuminate\Support\Facades\DB;

/**
 * The respondent's side: "My surveys", the form in their language, saving and resuming, and the one submission.
 * For an anonymous survey the answers are written without the person (SurveyResponse) and the participation only
 * says "completed"; the draft, which had to know who was writing, is deleted in the same transaction.
 */
class SurveyResponder
{
    public const DUE_SOON_DAYS = 7;

    public const MAX_DRAFT_BYTES = 200000;

    /** @return list<SurveyParticipant> the person's participations in organizations where surveys are on */
    public function participations(User $user): array
    {
        $rows = SurveyParticipant::where('user_id', $user->id)->where('status', '!=', 'removed')
            ->whereHas('survey', fn ($q) => $q->where('is_template', false)->whereIn('status', ['open', 'closed']))
            ->with('survey')->orderByDesc('id')->get();
        $on = [];

        return $rows->filter(function (SurveyParticipant $p) use (&$on) {
            $org = (int) $p->organization_id;

            return $on[$org] ??= Modules::on('surveys', $org);
        })->values()->all();
    }

    /** The participation, if it is the person's and its organization has surveys on; otherwise 404 */
    public function find(User $user, $participationId): SurveyParticipant
    {
        $p = is_numeric($participationId) ? SurveyParticipant::with('survey')->find((int) $participationId) : null;
        if (! $p || (int) $p->user_id !== (int) $user->id || $p->status === 'removed' || ! $p->survey || $p->survey->is_template
            || ! in_array($p->survey->status, ['open', 'closed'], true) || ! Modules::on('surveys', (int) $p->organization_id)) {
            throw new AccessRefused('Survey not found.', 'not_found', 404);
        }

        return $p;
    }

    /** completed | open | missed */
    public function state(SurveyParticipant $p): string
    {
        if ($p->status === 'completed') {
            return 'completed';
        }

        return $this->blockReason($p) === null ? 'open' : 'missed';
    }

    public function blockReason(SurveyParticipant $p): ?string
    {
        $survey = $p->survey;
        if ($p->status === 'completed') {
            return 'already_submitted';
        }
        if ($survey->status !== 'open' || ($survey->opens_at && $survey->opens_at->isFuture())) {
            return $survey->status === 'closed' ? 'closed' : 'not_open';
        }
        if ($survey->closes_at && $survey->closes_at->isPast()) {
            return 'closed';
        }
        if ($p->due_at && $p->due_at->isPast()) {
            return 'past_due';
        }

        return null;
    }

    public function isDueSoon(SurveyParticipant $p): bool
    {
        $deadline = $p->due_at ?? $p->survey->closes_at;

        return $this->state($p) === 'open' && $deadline !== null && $deadline->lte(now()->addDays(self::DUE_SOON_DAYS));
    }

    public function summary(SurveyParticipant $p, ?string $language = null): array
    {
        $s = $p->survey;
        $language = SurveyLanguages::pick($language ?: $p->language, $s->offeredLanguages());

        return [
            'id' => (int) $p->id,
            'survey_id' => (int) $s->id,
            'title' => $s->text('title', $language),
            'organization' => Organization::whereKey($s->organization_id)->value('name'),
            'state' => $this->state($p),
            'due_soon' => $this->isDueSoon($p),
            'participation' => $s->participation,
            'anonymous' => (bool) $s->anonymous,
            'questions_count' => $s->questions()->count(),
            'due_at' => $p->due_at ?? $s->closes_at,
            'started' => $p->status === 'in_progress',
            'completed_on' => $p->status === 'completed' ? ($p->completed_on?->toDateString() ?? true) : null,
            'session_id' => $p->sessionId(),
        ];
    }

    /** The form, in the language asked for (else the one they last used, else English) */
    public function form(SurveyParticipant $p, ?string $wanted): array
    {
        $s = $p->survey;
        $offered = $s->offeredLanguages();
        $language = SurveyLanguages::pick($wanted ?: $p->language, $offered);
        $draft = $p->status === 'completed' ? null : ($p->draft ?: null);

        return $this->summary($p, $language) + [
            'description' => $s->text('description', $language),
            'consent_text' => $s->text('consent_text', $language),
            'consent_required' => (bool) $s->consent_required,
            'link_outcomes' => (bool) $s->link_outcomes,
            'languages' => $offered,
            'language' => $language,
            'can_answer' => $this->blockReason($p) === null,
            'blocked_reason' => $this->blockReason($p),
            'questions' => $s->questions()->get()->map(fn (SurveyQuestion $q) => $this->questionPayload($q, $language))->values()->all(),
            'draft' => $draft ? ['answers' => (object) ($draft['answers'] ?? []), 'consent' => (bool) ($draft['consent'] ?? false), 'saved_at' => $draft['saved_at'] ?? null] : null,
        ];
    }

    public function questionPayload(SurveyQuestion $q, string $language): array
    {
        $type = (string) $q->question_type;
        $payload = [
            'id' => (int) $q->id,
            'type' => $type,
            'text' => $q->textIn($language),
            'help' => $q->helpIn($language),
            'required' => (bool) $q->is_required,
            'options' => in_array($type, Types::OPTION_TYPES, true) ? $q->optionsIn($language) : [],
        ];
        if (in_array($type, Types::SCALE_TYPES, true)) {
            [$min, $max] = Types::scale($type, (array) $q->options);
            $payload['scale'] = ['min' => $min, 'max' => $max];
        }
        if ($type === 'matrix') {
            $labels = $q->optionsIn($language);
            $rows = [];
            $columns = [];
            foreach ($labels as $o) {
                $plain = fn (string $s) => preg_replace('/^(row|col):/', '', $s);
                $entry = ['value' => $plain($o['value']), 'label' => $o['label'] === $o['value'] ? $plain($o['value']) : $o['label']];
                str_starts_with($o['value'], 'row:') ? $rows[] = $entry : $columns[] = $entry;
            }
            $payload['matrix'] = ['rows' => $rows, 'columns' => $columns];
        }
        if ($type === 'location') {
            $payload['options'] = array_map(fn ($o) => ['value' => (string) $o, 'label' => (string) $o], (array) ($q->options ?? []));
        }

        return $payload;
    }

    /** Save and resume: the answers so far (checked only for size; they are checked properly when sent) */
    public function saveDraft(SurveyParticipant $p, array $answers, ?string $language, bool $consent): SurveyParticipant
    {
        if ($reason = $this->blockReason($p)) {
            throw new AccessRefused($this->reasonMessage($reason), $reason, $reason === 'already_submitted' ? 409 : 422);
        }
        $ids = $p->survey->questions()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $kept = array_intersect_key($answers, array_flip($ids));
        $draft = ['answers' => $kept, 'consent' => $consent, 'saved_at' => now()->toIso8601String()];
        if (strlen((string) json_encode($draft)) > self::MAX_DRAFT_BYTES) {
            throw new AccessRefused('The answers are too long to save.', 'invalid', 422, ['errors' => ['answers' => ['The answers are too long to save.']]]);
        }
        $p->forceFill([
            'draft' => $draft,
            'status' => 'in_progress',
            'started_at' => $p->started_at ?? now(),
            'language' => SurveyLanguages::pick($language ?: $p->language, $p->survey->offeredLanguages()),
        ])->save();

        return $p;
    }

    /** The one submission. Returns the participation, completed. */
    public function submit(User $user, SurveyParticipant $p, array $answers, ?string $language, bool $consent): SurveyParticipant
    {
        $survey = $p->survey;
        $questions = $survey->questions()->get();

        // Check every answer before anything is written
        $clean = [];
        $missing = [];
        foreach ($questions as $q) {
            $raw = $answers[(string) $q->id] ?? $answers[$q->id] ?? null;
            $type = (string) $q->question_type;
            if (! Types::provided($type, $raw)) {
                if ($q->is_required) {
                    $missing['answers.'.$q->id] = ['This question needs an answer.'];
                }

                continue;
            }
            $clean[(int) $q->id] = Types::normalize($type, (array) ($q->options ?? []), $raw, 'answers.'.$q->id);
        }
        if ($missing) {
            throw new AccessRefused('Some required questions have no answer.', 'missing_answers', 422, ['errors' => $missing]);
        }
        if ($survey->consent_required && ! $consent) {
            throw new AccessRefused('Please give your consent to take part.', 'consent_required', 422, ['errors' => ['consent' => ['Please give your consent to take part.']]]);
        }
        $language = SurveyLanguages::pick($language ?: $p->language, $survey->offeredLanguages());
        $segment = Segments::of($survey, $user);
        $identified = ! $survey->anonymous;
        $linked = $identified && $survey->link_outcomes && $consent;

        $count = DB::transaction(function () use ($p, $survey, $clean, $language, $segment, $identified, $linked, $consent) {
            // Anonymous: one submission at a time per survey, so responses are released in groups of exactly 5
            if (! $identified) {
                Survey::whereKey($survey->id)->lockForUpdate()->first();
            }
            // One submission per participation, even when two arrive together
            $locked = SurveyParticipant::whereKey($p->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === 'completed') {
                throw new AccessRefused('You have already answered this survey.', 'already_submitted', 409);
            }
            $locked->setRelation('survey', $survey);
            if ($reason = $this->blockReason($locked)) {
                throw new AccessRefused($this->reasonMessage($reason), $reason, 422);
            }

            $response = SurveyResponse::create([
                'survey_id' => $survey->id,
                'organization_id' => $survey->organization_id,
                'user_id' => $identified ? $p->user_id : null,
                'application_id' => $linked ? $segment['application_id'] : null,
                'language' => $language,
                'consent_given' => $survey->link_outcomes ? $consent : false,
                'submitted_on' => now()->toDateString(),
                'released' => $identified,
                'program_id' => $segment['program_id'],
                'cohort_id' => $segment['cohort_id'],
                'session_id' => $p->sessionId(),
                'gender' => $segment['gender'],
                'age_band' => $segment['age_band'],
                'sector' => $segment['sector'],
                'stage' => $segment['stage'],
                'location' => $segment['location'],
            ]);
            foreach ($clean as $questionId => $value) {
                SurveyAnswer::create(['response_id' => $response->id, 'question_id' => $questionId, 'survey_id' => $survey->id, 'value' => json_encode($value)]);
            }

            $locked->forceFill([
                'status' => 'completed',
                'draft' => null,
                'language' => $language,
                'started_at' => $locked->started_at ?? ($identified ? now() : null),
                'completed_on' => $identified ? now()->toDateString() : null,
            ])->save();
            Survey::whereKey($survey->id)->increment('responses_count');
            if (! $identified) {
                $waiting = SurveyResponse::where('survey_id', $survey->id)->where('released', false);
                if ((clone $waiting)->count() >= SurveyResults::MIN_GROUP) {
                    $waiting->update(['released' => true]);
                }
            }

            return (int) Survey::whereKey($survey->id)->value('responses_count');
        });

        // Identified: the respondent is named in the audit log. Anonymous: nothing here; the scheduled run logs the count only.
        if ($identified) {
            AccessAudit::log((int) $survey->organization_id, $user, 'survey_response_submitted', 'survey', (int) $survey->id, $survey->title, [
                'responses' => ['old' => $count - 1, 'new' => $count],
            ]);
        }

        return $p->fresh(['survey']);
    }

    public function reasonMessage(string $reason): string
    {
        return [
            'already_submitted' => 'You have already answered this survey.',
            'closed' => 'This survey is closed.',
            'not_open' => 'This survey is not open yet.',
            'past_due' => 'The time to answer this survey has passed.',
        ][$reason] ?? 'This survey cannot be answered now.';
    }
}
