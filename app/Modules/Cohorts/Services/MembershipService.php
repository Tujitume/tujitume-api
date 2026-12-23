<?php

namespace App\Modules\Cohorts\Services;

use App\Models\Auth\User;
use App\Models\Programs\ProgramApplication;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Modules\Cohorts\Jobs\SendCohortNotices;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Support\CohortAccess;
use Illuminate\Support\Facades\DB;

/**
 * Who is in a cohort (PHASE3_DESIGN.md section 3): add (one or many, from the program's eligible applications), remove
 * with a reason, move to another cohort of the program. Each join and leave is audited, announced to the participant
 * and dispatched as CohortMembershipChanged once committed.
 */
class MembershipService
{
    /**
     * @param  list<int>  $applicationIds
     * @return array{added: list<CohortMember>, skipped: list<array{application_id:int, reason:string}>}
     */
    public function add(User $actor, Cohort $cohort, array $applicationIds): array
    {
        $applicationIds = array_values(array_unique(array_map('intval', $applicationIds)));

        [$added, $skipped, $cohort] = DB::transaction(function () use ($actor, $cohort, $applicationIds) {
            $cohort = Cohort::whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($cohort);
            $applications = ProgramApplication::whereIn('id', $applicationIds)->where('program_id', $cohort->program_id)->get()->keyBy('id');
            $elsewhere = CohortMember::whereIn('application_id', $applicationIds)->where('program_id', $cohort->program_id)
                ->whereNull('left_at')->whereHas('cohort')->pluck('cohort_id', 'application_id');

            $skipped = [];
            $toAdd = [];
            foreach ($applicationIds as $id) {
                $application = $applications[$id] ?? null;
                $reason = match (true) {
                    $application === null => 'not_found',
                    ! in_array($application->status, CohortAccess::ELIGIBLE, true) => 'not_eligible',
                    isset($elsewhere[$id]) && (int) $elsewhere[$id] === (int) $cohort->id => 'already_member',
                    isset($elsewhere[$id]) => 'in_another_cohort',
                    default => null,
                };
                if ($reason) {
                    $skipped[] = ['application_id' => $id, 'reason' => $reason];
                } else {
                    $toAdd[] = $application;
                }
            }
            if (! $toAdd) {
                throw new AccessRefused('None of these applications can join this cohort.', 'nothing_added', 422, ['skipped' => $skipped]);
            }
            $this->assertSeats($cohort, count($toAdd));

            $added = [];
            foreach ($toAdd as $application) {
                $member = $this->join($actor, $cohort, $application);
                AccessAudit::log((int) $cohort->organization_id, $actor, 'cohort_member_added', 'cohort_member', (int) $member->id, $application->startup_name, [
                    'cohort' => ['old' => null, 'new' => $cohort->name],
                    'application_id' => ['old' => null, 'new' => (int) $application->id],
                ]);
                $added[] = $member;
            }

            return [$added, $skipped, $cohort];
        });

        foreach ($added as $member) {
            $this->announce($member, CohortMembershipChanged::JOINED);
        }
        $this->notify($actor, array_map(fn (CohortMember $m) => [$m, 'added', $cohort, null], $added));

        return ['added' => $added, 'skipped' => $skipped];
    }

    public function remove(User $actor, Cohort $cohort, CohortMember $member, string $reason): CohortMember
    {
        $member = DB::transaction(function () use ($actor, $cohort, $member, $reason) {
            $member = CohortMember::whereKey($member->id)->lockForUpdate()->firstOrFail();
            if ($member->left_at !== null) {
                throw new AccessRefused('This participant already left the cohort.', 'already_left', 422);
            }
            $member->update(['left_at' => now(), 'left_reason' => $reason, 'removed_by' => $actor->id]);
            AccessAudit::log((int) $cohort->organization_id, $actor, 'cohort_member_removed', 'cohort_member', (int) $member->id, $member->application?->startup_name, [
                'cohort' => ['old' => $cohort->name, 'new' => null],
                'reason' => ['old' => null, 'new' => $reason],
            ]);

            return $member;
        });
        $this->announce($member, CohortMembershipChanged::LEFT);
        $this->notify($actor, [[$member, 'removed', $cohort, null]]);

        return $member->fresh(['application', 'user']);
    }

