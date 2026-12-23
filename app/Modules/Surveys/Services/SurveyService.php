<?php

namespace App\Modules\Surveys\Services;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyBankQuestion;
use App\Modules\Surveys\Models\SurveyQuestion;
use App\Modules\Surveys\Models\SurveyTarget;
use App\Modules\Surveys\Support\OrganizationRecords;
use App\Modules\Surveys\Support\SurveyLanguages;
use App\Modules\Surveys\Support\SurveyQuestionTypes as Types;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The staff side of a survey: its settings, questions (from the question bank or new), targets, and its life:
 * draft → scheduled → open → closed → archived. Every change is audited with old and new values.
 */
class SurveyService
{
    /** Settings that are audited by name */
    public const AUDITED = ['title', 'description', 'program_id', 'trigger_type', 'trigger_session_id', 'follow_up_months', 'anchor_date',
        'anchor_cohort_id', 'opens_at', 'closes_at', 'respond_within_days', 'anonymous', 'participation', 'consent_required', 'link_outcomes',
        'languages', 'reminder_days', 'status'];

    /** Settings that cannot change once there are answers */
    public const LOCKED_WITH_RESPONSES = ['anonymous', 'link_outcomes', 'program_id', 'trigger_type'];

    public const MAX_QUESTIONS = 100;

    public const MAX_TARGETS = 200;

    public function __construct(private SurveyAudience $audience)
    {
    }

    // ── Settings ──────────────────────────────────────────────────────────────────────────────────────

