<?php

namespace App\Modules\Surveys\Support;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyBankQuestion;
use App\Modules\Surveys\Models\SurveyQuestion;
use App\Modules\Surveys\Models\SurveyTarget;
use App\Support\ApiContract;

/** What the staff pages receive for a survey, a question and a target. */
final class SurveyPayload
{
    public static function survey(Survey $survey, User $viewer, bool $full = false): array
    {
        $creator = $survey->created_by ? User::find($survey->created_by) : null;
        $out = [
            'id' => (int) $survey->id,
            'title' => $survey->title,
            'description' => $survey->description,
            'is_template' => (bool) $survey->is_template,
            'template_id' => $survey->template_id ? (int) $survey->template_id : null,
            'status' => $survey->status,
            'status_meta' => self::statusMeta('survey', (string) $survey->status),
            'program' => $survey->program_id ? ['id' => (int) $survey->program_id, 'title' => Program::whereKey($survey->program_id)->value('program_title')] : null,
            'trigger' => [
                'type' => $survey->trigger_type,
                'session_id' => $survey->trigger_session_id ? (int) $survey->trigger_session_id : null,
                'follow_up_months' => $survey->follow_up_months,
                'anchor_date' => $survey->anchor_date?->toDateString(),   // shown in the reader's date format
                'anchor_day' => $survey->anchor_date?->toDateString(),    // the same day as YYYY-MM-DD, for edit forms
                'anchor_cohort_id' => $survey->anchor_cohort_id ? (int) $survey->anchor_cohort_id : null,
            ],
            'opens_at' => $survey->opens_at,
            'closes_at' => $survey->closes_at,
            'respond_within_days' => $survey->respond_within_days,
            'anonymous' => (bool) $survey->anonymous,
            'participation' => $survey->participation,
            'consent_required' => (bool) $survey->consent_required,
            'link_outcomes' => (bool) $survey->link_outcomes,
            'languages' => $survey->offeredLanguages(),
            'reminder_days' => array_values((array) ($survey->reminder_days ?? [])),
            'questions_count' => $survey->questions()->count(),
            'responses_count' => (int) $survey->responses_count,
            'asked_count' => $survey->participants()->where('status', '!=', 'removed')->count(),
            'created_by' => $creator ? ['id' => (int) $creator->id, 'name' => OrganizationRecords::personName($creator)] : null,
            'published_at' => $survey->published_at,
            'opened_at' => $survey->opened_at,
            'closed_at' => $survey->closed_at,
            'archived_at' => $survey->archived_at,
            'created_at' => $survey->created_at,
            'updated_at' => $survey->updated_at,
            'can' => [
                'edit' => $survey->status !== 'archived' && AccessEngine::can($viewer, 'surveys.edit', $survey),
                'publish' => ! $survey->is_template && AccessEngine::can($viewer, 'surveys.publish', $survey),
                'delete' => ! in_array($survey->status, ['open', 'scheduled'], true) && AccessEngine::can($viewer, 'surveys.delete', $survey),
                'export' => AccessEngine::can($viewer, 'surveys.export', $survey),
            ],
        ];
        if ($full) {
            $out['translations'] = (object) ($survey->translations ?? []);
            $out['consent_text'] = $survey->consent_text;
            $out['questions'] = $survey->questions()->get()->map(fn (SurveyQuestion $q) => self::question($q))->values()->all();
            $out['targets'] = $survey->targets()->get()->map(fn (SurveyTarget $t) => self::target((int) $survey->organization_id, $t))->values()->all();
        }

        return $out;
    }

    /** @param SurveyQuestion|SurveyBankQuestion $q */
    public static function question($q): array
    {
        $out = [
            'id' => (int) $q->id,
            'question_type' => $q->question_type,
            'question_text' => $q->question_text,
            'help_text' => $q->help_text,
            'options' => array_values((array) ($q->options ?? [])),
            'translations' => (object) ($q->translations ?? []),
            'is_required' => (bool) $q->is_required,
        ];
        if ($q instanceof SurveyQuestion) {
            $out['display_order'] = (int) $q->display_order;
            $out['bank_question_id'] = $q->bank_question_id ? (int) $q->bank_question_id : null;
        } else {
            $out['category'] = $q->category;
            $out['times_used'] = (int) $q->times_used;
            $out['created_at'] = $q->created_at;
            $out['updated_at'] = $q->updated_at;
        }

        return $out;
    }

    public static function target(int $organizationId, SurveyTarget $t): array
    {
        $label = match ($t->target_type) {
            'program' => Program::whereKey($t->target_id)->value('program_title'),
            'cohort' => CohortDirectory::ready() ? Cohort::withTrashed()->whereKey($t->target_id)->value('name') : null,
            'role' => AccessRole::withTrashed()->whereKey($t->target_id)->value('name'),
            'user' => OrganizationRecords::personName(User::find($t->target_id)),
            default => null,
        };

        return ['type' => $t->target_type, 'id' => (int) $t->target_id, 'audience' => $t->audience, 'label' => $label];
    }

    public static function statusMeta(string $group, string $value): array
    {
        return ApiContract::statusMeta($group, $value);
    }
}
