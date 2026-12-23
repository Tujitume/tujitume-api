<?php

namespace App\Modules\Trainers\Support;

use App\Models\Programs\Program;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerAssignment;
use App\Modules\Trainers\Models\TrainerContract;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Models\TrainerMaterial;

/** What the API sends about trainers and their work (never a token, a file path or who rated) */
final class TrainerPayload
{
    public static function trainer(Trainer $t): array
    {
        $user = $t->user;
        $topics = $t->relationLoaded('topics') ? $t->topics : $t->topics()->get();

        return [
            'id' => (int) $t->id,
            'kind' => $t->kind,
            'status' => $t->status,
            'user_id' => $t->user_id ? (int) $t->user_id : null,
            'name' => $t->displayName(),
            'email' => $user?->email ?? $t->invite_email,
            'image' => $user?->image,
            'headline' => $t->headline,
            'bio' => $t->bio,
            'timezone' => $t->timezone,
            'expertise' => $topics->where('type', 'expertise')->pluck('name')->values()->all(),
            'topics' => $topics->where('type', 'topic')->pluck('name')->values()->all(),
            'invitation' => $t->status === 'invited' ? [
                'email' => $t->invite_email,
                'expires_at' => $t->invite_expires_at?->toISOString(),
                'expired' => (bool) $t->invite_expires_at?->isPast(),
            ] : null,
            'accepted_at' => $t->accepted_at?->toISOString(),
            'created_at' => $t->created_at?->toISOString(),
            'updated_at' => $t->updated_at?->toISOString(),
        ];
    }

    /** The access-engine roles an internal trainer holds (read only: access comes from roles, D-017) */
    public static function roles(Trainer $t): array
    {
        if ($t->kind !== 'internal' || ! $t->user_id) {
            return [];
        }

        return AccessRoleAssignment::where('organization_id', $t->organization_id)->where('user_id', $t->user_id)->with('role')->get()
            ->filter(fn ($a) => $a->role && ! $a->role->trashed())
            ->map(fn ($a) => ['id' => (int) $a->role->id, 'name' => $a->role->name, 'scope_type' => $a->scope_type])->values()->all();
    }

    public static function assignment(TrainerAssignment $a, ?array $programs = null, ?array $cohorts = null): array
    {
        return [
            'id' => (int) $a->id,
            'trainer_id' => (int) $a->trainer_id,
            'program' => ['id' => (int) $a->program_id, 'title' => $programs[$a->program_id] ?? Program::whereKey($a->program_id)->value('program_title')],
            'cohort' => $a->cohort_id ? ['id' => (int) $a->cohort_id, 'name' => $cohorts[$a->cohort_id] ?? self::cohortName((int) $a->organization_id, (int) $a->cohort_id)] : null,
            'role' => $a->role,
            'starts_on' => $a->starts_on?->toDateString(),
            'ends_on' => $a->ends_on?->toDateString(),
            'note' => $a->note,
            'created_at' => $a->created_at?->toISOString(),
        ];
    }

    public static function availability(Trainer $t): array
    {
        return [
            'timezone' => $t->timezone,
            'slots' => $t->slots()->get()->map(fn ($s) => ['weekday' => (int) $s->weekday, 'starts_at' => $s->starts_at, 'ends_at' => $s->ends_at])->values()->all(),
            'exceptions' => $t->exceptions()->get()->map(fn ($e) => [
                'date' => $e->date?->toDateString(), 'available' => (bool) $e->available,
                'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at, 'reason' => $e->reason,
            ])->values()->all(),
        ];
    }

    public static function material(TrainerMaterial $m): array
    {
        return [
            'id' => (int) $m->id,
            'kind' => $m->kind,
            'title' => $m->title,
            'description' => $m->description,
            'url' => $m->kind === 'link' ? $m->url : null,
            'library_item' => $m->library_item_id ? ['type' => 'library_item', 'id' => (int) $m->library_item_id] : null,
            'file' => $m->stored_file_id ? ['name' => $m->file_name] : null,
            'program_id' => $m->program_id ? (int) $m->program_id : null,
            'cohort_id' => $m->cohort_id ? (int) $m->cohort_id : null,
            'created_at' => $m->created_at?->toISOString(),
        ];
    }

    public static function deliverable(TrainerDeliverable $d): array
    {
        return [
            'id' => (int) $d->id,
            'trainer_id' => (int) $d->trainer_id,
            'title' => $d->title,
            'description' => $d->description,
            'due_on' => $d->due_on?->toDateString(),
            'status' => $d->status,
            'overdue' => in_array($d->status, ['pending', 'returned'], true) && $d->due_on !== null && $d->due_on->lt(now()->startOfDay()),
            'program_id' => $d->program_id ? (int) $d->program_id : null,
            'cohort_id' => $d->cohort_id ? (int) $d->cohort_id : null,
            'submission' => $d->submitted_at ? [
                'url' => $d->submission_url,
                'note' => $d->submission_note,
                'file' => $d->stored_file_id ? ['name' => $d->file_name] : null,
                'submitted_at' => $d->submitted_at->toISOString(),
                'on_time' => $d->onTime(),
            ] : null,
            'review' => $d->reviewed_at ? [
                'comment' => $d->review_comment,
                'reviewed_at' => $d->reviewed_at->toISOString(),
            ] : null,
            'created_at' => $d->created_at?->toISOString(),
        ];
    }

    public static function contract(TrainerContract $c): array
    {
        return [
            'id' => (int) $c->id,
            'trainer_id' => (int) $c->trainer_id,
            'title' => $c->title,
            'fee_amount' => (float) $c->fee_amount,
            'currency' => $c->currency,
            'basis' => $c->basis,
            'starts_on' => $c->starts_on?->toDateString(),
            'ends_on' => $c->ends_on?->toDateString(),
            'status' => $c->status,
            'program_id' => $c->program_id ? (int) $c->program_id : null,
            'document' => $c->stored_file_id ? ['kind' => 'file', 'name' => $c->file_name] : ($c->document_url ? ['kind' => 'link', 'url' => $c->document_url] : null),
            'notes' => $c->notes,
            'created_at' => $c->created_at?->toISOString(),
            'updated_at' => $c->updated_at?->toISOString(),
        ];
    }

    private static function cohortName(int $organizationId, int $cohortId): ?string
    {
        return CohortDirectory::find($organizationId, $cohortId)?->name;
    }
}