    public function create(User $actor, int $organizationId, array $data): Survey
    {
        $attributes = $this->settings($organizationId, $data);
        $survey = DB::transaction(function () use ($actor, $organizationId, $attributes, $data) {
            $survey = Survey::create($attributes + [
                'organization_id' => $organizationId,
                'is_template' => (bool) ($data['is_template'] ?? false),
                'status' => 'draft',
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->assertDates($survey);
            if (array_key_exists('questions', $data)) {
                $this->writeQuestions($survey, (array) $data['questions'], false);
            }

            return $survey;
        });
        AccessAudit::log($organizationId, $actor, 'survey_created', 'survey', (int) $survey->id, $survey->title, [
            'title' => ['old' => null, 'new' => $survey->title],
            'kind' => ['old' => null, 'new' => $survey->is_template ? 'template' : 'survey'],
            'program_id' => ['old' => null, 'new' => $survey->program_id],
            'anonymous' => ['old' => null, 'new' => (bool) $survey->anonymous],
            'questions' => ['old' => null, 'new' => $survey->questions()->count()],
        ]);

        return $survey->fresh();
    }

    public function update(User $actor, Survey $survey, array $data): Survey
    {
        $this->assertEditable($survey);
        $attributes = $this->settings((int) $survey->organization_id, $data);
        if ($survey->responses_count > 0) {
            foreach (self::LOCKED_WITH_RESPONSES as $field) {
                if (array_key_exists($field, $attributes) && $this->norm($attributes[$field]) !== $this->norm($survey->{$field})) {
                    throw new AccessRefused('This cannot change once people have answered.', 'has_responses', 422, ['errors' => [$field => ['This cannot change once people have answered.']]]);
                }
            }
        }
        $old = $this->auditable($survey);
        DB::transaction(function () use ($survey, $attributes, $actor) {
            $survey->fill($attributes + ['updated_by' => $actor->id])->save();
            $this->assertDates($survey);
        });
        $survey = $survey->fresh();
        $changes = AccessAudit::diff($old, $this->auditable($survey));
        if ($changes) {
            AccessAudit::log((int) $survey->organization_id, $actor, 'survey_updated', 'survey', (int) $survey->id, $survey->title, $changes);
        }
        // New dates for people already asked
        if ($survey->status === 'open' && (isset($changes['closes_at']) || isset($changes['respond_within_days']))) {
            $survey->participants()->whereIn('status', ['pending', 'in_progress'])->where('session_key', 0)->update(['due_at' => $this->audience->dueAt($survey)]);
        }

        return $survey;
    }

    /** The settings sent (already validated by the controller), tidied; only the keys that were sent */
    private function settings(int $organizationId, array $data): array
    {
        $out = [];
        foreach (['title', 'description', 'trigger_type', 'participation', 'consent_text'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field] === null ? null : trim((string) $data[$field]);
                $out[$field] = $value === '' && $field !== 'title' ? null : $value;
            }
        }
        if (array_key_exists('program_id', $data)) {
            if ($data['program_id'] === null) {
                $out['program_id'] = null;
            } else {
                $program = OrganizationRecords::program($organizationId, $data['program_id']);
                if (! $program) {
                    throw new AccessRefused('Program not found in your organization.', 'not_found', 404);
                }
                $out['program_id'] = (int) $program->id;
            }
        }
        if (array_key_exists('translations', $data)) {
            $translations = [];
            foreach ((array) $data['translations'] as $language => $t) {
                if (! in_array($language, SurveyLanguages::all(), true) || $language === SurveyLanguages::BASE) {
                    throw new AccessRefused('Unknown language.', 'invalid', 422, ['errors' => ['translations' => ['Translations can be given in: '.implode(', ', array_diff(SurveyLanguages::all(), ['en'])).'.']]]);
                }
                $entry = [];
                foreach (['title' => 600, 'description' => 10000, 'consent_text' => 10000] as $key => $max) {
                    $value = trim((string) (is_array($t) ? ($t[$key] ?? '') : ''));
                    if (strlen($value) > $max) {
                        throw new AccessRefused('The translation is too long.', 'invalid', 422, ['errors' => ['translations.'.$language.'.'.$key => ['The translation is too long.']]]);
                    }
                    if ($value !== '') {
                        $entry[$key] = $value;
                    }
                }
                if ($entry) {
                    $translations[$language] = $entry;
                }
            }
            $out['translations'] = $translations ?: null;
        }
        if (array_key_exists('languages', $data)) {
            $out['languages'] = array_values(array_unique(array_merge(['en'], array_values(array_intersect((array) $data['languages'], SurveyLanguages::all())))));
        }
        foreach (['anonymous', 'consent_required', 'link_outcomes'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = (bool) $data[$field];
            }
        }
        foreach (['trigger_session_id', 'follow_up_months', 'respond_within_days'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = $data[$field] === null ? null : (int) $data[$field];
            }
        }
        if (array_key_exists('anchor_cohort_id', $data)) {
            if ($data['anchor_cohort_id'] === null) {
                $out['anchor_cohort_id'] = null;
            } else {
                $cohort = CohortDirectory::find($organizationId, $data['anchor_cohort_id']);
                if (! $cohort) {
                    throw new AccessRefused('Cohort not found in your organization.', 'not_found', 404);
                }
                $out['anchor_cohort_id'] = (int) $cohort->id;
            }
        }
        foreach (['anchor_date', 'opens_at', 'closes_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = $data[$field] === null || $data[$field] === '' ? null : Carbon::parse($data[$field]);
            }
        }
        if (array_key_exists('reminder_days', $data)) {
            $days = array_values(array_unique(array_map('intval', (array) ($data['reminder_days'] ?? []))));
            sort($days);
            $out['reminder_days'] = $days ?: null;
        }

        return $out;
    }

    private function assertDates(Survey $survey): void
    {
        if ($survey->opens_at && $survey->closes_at && $survey->closes_at->lte($survey->opens_at)) {
            throw new AccessRefused('The survey must close after it opens.', 'invalid', 422, ['errors' => ['closes_at' => ['The survey must close after it opens.']]]);
        }
    }

    public function assertEditable(Survey $survey): void
    {
        if ($survey->status === 'archived') {
            throw new AccessRefused('An archived survey cannot change.', 'archived', 422);
        }
    }

    private function auditable(Survey $survey): array
    {
        $out = [];
        foreach (self::AUDITED as $field) {
            $out[$field] = $this->norm($survey->{$field});
        }
        $out['translated'] = array_keys((array) ($survey->translations ?? []));
        $out['consent_text_set'] = $survey->consent_text !== null && $survey->consent_text !== '';

        return $out;
    }

    private function norm(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->toDateTimeString();
        }
        if (is_bool($value) || is_array($value) || $value === null) {
            return $value;
        }

        return is_numeric($value) ? $value + 0 : $value;
    }

