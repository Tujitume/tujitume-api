<?php

namespace App\Modules\Delegation\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessAssignmentTarget;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Revocation;
use App\Modules\Access\Safeguards;
use App\Modules\Access\SystemRoles;
use App\Modules\Access\Versions;
use App\Modules\Delegation\Models\Delegation;
use App\Modules\Delegation\Models\DelegationRole;
use App\Modules\Delegation\Models\DelegationTarget;
use App\Modules\Delegation\Models\DelegationTask;
use App\Modules\Delegation\Support\ApprovalTasks;
use App\Modules\Delegation\Support\DelegatedAccess;
use App\Modules\Delegation\Support\Notifier;
use App\Modules\Delegation\Support\Scope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Delegation and handover (guide section 2). A staff member passes some of their own extra roles, for the
 * organization or some of its programs or cohorts, and their approval tasks to a colleague:
 *   temporary  between a start and an end date; the delegator keeps their own access; it returns by itself at the
 *              end (the sweep) or earlier when reclaimed;
 *   permanent  when accepted, the roles and tasks move for good (the delegator loses exactly what moved).
 * The recipient accepts or rejects. Safeguards: only what you hold, inside its scope; never Super Admin; Phase 1's
 * rules on yourself, the owner and Super Admins. Everything is audited (subject "delegation") and both people are told.
 */
class DelegationService
{
    public const MAX_OPEN = 20;