    /** Move a current member to another open cohort of the same program (they leave one and join the other) */
    public function move(User $actor, Cohort $from, CohortMember $member, Cohort $to, ?string $reason): CohortMember
    {
        if ((int) $to->id === (int) $from->id) {
            throw new AccessRefused('Choose another cohort.', 'same_cohort', 422, ['errors' => ['to_cohort_id' => ['Choose another cohort.']]]);
        }
        if ((int) $to->program_id !== (int) $from->program_id) {
            throw new AccessRefused('A participant can only move to a cohort of the same program.', 'other_program', 422,
                ['errors' => ['to_cohort_id' => ['Choose a cohort of the same program.']]]);
        }

        [$old, $new, $to] = DB::transaction(function () use ($actor, $from, $member, $to, $reason) {
            $to = Cohort::whereKey($to->id)->lockForUpdate()->firstOrFail();
            $old = CohortMember::whereKey($member->id)->lockForUpdate()->firstOrFail();
            if ($old->left_at !== null) {
                throw new AccessRefused('This participant already left the cohort.', 'already_left', 422);
            }
            $this->assertOpen($to);
            $this->assertSeats($to, 1);
            $application = $old->application;
            $old->update(['left_at' => now(), 'left_reason' => $reason ?: 'Moved to '.$to->name, 'removed_by' => $actor->id]);
            $new = $this->join($actor, $to, $application, (int) $old->user_id ?: null);
            AccessAudit::log((int) $to->organization_id, $actor, 'cohort_member_moved', 'cohort_member', (int) $new->id, $application?->startup_name, array_filter([
                'cohort' => ['old' => $from->name, 'new' => $to->name],
                'reason' => $reason ? ['old' => null, 'new' => $reason] : null,
            ]));

            return [$old, $new, $to];
        });
        $this->announce($old, CohortMembershipChanged::LEFT);
        $this->announce($new, CohortMembershipChanged::JOINED);
        $this->notify($actor, [[$new, 'moved', $to, $from]]);

        return $new->fresh(['application', 'user']);
    }

    /**
     * Every current member leaves (archive, delete). Runs inside the caller's transaction; the caller announces the
     * rows afterwards (announceLeft).
     *
     * @return list<CohortMember>
     */
    public function leaveAll(User $actor, Cohort $cohort, string $reason): array
    {
        $members = $cohort->activeMembers()->get();
        foreach ($members as $member) {
            $member->update(['left_at' => now(), 'left_reason' => $reason, 'removed_by' => $actor->id]);
        }

        return $members->all();
    }

    /** @param  list<CohortMember>  $members */
    public function announceLeft(array $members): void
    {
        foreach ($members as $member) {
            $this->announce($member, CohortMembershipChanged::LEFT);
        }
    }

    /** A new member row, or the row of someone who left this cohort before (one row per cohort and application) */
    private function join(User $actor, Cohort $cohort, ?ProgramApplication $application, ?int $userId = null): CohortMember
    {
        $values = [
            'organization_id' => $cohort->organization_id,
            'program_id' => $cohort->program_id,
            'user_id' => $application?->user_id ?: $userId,
            'joined_at' => now(),
            'left_at' => null,
            'left_reason' => null,
            'added_by' => $actor->id,
            'removed_by' => null,
        ];
        $member = CohortMember::where('cohort_id', $cohort->id)->where('application_id', $application?->id)->first();
        if ($member) {
            $member->update($values);

            return $member;
        }

        return CohortMember::create($values + ['cohort_id' => $cohort->id, 'application_id' => $application?->id]);
    }

    private function assertOpen(Cohort $cohort): void
    {
        if (! in_array($cohort->status, CohortAccess::OPEN, true)) {
            throw new AccessRefused('This cohort is '.$cohort->status.'. Only draft and active cohorts take new members.', 'cohort_closed', 422);
        }
    }

    private function assertSeats(Cohort $cohort, int $joining): void
    {
        if ($cohort->capacity === null) {
            return;
        }
        $left = max(0, (int) $cohort->capacity - $cohort->activeMembers()->count());
        if ($joining > $left) {
            throw new AccessRefused("This cohort has {$left} seats left.", 'cohort_full', 422, ['seats_left' => $left]);
        }
    }

    private function announce(CohortMember $member, string $change): void
    {
        event(new CohortMembershipChanged((int) $member->organization_id, (int) $member->program_id, (int) $member->cohort_id,
            $member->user_id ? (int) $member->user_id : null, $member->application_id ? (int) $member->application_id : null, $change));
    }

    /** @param  list<array{0:CohortMember,1:string,2:Cohort,3:?Cohort}>  $items  member, added|removed|moved, cohort, from */
    private function notify(User $actor, array $items): void
    {
        $notices = [];
        foreach ($items as [$member, $kind, $cohort, $from]) {
            if (! $member->user_id) {
                continue; // a guest application has no account to tell
            }
            $notices[] = SendCohortNotices::participant((int) $member->user_id, (int) $actor->id, $kind, $cohort, $from);
        }
        if ($notices) {
            SendCohortNotices::dispatch($notices);
        }
    }
}