    // ── Questions ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Replaces the questions with the list sent (in order). An item keeps an existing question ({ id, ... }), copies a
     * bank question ({ bank_question_id }) or is new. Once people have answered, only the wording (text, help,
     * translations) and the order can change.
     */
    public function replaceQuestions(User $actor, Survey $survey, array $items): Survey
    {
        $this->assertEditable($survey);
        $before = $survey->questions()->get();
        DB::transaction(fn () => $this->writeQuestions($survey, $items, $survey->responses_count > 0));
        $after = $survey->questions()->get();
        $wording = $before->pluck('question_text')->all() !== $after->pluck('question_text')->all();
        $changes = [
            'questions' => ['old' => $before->count(), 'new' => $after->count()],
            'types' => ['old' => $before->pluck('question_type')->values()->all(), 'new' => $after->pluck('question_type')->values()->all()],
        ];
        if ($wording || $changes['questions']['old'] !== $changes['questions']['new'] || $changes['types']['old'] !== $changes['types']['new']) {
            $changes['wording_changed'] = ['old' => null, 'new' => $wording];
            AccessAudit::log((int) $survey->organization_id, $actor, 'survey_updated', 'survey', (int) $survey->id, $survey->title, $changes);
        }
        $survey->forceFill(['updated_by' => $actor->id])->save();

        return $survey->fresh();
    }

    private function writeQuestions(Survey $survey, array $items, bool $wordingOnly): void
    {
        if (count($items) > self::MAX_QUESTIONS) {
            throw new AccessRefused('At most '.self::MAX_QUESTIONS.' questions.', 'invalid', 422, ['errors' => ['questions' => ['At most '.self::MAX_QUESTIONS.' questions.']]]);
        }
        $existing = SurveyQuestion::where('survey_id', $survey->id)->get()->keyBy('id');
        $kept = [];
        $bankUsed = [];

        foreach (array_values($items) as $i => $item) {
            $field = 'questions.'.$i;
            if (! is_array($item)) {
                throw new AccessRefused('Each question must be an object.', 'invalid', 422, ['errors' => [$field => ['Each question must be an object.']]]);
            }
            $current = isset($item['id']) ? $existing->get((int) $item['id']) : null;
            if (isset($item['id']) && ! $current) {
                throw new AccessRefused('Question not found in this survey.', 'not_found', 404);
            }
            $bank = null;
            if (! $current && ! empty($item['bank_question_id'])) {
                $bank = SurveyBankQuestion::where('organization_id', $survey->organization_id)->find((int) $item['bank_question_id']);
                if (! $bank) {
                    throw new AccessRefused('Question bank entry not found in your organization.', 'not_found', 404);
                }
                // The bank's copy; anything the builder sent (an edited wording, "required") wins
                $fields = ['question_type', 'question_text', 'help_text', 'options', 'translations', 'is_required'];
                $item = array_merge($bank->only($fields), array_intersect_key($item, array_flip($fields)));
            }
            if ($current) {
                $item = array_merge($current->only(['question_type', 'question_text', 'help_text', 'options', 'translations', 'is_required']), $item);
            }
            $clean = Types::prepareQuestion($item, $field);

            if ($wordingOnly) {
                if (! $current) {
                    throw new AccessRefused('Questions cannot be added once people have answered.', 'has_responses', 422, ['errors' => [$field => ['Questions cannot be added once people have answered.']]]);
                }
                if ($clean['question_type'] !== $current->question_type || $clean['options'] != $current->options || $clean['is_required'] !== (bool) $current->is_required) {
                    throw new AccessRefused('Only the wording can change once people have answered.', 'has_responses', 422, ['errors' => [$field => ['Only the wording can change once people have answered.']]]);
                }
            }

            $attributes = $clean + ['display_order' => $i + 1, 'organization_id' => $survey->organization_id];
            if ($current) {
                $current->fill($attributes)->save();
                $kept[] = (int) $current->id;
            } else {
                $created = SurveyQuestion::create($attributes + ['survey_id' => $survey->id, 'bank_question_id' => $bank?->id]);
                $kept[] = (int) $created->id;
                if ($bank) {
                    $bankUsed[] = (int) $bank->id;
                }
            }
        }

        $gone = $existing->keys()->map(fn ($id) => (int) $id)->diff($kept);
        if ($gone->isNotEmpty()) {
            if ($wordingOnly) {
                throw new AccessRefused('Questions cannot be removed once people have answered.', 'has_responses', 422, ['errors' => ['questions' => ['Questions cannot be removed once people have answered.']]]);
            }
            SurveyQuestion::whereIn('id', $gone->values()->all())->delete();
        }
        foreach ($bankUsed as $id) {
            SurveyBankQuestion::whereKey($id)->increment('times_used');
        }
    }