    // ── Create ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array{to_user_id:int, kind:string, starts_at?:?string, ends_at?:?string, scope_type:string, program_ids?:array,
     *   cohort_ids?:array, role_ids?:array, include_approvals?:bool, approval_request_ids?:array, move_programs?:bool, note?:?string}  $input
     */
    public function create(User $from, int $organizationId, array $input): Delegation
    {
        if (! DelegatedAccess::activeMembers($organizationId, [(int) $from->id])) {
            throw new AccessRefused('Only active members can delegate.', 'member_ended', 422);
        }
        $to = $this->recipient($from, $organizationId, (int) ($input['to_user_id'] ?? 0));
        $kind = (string) $input['kind'];
        [$startsAt, $endsAt] = $kind === Delegation::TEMPORARY ? $this->period($input) : [null, null];
        [$scopeType, $targets] = $this->scope($organizationId, (string) $input['scope_type'], $input);

        $roles = $this->roles($from, $to, $organizationId, $kind, $scopeType, $targets, array_map('intval', (array) ($input['role_ids'] ?? [])));
        $includeApprovals = (bool) ($input['include_approvals'] ?? false);
        $taskIds = $this->tasks($from, $organizationId, $kind, $includeApprovals, $scopeType, $targets, $input['approval_request_ids'] ?? null);
        if (! $roles && ! $includeApprovals) {
            throw new AccessRefused('Choose at least one role or the approval tasks to delegate.', 'nothing_to_delegate', 422, ['errors' => ['role_ids' => ['Choose at least one role or include the approval tasks.']]]);
        }
        $movePrograms = $kind === Delegation::PERMANENT && $scopeType === 'programs' && (bool) ($input['move_programs'] ?? false);

        if (Delegation::where('organization_id', $organizationId)->where('from_user_id', $from->id)->whereIn('status', Delegation::OPEN)->count() >= self::MAX_OPEN) {
            throw new AccessRefused('You have too many open delegations. End or cancel some first.', 'too_many', 422);
        }
        $note = isset($input['note']) && trim((string) $input['note']) !== '' ? trim((string) $input['note']) : null;

        $delegation = DB::transaction(function () use ($from, $to, $organizationId, $kind, $startsAt, $endsAt, $scopeType, $targets, $roles, $includeApprovals, $taskIds, $movePrograms, $note) {
            $delegation = Delegation::create([
                'organization_id' => $organizationId,
                'from_user_id' => $from->id,
                'to_user_id' => $to->id,
                'kind' => $kind,
                'status' => Delegation::PENDING,
                'scope_type' => $scopeType,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'include_approvals' => $includeApprovals,
                'move_programs' => $movePrograms,
                'note' => $note,
                'created_by' => $from->id,
            ]);
            foreach ($targets as $id) {
                DelegationTarget::create(['delegation_id' => $delegation->id, 'target_type' => $scopeType === 'cohorts' ? 'cohort' : 'program', 'target_id' => $id]);
            }
            foreach ($roles as $assignment) {
                DelegationRole::create([
                    'delegation_id' => $delegation->id, 'access_role_id' => $assignment->access_role_id,
                    'source_assignment_id' => $assignment->id, 'role_name' => $assignment->role?->name,
                ]);
            }
            foreach ($taskIds ?? [] as $id) {
                DelegationTask::create(['delegation_id' => $delegation->id, 'approval_request_id' => $id]);
            }
            $delegation->load(['roles', 'targets', 'tasks', 'from', 'to']);

            AccessAudit::log($organizationId, $from, 'delegation_created', 'delegation', (int) $delegation->id, $this->label($delegation), [
                'kind' => ['old' => null, 'new' => $kind],
                'status' => ['old' => null, 'new' => Delegation::PENDING],
                'to' => ['old' => null, 'new' => Notifier::name($to)],
                'scope' => ['old' => null, 'new' => Scope::label($organizationId, $scopeType, $targets)],
                'roles' => ['old' => null, 'new' => $delegation->roles->pluck('role_name')->filter()->implode(', ') ?: null],
                'approvals' => ['old' => null, 'new' => $includeApprovals ? ($taskIds === null ? 'in scope' : count($taskIds).' chosen') : null],
                'starts_at' => ['old' => null, 'new' => $startsAt?->toDateTimeString()],
                'ends_at' => ['old' => null, 'new' => $endsAt?->toDateTimeString()],
            ]);

            return $delegation;
        });

        Notifier::requested($delegation);

        return $delegation;
    }

    // ── Answer ─────────────────────────────────────────────────────────────────────────────────────────

    public function accept(User $actor, Delegation $delegation): Delegation
    {
        $this->assertRecipient($actor, $delegation);
        $organizationId = (int) $delegation->organization_id;

        $delegation = DB::transaction(function () use ($actor, $delegation, $organizationId) {
            /** @var Delegation $d */
            $d = Delegation::whereKey($delegation->id)->lockForUpdate()->firstOrFail();
            $d->load(['roles.role', 'targets', 'tasks', 'from', 'to']);
            $this->assertPending($d);
            if ($d->isTemporary() && $d->ends_at && $d->ends_at->lte(now())) {
                throw new AccessRefused('This delegation has already passed its end date.', 'expired', 422);
            }
            $this->recheck($d);

            if ($d->isTemporary()) {
                $startsNow = $d->starts_at && $d->starts_at->lte(now());
                $d->update(['status' => Delegation::ACTIVE, 'decided_at' => now(), 'started_at' => $startsNow ? now() : null]);
                AccessAudit::log($organizationId, $actor, 'delegation_accepted', 'delegation', (int) $d->id, $this->label($d), [
                    'status' => ['old' => Delegation::PENDING, 'new' => Delegation::ACTIVE],
                    'works_from' => ['old' => null, 'new' => ($startsNow ? now() : $d->starts_at)?->toDateTimeString()],
                    'returns_on' => ['old' => null, 'new' => $d->ends_at?->toDateTimeString()],
                ]);
                if ($startsNow) {
                    Revocation::refresh((int) $d->to_user_id);
                }

                return $d;
            }

            $moved = $this->transfer($actor, $d);
            $d->update(['status' => Delegation::COMPLETED, 'decided_at' => now(), 'started_at' => now(), 'ended_at' => now()]);
            AccessAudit::log($organizationId, $actor, 'delegation_completed', 'delegation', (int) $d->id, $this->label($d), [
                'status' => ['old' => Delegation::PENDING, 'new' => Delegation::COMPLETED],
                'roles_moved' => ['old' => null, 'new' => implode(', ', $moved['roles']) ?: null],
                'approval_tasks_moved' => ['old' => null, 'new' => $moved['tasks']],
                'programs_moved' => ['old' => null, 'new' => implode(', ', $moved['programs']) ?: null],
                'programs_kept' => ['old' => null, 'new' => implode(', ', $moved['programs_kept']) ?: null],
            ]);
            Revocation::refresh([(int) $d->from_user_id, (int) $d->to_user_id]);

            return $d;
        });

        Notifier::toDelegator($delegation, Notifier::name($actor).($delegation->isTemporary()
            ? ' accepted your delegation. It works until '.$delegation->ends_at?->toFormattedDateString().'.'
            : ' accepted your handover. The responsibilities are now theirs.'));

        return $delegation->fresh(['roles', 'targets', 'tasks', 'from', 'to']);
    }

    public function reject(User $actor, Delegation $delegation, ?string $note): Delegation
    {
        $this->assertRecipient($actor, $delegation);
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        DB::transaction(function () use ($actor, $delegation, $note) {
            $d = Delegation::whereKey($delegation->id)->lockForUpdate()->firstOrFail();
            $this->assertPending($d);
            $d->update(['status' => Delegation::REJECTED, 'decided_at' => now(), 'decision_note' => $note]);
            AccessAudit::log((int) $d->organization_id, $actor, 'delegation_rejected', 'delegation', (int) $d->id, $this->label($d), [
                'status' => ['old' => Delegation::PENDING, 'new' => Delegation::REJECTED],
                'reason' => ['old' => null, 'new' => $note],
            ]);
        });
        Notifier::toDelegator($delegation, Notifier::name($actor).' rejected your delegation.'.($note ? ' Reason: '.$note : ''));

        return $delegation->fresh(['roles', 'targets', 'tasks', 'from', 'to']);
    }

    /**
     * The delegator (or someone with delegation.delete) takes it back: a pending one is cancelled, an active temporary
     * one ends now and the recipient's access returns at once. A completed handover cannot be taken back.
     */
    public function reclaim(User $actor, Delegation $delegation, ?string $reason): Delegation
    {
        $organizationId = (int) $delegation->organization_id;
        if ((int) $actor->id !== (int) $delegation->from_user_id) {
            if (! AccessEngine::can($actor, 'delegation.delete')) {
                throw new AccessRefused('Only the person who delegated can take it back.', 'forbidden', 403, ['permission' => 'delegation.delete']);
            }
            if ((int) $actor->id !== (int) $delegation->to_user_id) {
                Safeguards::assertCanTouch($actor, $organizationId, (int) $delegation->from_user_id);
            }
        }
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        $result = DB::transaction(function () use ($actor, $delegation, $reason, $organizationId) {
            $d = Delegation::whereKey($delegation->id)->lockForUpdate()->firstOrFail();
            if ($d->status === Delegation::PENDING) {
                $d->update(['status' => Delegation::CANCELLED, 'ended_at' => now(), 'ended_by' => $actor->id, 'end_reason' => 'cancelled']);
                AccessAudit::log($organizationId, $actor, 'delegation_cancelled', 'delegation', (int) $d->id, $this->label($d), [
                    'status' => ['old' => Delegation::PENDING, 'new' => Delegation::CANCELLED],
                    'reason' => ['old' => null, 'new' => $reason],
                ]);

                return [$d, false];
            }
            if ($d->status !== Delegation::ACTIVE || ! $d->isTemporary()) {
                throw new AccessRefused($d->status === Delegation::COMPLETED
                    ? 'A completed handover cannot be taken back. Delegate back to the person instead.'
                    : 'This delegation has already ended.', 'not_open', 422);
            }
            $wasWorking = $d->isEffective();
            $d->update(['status' => Delegation::RECLAIMED, 'ended_at' => now(), 'ended_by' => $actor->id, 'end_reason' => 'reclaimed']);
            AccessAudit::log($organizationId, $actor, 'delegation_reclaimed', 'delegation', (int) $d->id, $this->label($d), [
                'status' => ['old' => Delegation::ACTIVE, 'new' => Delegation::RECLAIMED],
                'returns_on' => ['old' => $d->ends_at?->toDateTimeString(), 'new' => now()->toDateTimeString()],
                'reason' => ['old' => null, 'new' => $reason],
            ]);
            if ($wasWorking) {
                Revocation::refresh((int) $d->to_user_id);
            }

            return [$d, true];
        });

        [$d, $wasActive] = $result;
        Notifier::toRecipient($d, $wasActive
            ? Notifier::name($actor).' took back the responsibilities they had delegated to you.'
            : Notifier::name($actor).' cancelled the delegation they had asked you to take.', (int) $actor->id);
        if ((int) $actor->id !== (int) $d->from_user_id) {
            Notifier::toDelegator($d, Notifier::name($actor).' ended your delegation.', (int) $actor->id);
        }

        return $d->fresh(['roles', 'targets', 'tasks', 'from', 'to']);
    }

    // ── The sweep (scheduled, idempotent) ──────────────────────────────────────────────────────────────

    /** @return array{started:int, expired:int, unanswered:int, ended:int} */
    public function sweep(): array
    {
        $done = ['started' => 0, 'expired' => 0, 'unanswered' => 0, 'ended' => 0];
        if (! DelegatedAccess::ready()) {
            return $done;
        }
        $now = now();

        // Ended by the clock: everything returns to the delegator
        foreach (Delegation::where('kind', Delegation::TEMPORARY)->where('status', Delegation::ACTIVE)->where('ends_at', '<=', $now)->get() as $d) {
            if ($this->move($d, Delegation::ACTIVE, ['status' => Delegation::EXPIRED, 'ended_at' => $now, 'end_reason' => 'expired'])) {
                AccessAudit::log((int) $d->organization_id, null, 'delegation_expired', 'delegation', (int) $d->id, $this->label($d), [
                    'status' => ['old' => Delegation::ACTIVE, 'new' => Delegation::EXPIRED],
                ]);
                Revocation::refresh((int) $d->to_user_id);
                Notifier::toRecipient($d, 'A delegation to you has ended. The responsibilities are back with '.Notifier::name($d->from).'.');
                Notifier::toDelegator($d, 'Your delegation to '.Notifier::name($d->to).' has ended. Your responsibilities are back with you.', (int) $d->to_user_id);
                $done['expired']++;
            }
        }

        // Started by the clock (accepted before its start date)
        foreach (Delegation::where('kind', Delegation::TEMPORARY)->where('status', Delegation::ACTIVE)->whereNull('started_at')
            ->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->get() as $d) {
            if (Delegation::whereKey($d->id)->where('status', Delegation::ACTIVE)->whereNull('started_at')->update(['started_at' => $now, 'updated_at' => $now]) === 1) {
                AccessAudit::log((int) $d->organization_id, null, 'delegation_started', 'delegation', (int) $d->id, $this->label($d), [
                    'started_at' => ['old' => null, 'new' => $now->toDateTimeString()],
                ]);
                Revocation::refresh((int) $d->to_user_id);
                Notifier::toRecipient($d, 'The delegation from '.Notifier::name($d->from).' starts now. It works until '.$d->ends_at?->toFormattedDateString().'.');
                $done['started']++;
            }
        }

        // Never answered: a temporary request at its end date, a permanent one after 14 days
        $unanswered = Delegation::where('status', Delegation::PENDING)->where(fn ($q) => $q
            ->where(fn ($t) => $t->where('kind', Delegation::TEMPORARY)->where('ends_at', '<=', $now))
            ->orWhere(fn ($p) => $p->where('kind', Delegation::PERMANENT)->where('created_at', '<=', $now->copy()->subDays(14))))->get();
        foreach ($unanswered as $d) {
            if ($this->move($d, Delegation::PENDING, ['status' => Delegation::EXPIRED, 'ended_at' => $now, 'end_reason' => 'not_answered'])) {
                AccessAudit::log((int) $d->organization_id, null, 'delegation_expired', 'delegation', (int) $d->id, $this->label($d), [
                    'status' => ['old' => Delegation::PENDING, 'new' => Delegation::EXPIRED],
                    'reason' => ['old' => null, 'new' => 'not answered'],
                ]);
                Notifier::toDelegator($d, Notifier::name($d->to).' did not answer your delegation request in time. It has expired.', (int) $d->to_user_id);
                $done['unanswered']++;
            }
        }

        // One of the two people left the organization: it ends (their access already stopped)
        foreach (Delegation::whereIn('status', Delegation::OPEN)->get() as $d) {
            $active = DelegatedAccess::activeMembers((int) $d->organization_id, [(int) $d->from_user_id, (int) $d->to_user_id]);
            if (count($active) === 2) {
                continue;
            }
            $old = $d->status;
            if ($this->move($d, $old, ['status' => Delegation::ENDED, 'ended_at' => $now, 'end_reason' => 'member_left'])) {
                AccessAudit::log((int) $d->organization_id, null, 'delegation_ended', 'delegation', (int) $d->id, $this->label($d), [
                    'status' => ['old' => $old, 'new' => Delegation::ENDED],
                    'reason' => ['old' => null, 'new' => 'a member left'],
                ]);
                Revocation::refresh([(int) $d->to_user_id, (int) $d->from_user_id]);
                $done['ended']++;
            }
        }

        return $done;
    }

    /** Change the status only if it is still the old one (two sweeps never act twice) */
    private function move(Delegation $d, string $from, array $changes): bool
    {
        $changed = Delegation::whereKey($d->id)->where('status', $from)->update($changes + ['updated_at' => now()]) === 1;
        if ($changed) {
            $d->refresh();
        }

        return $changed;
    }

    // ── The permanent handover ─────────────────────────────────────────────────────────────────────────

    /** @return array{roles: list<string>, tasks: int, programs: list<string>, programs_kept: list<string>} */
    private function transfer(User $actor, Delegation $d): array
    {
        $organizationId = (int) $d->organization_id;
        $from = $d->from;
        $to = $d->to;
        $targets = $d->targetIds();
        $moved = ['roles' => [], 'tasks' => 0, 'programs' => [], 'programs_kept' => []];

        foreach ($d->roles as $item) {
            $source = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $from->id)
                ->where('access_role_id', $item->access_role_id)->lockForUpdate()->with(['targets', 'role'])->first();
            if (! $source) {
                continue; // checked by recheck(); kept for safety
            }
            $mine = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $to->id)
                ->where('access_role_id', $item->access_role_id)->lockForUpdate()->with('targets')->first();
            $label = Scope::label($organizationId, (string) $d->scope_type, $targets);

            if ($d->scope_type === 'organization') {
                if ($mine && $mine->scope_type !== 'organization') {
                    $mine->targets()->delete();
                    $mine->update(['scope_type' => 'organization', 'assigned_by' => $from->id]);
                } elseif (! $mine) {
                    AccessRoleAssignment::create(['organization_id' => $organizationId, 'user_id' => $to->id, 'access_role_id' => $item->access_role_id, 'scope_type' => 'organization', 'assigned_by' => $from->id]);
                }
                $source->targets()->delete();
                $source->delete();
            } else {
                $type = $d->scope_type === 'cohorts' ? 'cohort' : 'program';
                if (! $mine) {
                    $mine = AccessRoleAssignment::create(['organization_id' => $organizationId, 'user_id' => $to->id, 'access_role_id' => $item->access_role_id, 'scope_type' => $d->scope_type, 'assigned_by' => $from->id]);
                }
                if ($mine->scope_type === $d->scope_type) {
                    $have = $mine->targets()->where('target_type', $type)->pluck('target_id')->map(fn ($id) => (int) $id)->all();
                    foreach (array_diff($targets, $have) as $id) {
                        AccessAssignmentTarget::create(['assignment_id' => $mine->id, 'target_type' => $type, 'target_id' => $id]);
                    }
                    $mine->touch();
                }
                $source->targets()->where('target_type', $type)->whereIn('target_id', $targets)->delete();
                if ($source->targets()->count() === 0) {
                    $source->delete();
                } else {
                    $source->touch();
                }
            }
            $name = (string) ($item->role_name ?: $source->role?->name);
            $moved['roles'][] = $name;
            AccessAudit::log($organizationId, $actor, 'role_given', 'member', (int) $to->id, Notifier::name($to), [
                'role' => ['old' => null, 'new' => $name], 'scope' => ['old' => null, 'new' => $label], 'via' => ['old' => null, 'new' => 'handover #'.$d->id],
            ]);
            AccessAudit::log($organizationId, $actor, 'role_taken', 'member', (int) $from->id, Notifier::name($from), [
                'role' => ['old' => $name, 'new' => null], 'scope' => ['old' => $label, 'new' => null], 'via' => ['old' => null, 'new' => 'handover #'.$d->id],
            ]);
        }

        if ($d->include_approvals) {
            $chosen = $d->tasks->pluck('approval_request_id')->map(fn ($id) => (int) $id)->all();
            $ids = $chosen ?: $this->tasksInScope((int) $from->id, $organizationId, (string) $d->scope_type, $targets);
            $moved['tasks'] = ApprovalTasks::reassign($organizationId, (int) $from->id, (int) $to->id, $ids, $actor);
            if ($chosen) {
                DelegationTask::where('delegation_id', $d->id)->update(['moved_at' => now()]);
            }
        }

        if ($d->move_programs && $d->scope_type === 'programs') {
            Versions::bump((int) $to->id); // the recipient's new roles count for "can they edit it"
            AccessEngine::forgetMemo();
            foreach (Program::whereIn('id', $targets)->where('user_id', $from->id)->get() as $program) {
                if ($program->organizationId() !== $organizationId || ! AccessEngine::can($to, 'programs.edit', $program)) {
                    $moved['programs_kept'][] = (string) $program->program_title;
                    continue;
                }
                // The same steps as offboarding: the program and the money side of its applications follow the creator
                $program->user_id = $to->id;
                if (! $program->organization_id) {
                    $program->organization_id = $organizationId;
                }
                $program->save();
                ProgramApplication::where('program_id', $program->id)->where('program_owner_id', $from->id)->update(['program_owner_id' => $to->id]);
                $moved['programs'][] = (string) $program->program_title;
            }
        }

        return $moved;
    }

    // ── Checks ─────────────────────────────────────────────────────────────────────────────────────────

    private function recipient(User $from, int $organizationId, int $toId): User
    {
        $invalid = fn (string $message, string $code = 'invalid') => new AccessRefused($message, $code, 422, ['errors' => ['to_user_id' => [$message]]]);
        if ($toId === (int) $from->id) {
            throw $invalid('Choose someone else: you cannot delegate to yourself.', 'self_change');
        }
        $to = $toId ? User::find($toId) : null;
        $member = $to && OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $to->id)->exists();
        $ownerId = (int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
        if (! $to || (! $member && (int) $to->id !== $ownerId)) {
            throw new AccessRefused('Team member not found in your organization.', 'not_found', 404);
        }
        if ((int) $to->id === $ownerId) {
            throw $invalid('The organization owner already holds everything.', 'owner');
        }
        if (! DelegatedAccess::activeMembers($organizationId, [(int) $to->id])) {
            throw $invalid("This person's access has ended. Choose an active member.", 'member_ended');
        }
        // Phase 1: an Admin cannot change anything about a Super Admin
        Safeguards::assertCanTouch($from, $organizationId, (int) $to->id);

        return $to;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(array $input): array
    {
        $startsAt = ! empty($input['starts_at']) ? Carbon::parse($input['starts_at']) : now();
        if ($startsAt->lt(now()->startOfDay())) {
            throw new AccessRefused('The start cannot be in the past.', 'invalid', 422, ['errors' => ['starts_at' => ['The start cannot be in the past.']]]);
        }
        if ($startsAt->lt(now())) {
            $startsAt = now(); // today, or a moment ago: it starts now
        }
        if (empty($input['ends_at'])) {
            throw new AccessRefused('Choose when it ends.', 'invalid', 422, ['errors' => ['ends_at' => ['Choose when it ends.']]]);
        }
        $endsAt = Carbon::parse($input['ends_at']);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $input['ends_at'])) {
            $endsAt = $endsAt->endOfDay(); // a date: until the end of that day
        }
        if ($endsAt->lte($startsAt)) {
            throw new AccessRefused('The end must be after the start.', 'invalid', 422, ['errors' => ['ends_at' => ['The end must be after the start.']]]);
        }
        $max = (int) config('delegation_module.max_days', 365);
        if ($startsAt->copy()->addDays($max)->lt($endsAt)) {
            throw new AccessRefused("A temporary delegation lasts at most {$max} days. Use a permanent handover instead.", 'invalid', 422, ['errors' => ['ends_at' => ["At most {$max} days."]]]);
        }

        return [$startsAt, $endsAt];
    }

    /** @return array{0:string, 1:list<int>} */
    private function scope(int $organizationId, string $scopeType, array $input): array
    {
        if ($scopeType === 'programs') {
            $ids = array_values(array_unique(array_map('intval', (array) ($input['program_ids'] ?? []))));
            if (! $ids) {
                throw new AccessRefused('Choose at least one program.', 'invalid', 422, ['errors' => ['program_ids' => ['Choose at least one program.']]]);
            }
            Safeguards::assertProgramsOf($organizationId, $ids);

            return ['programs', $ids];
        }
        if ($scopeType === 'cohorts') {
            $ids = array_values(array_unique(array_map('intval', (array) ($input['cohort_ids'] ?? []))));
            if (! $ids) {
                throw new AccessRefused('Choose at least one cohort.', 'invalid', 422, ['errors' => ['cohort_ids' => ['Choose at least one cohort.']]]);
            }
            if (count(Scope::cohortsOf($organizationId, $ids)) !== count($ids)) {
                throw new AccessRefused('One of the cohorts was not found.', 'not_found', 422, ['errors' => ['cohort_ids' => ['One of the cohorts was not found.']]]);
            }

            return ['cohorts', $ids];
        }

        return ['organization', []];
    }

    /**
     * The delegator's own extra roles to pass on, each inside its scope. Super Admin is never delegated; system roles
     * (Admin) apply to the whole organization; a permanent handover keeps each role's kind of scope.
     *
     * @return list<AccessRoleAssignment>
     */
    private function roles(User $from, User $to, int $organizationId, string $kind, string $scopeType, array $targets, array $roleIds): array
    {
        $out = [];
        foreach (array_values(array_unique($roleIds)) as $roleId) {
            $assignment = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $from->id)
                ->where('access_role_id', $roleId)->with(['role', 'targets'])->first();
            if (! $assignment || ! $assignment->role || $assignment->role->trashed()) {
                throw new AccessRefused('You can only delegate roles you hold yourself.', 'not_held', 422, ['errors' => ['role_ids' => ['You can only delegate roles you hold yourself.']]]);
            }
            $role = $assignment->role;
            if ($role->is_system && $role->key === SystemRoles::SUPER_ADMIN) {
                throw new AccessRefused('Super Admin cannot be delegated. Give it on the Team page instead.', 'super_admin_protected', 403);
            }
            // Phase 10A: a switched-off role gives nothing, so it cannot be passed on either
            if (! $role->isActive()) {
                throw new AccessRefused($role->name.' is inactive. Ask an admin to activate it first.', 'role_inactive', 422, ['errors' => ['role_ids' => [$role->name.' is inactive.']]]);
            }
            if ($role->is_system && $scopeType !== 'organization') {
                throw new AccessRefused($role->name.' applies to the whole organization. Delegate it for the organization.', 'invalid', 422, ['errors' => ['scope_type' => ['System roles apply to the whole organization.']]]);
            }
            if (! Scope::covers($assignment, $scopeType, $targets)) {
                throw new AccessRefused('You can only delegate '.$role->name.' inside the programs or cohorts you hold it for.', 'outside_scope', 403, ['errors' => ['role_ids' => ['Outside the scope you hold.']]]);
            }
            if ($kind === Delegation::PERMANENT) {
                if ($assignment->scope_type !== $scopeType) {
                    throw new AccessRefused($assignment->scope_type === 'organization'
                        ? $role->name.' is held for the whole organization: hand it over for the organization.'
                        : 'Hand '.$role->name.' over for '.($assignment->scope_type === 'programs' ? 'programs' : 'cohorts').', as you hold it.', 'invalid', 422, ['errors' => ['scope_type' => ['Choose the scope you hold the role for.']]]);
                }
                $theirs = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $to->id)->where('access_role_id', $roleId)->first();
                if ($theirs && $theirs->scope_type !== 'organization' && $scopeType !== 'organization' && $theirs->scope_type !== $scopeType) {
                    throw new AccessRefused(Notifier::name($to).' holds '.$role->name.' for '.$theirs->scope_type.'. Hand it over for the same kind of scope.', 'scope_conflict', 422);
                }
            }
            $out[] = $assignment;
        }

        return $out;
    }

    /**
     * Approval tasks: a temporary delegation covers the delegator's tasks in its scope while it works (the resolver);
     * a permanent handover moves the chosen ones (null: all in its scope).
     *
     * @return list<int>|null
     */
    private function tasks(User $from, int $organizationId, string $kind, bool $include, string $scopeType, array $targets, $requested): ?array
    {
        if (! $include || $kind !== Delegation::PERMANENT || $requested === null || $requested === []) {
            return null;
        }
        $ids = array_values(array_unique(array_map('intval', (array) $requested)));
        $allowed = $this->tasksInScope((int) $from->id, $organizationId, $scopeType, $targets);
        if (array_diff($ids, $allowed)) {
            throw new AccessRefused('Choose approval tasks that are waiting for you, inside the scope.', 'invalid', 422, ['errors' => ['approval_request_ids' => ['Choose tasks that are waiting for you.']]]);
        }

        return $ids;
    }

    /** @return list<int> ids of the person's pending approval tasks inside the scope */
    public function tasksInScope(int $userId, int $organizationId, string $scopeType, array $targets): array
    {
        return array_values(array_map(fn ($t) => $t['id'], array_filter(ApprovalTasks::pendingOf($userId, $organizationId),
            fn ($t) => Scope::reachesProgram($scopeType, $targets, $t['program_id']))));
    }

    /** At acceptance: both people are still members and the delegator still holds every role there */
    private function recheck(Delegation $d): void
    {
        $organizationId = (int) $d->organization_id;
        if (count(DelegatedAccess::activeMembers($organizationId, [(int) $d->from_user_id, (int) $d->to_user_id])) !== 2) {
            throw new AccessRefused('One of you is no longer an active member.', 'member_ended', 422);
        }
        $missing = [];
        foreach ($d->roles as $item) {
            $assignment = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $d->from_user_id)
                ->where('access_role_id', $item->access_role_id)->with(['targets', 'role'])->first();
            if (! $assignment || ! Scope::covers($assignment, (string) $d->scope_type, $d->targetIds())) {
                $missing[] = (string) $item->role_name;
            } elseif ($assignment->role && ! $assignment->role->isActive()) {
                // Phase 10A: the role was switched off after the request was sent
                throw new AccessRefused($assignment->role->name.' is inactive. Ask an admin to activate it first.', 'role_inactive', 422);
            }
        }
        if ($missing) {
            throw new AccessRefused(Notifier::name($d->from).' no longer holds: '.implode(', ', $missing).'. Ask them to send a new request.', 'no_longer_held', 422, ['missing' => $missing]);
        }
    }

    private function assertRecipient(User $actor, Delegation $d): void
    {
        if ((int) $actor->id !== (int) $d->to_user_id) {
            throw new AccessRefused('Only the person it was sent to can answer it.', 'not_recipient', 403);
        }
    }

    private function assertPending(Delegation $d): void
    {
        if ($d->status !== Delegation::PENDING) {
            throw new AccessRefused('This request was already answered or withdrawn.', 'not_pending', 422);
        }
    }

    private function label(Delegation $d): string
    {
        $d->loadMissing(['from', 'to']);

        return ($d->isTemporary() ? 'Delegation' : 'Handover').': '.Notifier::name($d->from).' → '.Notifier::name($d->to);
    }
}
