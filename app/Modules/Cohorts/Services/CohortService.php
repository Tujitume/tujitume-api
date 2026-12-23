<?php

namespace App\Modules\Cohorts\Services;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Services\AssignmentService;
use App\Modules\Cohorts\Models\Cohort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cohorts of a program (PHASE3_DESIGN.md section 3): create, change, archive (every current member leaves) and delete
 * (members leave, the roles given for the cohort stop reaching it). Audited with old and new values.
 */
class CohortService
{
    /** Statuses a PATCH may set (archived has its own action) */
    public const EDITABLE_STATUSES = ['draft', 'active', 'completed'];

    public function __construct(private MembershipService $memberships, private AssignmentService $assignments)
    {
    }

    public function create(User $actor, int $organizationId, Program $program, array $data): Cohort
    {
        $this->assertNameFree((int) $program->id, $data['name']);
        $this->assertDates($data['starts_on'] ?? null, $data['ends_on'] ?? null);

        return DB::transaction(function () use ($actor, $organizationId, $program, $data) {
            $cohort = Cohort::create([
                'organization_id' => $organizationId,
                'program_id' => $program->id,
                'name' => trim($data['name']),
                'description' => $data['description'] ?? null,
                'status' => $data['status'] ?? 'draft',
                'starts_on' => $data['starts_on'] ?? null,
                'ends_on' => $data['ends_on'] ?? null,
                'capacity' => $data['capacity'] ?? null,
                'created_by' => $actor->id,
            ]);
            AccessAudit::log($organizationId, $actor, 'cohort_created', 'cohort', (int) $cohort->id, $cohort->name,
                AccessAudit::diff([], $this->values($cohort->fresh(), $program)));

            return $cohort->fresh(['program']);
        });
    }

    public function update(User $actor, Cohort $cohort, array $data): Cohort
    {
        if ($cohort->status === 'archived') {
            throw new AccessRefused('This cohort is archived. It can no longer be changed.', 'cohort_archived', 422);
        }
        if (array_key_exists('name', $data) && Str::lower(trim((string) $data['name'])) !== Str::lower($cohort->name)) {
            $this->assertNameFree((int) $cohort->program_id, (string) $data['name'], (int) $cohort->id);
        }
        $starts = array_key_exists('starts_on', $data) ? $data['starts_on'] : $cohort->starts_on?->format('Y-m-d');
        $ends = array_key_exists('ends_on', $data) ? $data['ends_on'] : $cohort->ends_on?->format('Y-m-d');
        $this->assertDates($starts, $ends);
        if (array_key_exists('capacity', $data) && $data['capacity'] !== null) {
            $current = $cohort->activeMembers()->count();
            if ((int) $data['capacity'] < $current) {
                throw new AccessRefused("The cohort already has {$current} members. Set a capacity of at least {$current}.", 'capacity_too_low', 422,
                    ['errors' => ['capacity' => ["The cohort already has {$current} members."]]]);
            }
        }

        return DB::transaction(function () use ($actor, $cohort, $data) {
            $program = $cohort->program;
            $old = $this->values($cohort, $program);
            $changes = array_intersect_key($data, array_flip(['name', 'description', 'status', 'starts_on', 'ends_on', 'capacity']));
            if (isset($changes['name'])) {
                $changes['name'] = trim($changes['name']);
            }
            if (array_key_exists('status', $changes) && $changes['status'] === null) {
                unset($changes['status']); // "no change"
            }
            $cohort->fill($changes)->save();
            $cohort->refresh();
            $diff = AccessAudit::diff($old, $this->values($cohort, $program));
            if ($diff) {
                AccessAudit::log((int) $cohort->organization_id, $actor, 'cohort_updated', 'cohort', (int) $cohort->id, $cohort->name, $diff);
            }

            return $cohort->load('program');
        });
    }

    /** Archived is final: every current member leaves; only delete is possible afterwards */
    public function archive(User $actor, Cohort $cohort): Cohort
    {
        if ($cohort->status === 'archived') {
            throw new AccessRefused('This cohort is already archived.', 'cohort_archived', 422);
        }
        [$cohort, $left] = DB::transaction(function () use ($actor, $cohort) {
            $cohort = Cohort::whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            $oldStatus = $cohort->status;
            $left = $this->memberships->leaveAll($actor, $cohort, 'Cohort archived');
            $cohort->update(['status' => 'archived']);
            AccessAudit::log((int) $cohort->organization_id, $actor, 'cohort_archived', 'cohort', (int) $cohort->id, $cohort->name, [
                'status' => ['old' => $oldStatus, 'new' => 'archived'],
                'members' => ['old' => count($left), 'new' => 0],
            ]);

            return [$cohort, $left];
        });
        $this->memberships->announceLeft($left);

        return $cohort->load('program');
    }

    public function delete(User $actor, Cohort $cohort): void
    {
        $left = DB::transaction(function () use ($actor, $cohort) {
            $cohort = Cohort::whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            $members = $cohort->activeMembers()->count();
            $left = $this->memberships->leaveAll($actor, $cohort, 'Cohort deleted');
            $this->assignments->dropCohort($actor, (int) $cohort->organization_id, (int) $cohort->id);
            $cohort->delete();
            AccessAudit::log((int) $cohort->organization_id, $actor, 'cohort_deleted', 'cohort', (int) $cohort->id, $cohort->name, [
                'name' => ['old' => $cohort->name, 'new' => null],
                'status' => ['old' => $cohort->status, 'new' => null],
                'members' => ['old' => $members, 'new' => null],
            ]);

            return $left;
        });
        $this->memberships->announceLeft($left);
    }

    private function assertNameFree(int $programId, string $name, ?int $exceptId = null): void
    {
        $taken = Cohort::where('program_id', $programId)->whereRaw('lower(name) = ?', [Str::lower(trim($name))])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($taken) {
            throw new AccessRefused('This program already has a cohort with this name.', 'duplicate_name', 422,
                ['errors' => ['name' => ['This program already has a cohort with this name.']]]);
        }
    }

    private function assertDates(?string $starts, ?string $ends): void
    {
        if ($starts && $ends && $ends < $starts) {
            throw new AccessRefused('The end date cannot be before the start date.', 'invalid_dates', 422,
                ['errors' => ['ends_on' => ['The end date cannot be before the start date.']]]);
        }
    }

    /** The audited fields (old values are read before the change) */
    private function values(Cohort $cohort, ?Program $program): array
    {
        return [
            'program' => $program?->program_title,
            'name' => $cohort->name,
            'description' => $cohort->description !== null ? Str::limit((string) $cohort->description, 300) : null,
            'status' => $cohort->status,
            'starts_on' => $cohort->starts_on?->format('Y-m-d'),
            'ends_on' => $cohort->ends_on?->format('Y-m-d'),
            'capacity' => $cohort->capacity !== null ? (int) $cohort->capacity : null,
        ];
    }
}