    // ── Targets ───────────────────────────────────────────────────────────────────────────────────────

    /** Replaces who the survey is for: [{ type: program|cohort|role|user, id, audience? }] */
    public function replaceTargets(User $actor, Survey $survey, array $items): Survey
    {
        $this->assertEditable($survey);
        if ($survey->is_template) {
            throw new AccessRefused('A template has no audience; make a survey from it first.', 'template', 422);
        }
        if (count($items) > self::MAX_TARGETS) {
            throw new AccessRefused('At most '.self::MAX_TARGETS.' targets.', 'invalid', 422, ['errors' => ['targets' => ['At most '.self::MAX_TARGETS.' targets.']]]);
        }
        $organizationId = (int) $survey->organization_id;
        $rows = [];
        foreach (array_values($items) as $i => $item) {
            $type = is_array($item) ? (string) ($item['type'] ?? '') : '';
            $id = is_array($item) && is_numeric($item['id'] ?? null) ? (int) $item['id'] : 0;
            if (! in_array($type, SurveyTarget::TYPES, true) || $id < 1) {
                throw new AccessRefused('Each target needs a type (program, cohort, role or user) and an id.', 'invalid', 422, ['errors' => ['targets.'.$i => ['Each target needs a type (program, cohort, role or user) and an id.']]]);
            }
            $audience = null;
            switch ($type) {
                case 'program':
                    $program = OrganizationRecords::program($organizationId, $id);
                    if (! $program) {
                        throw new AccessRefused('Program not found in your organization.', 'not_found', 404);
                    }
                    if ($survey->program_id && (int) $survey->program_id !== $id) {
                        throw new AccessRefused('A program survey can only be sent to its own program.', 'invalid', 422, ['errors' => ['targets.'.$i => ['A program survey can only be sent to its own program.']]]);
                    }
                    $this->assertReach($actor, $program, 'targets.'.$i);
                    $audience = in_array($item['audience'] ?? null, SurveyTarget::PROGRAM_AUDIENCES, true) ? $item['audience'] : 'participants';
                    break;
                case 'cohort':
                    $cohort = CohortDirectory::find($organizationId, $id);
                    if (! $cohort) {
                        throw new AccessRefused('Cohort not found in your organization.', 'not_found', 404);
                    }
                    if ($survey->program_id && (int) $cohort->program_id !== (int) $survey->program_id) {
                        throw new AccessRefused('A program survey can only be sent to cohorts of its program.', 'invalid', 422, ['errors' => ['targets.'.$i => ['A program survey can only be sent to cohorts of its program.']]]);
                    }
                    if ($program = Program::find($cohort->program_id)) {
                        $this->assertReach($actor, $program, 'targets.'.$i);
                    }
                    break;
                case 'role':
                    if (! AccessRole::query()->availableTo($organizationId)->whereKey($id)->exists()) {
                        throw new AccessRefused('Role not found in your organization.', 'not_found', 404);
                    }
                    break;
                case 'user':
                    if (! OrganizationRecords::isConnected($organizationId, $id)) {
                        throw new AccessRefused('This person is not connected to your organization.', 'not_found', 404);
                    }
                    break;
            }
            $rows[$type.':'.$id] = ['survey_id' => $survey->id, 'target_type' => $type, 'target_id' => $id, 'audience' => $audience];
        }

        $before = $survey->targets()->get()->map(fn ($t) => $t->target_type.':'.$t->target_id)->sort()->values()->all();
        DB::transaction(function () use ($survey, $rows) {
            SurveyTarget::where('survey_id', $survey->id)->delete();
            foreach ($rows as $row) {
                SurveyTarget::create($row);
            }
        });
        $after = collect(array_keys($rows))->sort()->values()->all();
        if ($before !== $after) {
            AccessAudit::log((int) $survey->organization_id, $actor, 'survey_updated', 'survey', (int) $survey->id, $survey->title, [
                'targets' => ['old' => $before, 'new' => $after],
            ]);
        }
        $survey = $survey->fresh();
        $this->audience->refresh($survey);

        return $survey;
    }

