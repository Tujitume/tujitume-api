<?php

namespace App\Modules\Access\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ApplicationScore;
use App\Models\Programs\Rounds\ReviewerApplicationAssignment;
use App\Models\ReviewerOrder;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Models\OrganizationMemberProfile;
use App\Modules\Access\Revocation;
use App\Modules\Access\Safeguards;
use App\Service\Organization\TeamMemberNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Offboarding (Q-12): the membership ends and every sign-in is cut, but the account stays with its history. Before
 * that, the person's open work moves to someone who can carry it on:
 *   - programs they created (and the money side of those programs' applications) move to the receiver;
 *   - events they created and suppliers they added move to the receiver;
 *   - applications given to them to review that they have not scored go back to "waiting for a Business Coach";
 *     scored ones stay (their scores are history);
 *   - their extra roles are taken.
 * One transaction; the last Super Admin cannot be offboarded; audited with what moved.
 */
class OffboardingService
{
    /** What would move, so the person doing it can see it first */
    public function preview(int $organizationId, User $member): array
    {
        $membership = $this->membership($organizationId, $member);
        $programs = $this->programs($organizationId, $member);

        return [
            'member_id' => (int) $member->id,
            'status' => $membership->status,
            'needs_receiver' => $programs->isNotEmpty() || $this->eventCount($member) > 0 || $this->supplierCount($organizationId, $member) > 0,
            'programs' => $programs->map(fn (Program $p) => ['id' => (int) $p->id, 'title' => $p->program_title])->values()->all(),
            'events' => $this->eventCount($member),
            'suppliers' => $this->supplierCount($organizationId, $member),
            'open_reviews' => $this->openReviews($member)->count(),
            'extra_roles' => AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $member->id)
                ->with('role')->get()->map(fn ($a) => $a->role?->name)->filter()->values()->all(),
        ];
    }

    /** @return array what moved (also kept in the audit entry) */
    public function offboard(User $actor, int $organizationId, User $member, ?User $receiver, ?string $reason): array
    {
        $membership = $this->membership($organizationId, $member);
        Safeguards::assertCanTouch($actor, $organizationId, (int) $member->id);
        $preview = $this->preview($organizationId, $member);

        if ($preview['needs_receiver']) {
            if (! $receiver) {
                throw new AccessRefused('Choose who takes over their programs, events and suppliers.', 'invalid', 422, ['errors' => ['receiver_id' => ['Choose who takes over their work.']]]);
            }
            $this->assertReceiver($organizationId, $member, $receiver);
        } elseif ($receiver) {
            $this->assertReceiver($organizationId, $member, $receiver);
        }

        $moved = DB::transaction(function () use ($actor, $organizationId, $member, $receiver, $reason, $membership) {
            // Counted inside the locked transaction, so two people cannot offboard the last two Super Admins at once
            Safeguards::assertNotLastSuperAdmin($organizationId, (int) $member->id);

            $moved = ['programs' => [], 'events' => 0, 'suppliers' => 0, 'reviews_released' => 0, 'roles_taken' => []];

            if ($receiver) {
                foreach ($this->programs($organizationId, $member) as $program) {
                    $program->user_id = $receiver->id;
                    if (! $program->organization_id) {
                        $program->organization_id = $organizationId; // the program stays with the organization, whoever created it
                    }
                    $program->save();
                    ProgramApplication::where('program_id', $program->id)->where('program_owner_id', $member->id)
                        ->update(['program_owner_id' => $receiver->id]);
                    $moved['programs'][] = $program->program_title;
                }
                $moved['events'] = DB::table('events')->where('user_id', $member->id)->update(['user_id' => $receiver->id]);
                $moved['suppliers'] = $this->suppliers($organizationId, $member)->update(['added_by' => $receiver->id]);
            }

            $moved['reviews_released'] = $this->releaseReviews($member);

            $assignments = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $member->id)->with('role')->get();
            foreach ($assignments as $assignment) {
                $moved['roles_taken'][] = $assignment->role?->name;
                $assignment->targets()->delete();
                $assignment->delete();
            }

            $statusBefore = (string) $membership->status;
            $membership->update([
                'status' => 'revoked',
                'revoked_at' => now(),
                'invitation_token_hash' => null,
                'invitation_expires_at' => null,
            ]);
            OrganizationMemberProfile::updateOrCreate(
                ['organization_id' => $organizationId, 'user_id' => $member->id],
                [
                    'offboarded_at' => now(),
                    'offboarded_by' => $actor->id,
                    'offboard_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                    'work_transferred_to' => $receiver?->id,
                ],
            );

            AccessAudit::log($organizationId, $actor, 'offboarded', 'member', (int) $member->id, $this->name($member), [
                'status' => ['old' => $statusBefore, 'new' => 'offboarded'],
                'reason' => ['old' => null, 'new' => $reason !== null && trim($reason) !== '' ? trim($reason) : null],
                'work_moved_to' => ['old' => null, 'new' => $receiver ? $this->name($receiver) : null],
                'programs' => ['old' => null, 'new' => implode(', ', $moved['programs']) ?: null],
                'events' => ['old' => null, 'new' => $moved['events']],
                'suppliers' => ['old' => null, 'new' => $moved['suppliers']],
                'reviews_released' => ['old' => null, 'new' => $moved['reviews_released']],
                'roles_taken' => ['old' => implode(', ', array_filter($moved['roles_taken'])) ?: null, 'new' => null],
            ]);

            return $moved;
        });

        // After the commit: every sign-in ends and the open browser signs out; the receiver's lists change
        Revocation::end($member);
        if ($receiver) {
            Revocation::refresh((int) $receiver->id);
        }
        TeamMemberNotifier::notify($member, $actor, 'revoked', $membership->role?->name ?? 'Team member');

        return $moved;
    }

    private function membership(int $organizationId, User $member): OrganizationUserRole
    {
        $membership = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $member->id)->with('role')->first();
        if (! $membership || (int) $member->organization_id !== $organizationId) {
            throw new AccessRefused('Team member not found in your organization.', 'not_found', 404);
        }
        $profile = OrganizationMemberProfile::where('organization_id', $organizationId)->where('user_id', $member->id)->first();
        if ($profile?->offboarded_at && $membership->status === 'revoked') {
            throw new AccessRefused('This person was already offboarded.', 'already_offboarded', 422);
        }

        return $membership;
    }

    /** The receiver: an active member (or the owner), not the person leaving, who can edit programs */
    private function assertReceiver(int $organizationId, User $member, User $receiver): void
    {
        if ((int) $receiver->id === (int) $member->id) {
            throw new AccessRefused('Choose someone else to take over their work.', 'invalid', 422, ['errors' => ['receiver_id' => ['Choose someone else.']]]);
        }
        $ownerId = (int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
        $active = (int) $receiver->id === $ownerId || OrganizationUserRole::where('organization_id', $organizationId)
            ->where('user_id', $receiver->id)->where('status', 'active')->exists();
        if (! $active || ((int) $receiver->organization_id !== $organizationId && (int) $receiver->id !== $ownerId)) {
            throw new AccessRefused('The person taking over must be an active member of your organization.', 'invalid', 422, ['errors' => ['receiver_id' => ['Choose an active member of your organization.']]]);
        }
        if (! AccessEngine::can($receiver, 'programs.edit')) {
            throw new AccessRefused('The person taking over must be able to edit programs.', 'invalid', 422, ['errors' => ['receiver_id' => ['Choose someone who can edit programs.']]]);
        }
    }

    /** @return Collection<int, Program> programs of this organization the person created */
    private function programs(int $organizationId, User $member): Collection
    {
        return Program::where('user_id', $member->id)->orderBy('id')->get()
            ->filter(fn (Program $p) => $p->organizationId() === $organizationId)->values();
    }

    private function eventCount(User $member): int
    {
        return DB::table('events')->where('user_id', $member->id)->count();
    }

    private function suppliers(int $organizationId, User $member)
    {
        $query = DB::table('supplier_directories')->where('added_by', $member->id);
        if (Schema::hasColumn('supplier_directories', 'organization_id')) {
            $query->where(fn ($q) => $q->where('organization_id', $organizationId)->orWhereNull('organization_id'));
        }

        return $query;
    }

    private function supplierCount(int $organizationId, User $member): int
    {
        return $this->suppliers($organizationId, $member)->count();
    }

    /** Applications given to them to review, not scored yet */
    private function openReviews(User $member): Collection
    {
        return ReviewerApplicationAssignment::where('reviewer_id', $member->id)
            ->whereNotIn('status', ['completed', 'scored', 'unassigned'])->get()
            ->reject(fn ($a) => ApplicationScore::where('round_id', $a->round_id)->where('application_id', $a->application_id)
                ->where('reviewer_id', $member->id)->exists())
            ->values();
    }

    /** The same steps as taking an application back from a Business Coach (RoundReviewerController), for each one */
    private function releaseReviews(User $member): int
    {
        $open = $this->openReviews($member);
        $rounds = [];
        foreach ($open as $assignment) {
            $assignment->delete();
            $application = ProgramApplication::find($assignment->application_id);
            if ($application && ! ReviewerApplicationAssignment::where('round_id', $assignment->round_id)->where('application_id', $application->id)->exists()) {
                if (in_array($application->round_status, ['assigned', 'under_review'], true)) {
                    $application->round_status = 'submitted';
                }
                if ((int) $application->assigned_reviewer_id === (int) $member->id) {
                    $application->assigned_reviewer_id = null;
                }
                $application->save();
            }
            $rounds[$assignment->round_id] = true;
        }
        ProgramApplication::where('assigned_reviewer_id', $member->id)
            ->whereNotIn('id', ApplicationScore::where('reviewer_id', $member->id)->select('application_id'))
            ->update(['assigned_reviewer_id' => null]);
        foreach (array_keys($rounds) as $roundId) {
            ReviewerOrder::where('round_id', $roundId)->where('order_type', 'round_review')->get()->each->refreshRoundReviewFee();
        }

        return $open->count();
    }

    private function name(User $user): string
    {
        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