    /** A program-scoped role reaches only its programs */
    private function assertReach(User $actor, Program $program, string $field): void
    {
        if (! AccessEngine::can($actor, 'surveys.edit', $program)) {
            throw new AccessRefused('You can only send surveys to your own programs.', 'forbidden', 403, ['permission' => 'surveys.edit', 'errors' => [$field => ['You can only send surveys to your own programs.']]]);
        }
    }

    // ── Life ──────────────────────────────────────────────────────────────────────────────────────────

    /** What is missing before the survey can go out; [] when ready */
    public function problems(Survey $survey): array
    {
        $problems = [];
        $questions = $survey->questions()->get();
        if ($survey->is_template) {
            $problems['status'] = ['A template cannot be published; make a survey from it.'];
        }
        if ($questions->isEmpty()) {
            $problems['questions'] = ['Add at least one question.'];
        }
        foreach (array_diff($survey->offeredLanguages(), ['en']) as $language) {
            if (trim((string) ($survey->translations[$language]['title'] ?? '')) === '') {
                $problems['translations.'.$language.'.title'] = ['Translate the title.'];
            }
            foreach ($questions as $i => $q) {
                if (trim((string) ($q->translations[$language]['text'] ?? '')) === '') {
                    $problems['questions.'.$i.'.translations.'.$language] = ['Translate this question.'];
                }
                if (in_array($q->question_type, Types::OPTION_TYPES, true) && count((array) ($q->translations[$language]['options'] ?? [])) !== count((array) $q->options)) {
                    $problems['questions.'.$i.'.translations.'.$language.'.options'] = ['Translate every option.'];
                }
            }
            if ($survey->consent_text && trim((string) ($survey->translations[$language]['consent_text'] ?? '')) === '') {
                $problems['translations.'.$language.'.consent_text'] = ['Translate the consent statement.'];
            }
        }
        if (($survey->link_outcomes || $survey->consent_required) && trim((string) $survey->consent_text) === '') {
            $problems['consent_text'] = ['Write the consent statement people agree to before their answers are linked to their program results.'];
        }
        if ($survey->anonymous && $survey->link_outcomes) {
            $problems['link_outcomes'] = ['An anonymous survey cannot be linked to program results.'];
        }
        if ($survey->anonymous) {
            foreach ($questions as $i => $q) {
                if (in_array($q->question_type, Types::IDENTIFYING, true)) {
                    $problems['questions.'.$i.'.question_type'] = ['An anonymous survey cannot ask for an email address or a phone number.'];
                }
            }
        }
        if ($survey->trigger_type !== 'after_session' && ! $survey->targets()->exists()) {
            $problems['targets'] = ['Choose who the survey is for.'];
        }
        if ($survey->trigger_type === 'after_session' && ! $survey->trigger_session_id && ! $survey->program_id) {
            $problems['trigger_session_id'] = ['Choose the session, or the program whose sessions it follows.'];
        }
        if ($survey->trigger_type === 'follow_up') {
            if (! in_array((int) $survey->follow_up_months, Survey::FOLLOW_UP_MONTHS, true)) {
                $problems['follow_up_months'] = ['Choose 3, 6 or 12 months.'];
            } elseif (! $this->followUpOpensAt($survey)) {
                $problems['anchor_date'] = ['Give the date the follow-up counts from, or a cohort with an end date.'];
            }
        }
        if ($survey->closes_at && $survey->closes_at->isPast()) {
            $problems['closes_at'] = ['The closing date has passed.'];
        }

        return $problems;
    }

    public function followUpOpensAt(Survey $survey): ?Carbon
    {
        $anchor = $survey->anchor_date ? Carbon::parse($survey->anchor_date) : null;
        if (! $anchor && $survey->anchor_cohort_id && CohortDirectory::ready()) {
            $endsOn = Cohort::whereKey($survey->anchor_cohort_id)->value('ends_on');
            $anchor = $endsOn ? Carbon::parse($endsOn) : null;
        }

        return $anchor && $survey->follow_up_months ? $anchor->copy()->startOfDay()->addMonthsNoOverflow((int) $survey->follow_up_months) : null;
    }

    /** Has the program or the anchor cohort been completed (the "program completion" trigger)? */
    public function completionReached(Survey $survey): bool
    {
        if ($survey->anchor_cohort_id && CohortDirectory::ready()
            && Cohort::whereKey($survey->anchor_cohort_id)->where('status', 'completed')->exists()) {
            return true;
        }

        return $survey->program_id && Program::whereKey($survey->program_id)->where('status', 'completed')->exists();
    }

    public function publish(User $actor, Survey $survey): Survey
    {
        if ($survey->status !== 'draft') {
            throw new AccessRefused('Only a draft can be published.', 'invalid_status', 422);
        }
        if ($problems = $this->problems($survey)) {
            throw new AccessRefused('The survey is not ready to send.', 'not_ready', 422, ['errors' => $problems]);
        }
        if ($survey->trigger_type === 'follow_up') {
            $survey->opens_at = $this->followUpOpensAt($survey);
        }
        $opensNow = $survey->trigger_type === 'program_completion' && ! $survey->opens_at
            ? $this->completionReached($survey)
            : (! $survey->opens_at || $survey->opens_at->lte(now()));
        $survey->forceFill(['status' => $opensNow ? 'open' : 'scheduled', 'published_at' => now(), 'updated_by' => $actor->id])->save();
        AccessAudit::log((int) $survey->organization_id, $actor, 'survey_published', 'survey', (int) $survey->id, $survey->title, [
            'status' => ['old' => 'draft', 'new' => $survey->status],
            'opens_at' => ['old' => null, 'new' => $survey->opens_at?->toDateTimeString()],
        ]);
        if ($opensNow) {
            $this->open($survey);
        }

        return $survey->fresh();
    }

    /** Opens a published survey: the audience is asked and told (by publish, or the scheduled run) */
    public function open(Survey $survey): array
    {
        $survey->forceFill(['status' => 'open', 'opened_at' => $survey->opened_at ?? now()])->save();

        return $this->audience->refresh($survey->fresh());
    }

    public function close(?User $actor, Survey $survey): Survey
    {
        if (! in_array($survey->status, ['open', 'scheduled'], true)) {
            throw new AccessRefused('Only an open or scheduled survey can be closed.', 'invalid_status', 422);
        }
        $old = $survey->status;
        $survey->forceFill(['status' => 'closed', 'closed_at' => now(), 'updated_by' => $actor?->id ?? $survey->updated_by])->save();
        // Drafts of people who did not finish are of no use any more
        $survey->participants()->whereIn('status', ['pending', 'in_progress'])->update(['draft' => null]);
        AccessAudit::log((int) $survey->organization_id, $actor, 'survey_closed', 'survey', (int) $survey->id, $survey->title, [
            'status' => ['old' => $old, 'new' => 'closed'],
            'responses' => ['old' => null, 'new' => (int) $survey->responses_count],
        ]);

        return $survey->fresh();
    }

    public function reopen(User $actor, Survey $survey, ?string $closesAt): Survey
    {
        if ($survey->status !== 'closed') {
            throw new AccessRefused('Only a closed survey can be opened again.', 'invalid_status', 422);
        }
        $closes = $closesAt ? Carbon::parse($closesAt) : $survey->closes_at;
        if ($closes && $closes->isPast()) {
            throw new AccessRefused('Give a new closing date in the future.', 'invalid', 422, ['errors' => ['closes_at' => ['Give a new closing date in the future.']]]);
        }
        $old = $survey->closes_at?->toDateTimeString();
        $survey->forceFill(['status' => 'open', 'closes_at' => $closes, 'closed_at' => null, 'updated_by' => $actor->id])->save();
        $survey->participants()->whereIn('status', ['pending', 'in_progress'])->where('session_key', 0)->update(['due_at' => $this->audience->dueAt($survey)]);
        AccessAudit::log((int) $survey->organization_id, $actor, 'survey_published', 'survey', (int) $survey->id, $survey->title, [
            'status' => ['old' => 'closed', 'new' => 'open'],
            'closes_at' => ['old' => $old, 'new' => $closes?->toDateTimeString()],
        ]);
        $this->audience->refresh($survey->fresh());

        return $survey->fresh();
    }

    public function archive(User $actor, Survey $survey): Survey
    {
        if (in_array($survey->status, ['open', 'scheduled'], true)) {
            throw new AccessRefused('Close the survey before archiving it.', 'close_first', 422);
        }
        if ($survey->status === 'archived') {
            throw new AccessRefused('The survey is already archived.', 'invalid_status', 422);
        }
        $old = $survey->status;
        $survey->forceFill(['status' => 'archived', 'archived_at' => now(), 'updated_by' => $actor->id])->save();
        AccessAudit::log((int) $survey->organization_id, $actor, 'survey_archived', 'survey', (int) $survey->id, $survey->title, [
            'status' => ['old' => $old, 'new' => 'archived'],
        ]);

        return $survey->fresh();
    }

    public function delete(User $actor, Survey $survey): void
    {
        if (in_array($survey->status, ['open', 'scheduled'], true)) {
            throw new AccessRefused('Close the survey before deleting it.', 'close_first', 422);
        }
        $survey->delete();
        AccessAudit::log((int) $survey->organization_id, $actor, 'survey_deleted', 'survey', (int) $survey->id, $survey->title, [
            'status' => ['old' => $survey->status, 'new' => 'deleted'],
            'responses' => ['old' => (int) $survey->responses_count, 'new' => null],
        ]);
    }

    /** A copy: a survey from a template (or a template from a survey), with its questions, never its answers */
    public function duplicate(User $actor, Survey $source, array $data): Survey
    {
        $asTemplate = (bool) ($data['as_template'] ?? false);
        $attributes = $source->only(['program_id', 'description', 'translations', 'languages', 'trigger_type', 'trigger_session_id', 'follow_up_months',
            'anchor_date', 'anchor_cohort_id', 'respond_within_days', 'anonymous', 'participation', 'consent_text', 'consent_required', 'link_outcomes', 'reminder_days']);
        $attributes['title'] = trim((string) ($data['title'] ?? '')) ?: $source->title.($asTemplate ? '' : ' (copy)');
        if (array_key_exists('program_id', $data)) {
            $attributes = array_merge($attributes, $this->settings((int) $source->organization_id, ['program_id' => $data['program_id']]));
        }
        if ($asTemplate) {
            $attributes['program_id'] = null;
        }

        $copy = DB::transaction(function () use ($actor, $source, $attributes, $asTemplate) {
            $copy = Survey::create($attributes + [
                'organization_id' => $source->organization_id,
                'is_template' => $asTemplate,
                'template_id' => $source->is_template ? $source->id : $source->template_id,
                'status' => 'draft',
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            foreach ($source->questions()->get() as $q) {
                SurveyQuestion::create($q->only(['organization_id', 'bank_question_id', 'question_type', 'question_text', 'help_text', 'options', 'translations', 'is_required', 'display_order']) + ['survey_id' => $copy->id]);
            }
            if (! $asTemplate && ! $source->is_template && (int) $copy->program_id === (int) $source->program_id) {
                foreach ($source->targets()->get() as $t) {
                    SurveyTarget::create($t->only(['target_type', 'target_id', 'audience']) + ['survey_id' => $copy->id]);
                }
            }

            return $copy;
        });
        AccessAudit::log((int) $source->organization_id, $actor, 'survey_created', 'survey', (int) $copy->id, $copy->title, [
            'title' => ['old' => null, 'new' => $copy->title],
            'kind' => ['old' => null, 'new' => $asTemplate ? 'template' : 'survey'],
            'copied_from' => ['old' => null, 'new' => (int) $source->id],
            'questions' => ['old' => null, 'new' => $copy->questions()->count()],
        ]);

        return $copy->fresh();
    }
}
