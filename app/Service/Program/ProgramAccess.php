<?php

namespace App\Service\Program;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\MilestoneVerification;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\ReviewerApplicationAssignment;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Anchors;
use App\Modules\Access\Features;
use App\Modules\Access\SystemRoles;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * One place that answers "may this person open this program record?".
 *
 * Emailed and in-app links open records by id, so anyone holding (or guessing) a link
 * reaches the endpoint. Each endpoint calls an authorize*() method here; when the
 * answer is no it throws, and the exception handler turns that into the standard
 * 403 {success:false, code:"forbidden", message} the app shows as "You don't have access".
 */
class ProgramAccess
{
    public const DENIED = "You don't have access to this. It may belong to a different account.";

    // ── Questions ────────────────────────────────────────────────────────────

    /** Roles whose holders work on the organization's programs (reviewers have their own endpoints). */
    private const PROGRAM_TEAM_ROLES = ['super_admin', 'super-admin', 'admin', 'editor', 'viewer'];

    /**
     * Is the signed-in user the program's owner, or a program-team member of the owner's organization?
     * Used by the owner-only endpoints so a Viewer can open the organization's data. What each role may
     * change is decided by ProgramMiddleware (Viewer: read only, Editor: no deleting), not here.
     */
    public static function owns(?Program $program): bool
    {
        $user = auth()->user();
        if (!$user || !$program) return false;
        // Access engine on for the program's organization (A2): on the team = a program permission reaching this program
        if (self::engineFor($program)) return AccessEngine::onTeamOf($user, $program);
        if ((int) $user->id === (int) $program->user_id) return true;
        if ((int) $user->user_type_id !== 4 || !$user->organization_id) return false;

        // ISSUE-38: the program belongs to its organization; the organization's owner and its program team may act on
        // it, whoever on the team created it (it used to be only programs created by the organization's owner)
        $orgId = $program->organizationId();
        $userOrg = $user->organization_id ?: \App\Models\Organizations\Organization::where('owner_user_id', $user->id)->value('id');
        if (! $orgId || (int) $userOrg !== (int) $orgId) return false;
        if ((int) \App\Models\Organizations\Organization::whereKey($orgId)->value('owner_user_id') === (int) $user->id) return true;

        $user->loadMissing('organizationRole.role');
        return in_array($user->organizationRole?->role?->name, self::PROGRAM_TEAM_ROLES, true);
    }

    /** The program owner's organisation (owner, creator and every team member). */
    public function ownsProgram(?User $user, Program $program): bool
    {
        if (!$user) return false;
        if (self::engineFor($program)) return AccessEngine::onTeamOf($user, $program);
        if ((int) $user->id === (int) $program->user_id) return true;

        // The program's organization (ISSUE-38: by the program, not only by who created it). Only its team counts: an
        // account that is merely linked to the organization (an external Business Coach) is not part of it (S-25).
        $orgId = $program->organizationId();
        if ($orgId && $user->organization_id && (int) $user->organization_id === (int) $orgId) {
            return self::isTeamMember($user, (int) $orgId);
        }

        return $user->organization_id
            && (int) $user->organizationOwnerId() === (int) $program->user_id
            && self::isTeamMember($user, (int) $user->organization_id);
    }

    /**
     * Is the person on the organization's team: its owner, or a member whose membership has not ended (the same people
     * OrganizationPermission lets through)? External Business Coaches are linked to the organization by organization_id
     * only, without a membership, so they are not.
     */
    public static function isTeamMember(User $user, int $organizationId): bool
    {
        if ((int) Organization::whereKey($organizationId)->value('owner_user_id') === (int) $user->id) {
            return true;
        }

        return OrganizationUserRole::query()
            ->where('organization_id', $organizationId)
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['revoked', 'declined'])
            ->exists();
    }

    /** The business that applied (the applicant and their organisation's team). */
    public function isApplicant(?User $user, ProgramApplication $application): bool
    {
        if (!$user) return false;
        if ((int) $user->id === (int) $application->user_id) return true;

        $applicant = $application->user;
        return $applicant && $user->organization_id
            && (int) $user->organization_id === (int) $applicant->organization_id;
    }

    /** A reviewer assigned to any round of the application's program. */
    public function isReviewer(?User $user, ProgramApplication $application): bool
    {
        if (!$user) return false;
        // Access engine on (Q-14 b): only an accepted Business Coach the application was given to
        if (self::engineFor($application->program)) return Anchors::isAssigned($application, $user);
        if ($application->assigned_reviewer_id && (int) $application->assigned_reviewer_id === (int) $user->id) return true;

        if (ReviewerApplicationAssignment::where('application_id', $application->id)->where('reviewer_id', $user->id)->exists()) {
            return true;
        }

        return RoundReviewer::where('user_id', $user->id)
            ->whereIn('round_id', ProgramRound::where('program_id', $application->program_id)->select('id'))
            ->exists();
    }

    /** A PM auditor asked to audit one of the application's milestones. */
    public function isAuditor(?User $user, ProgramApplication $application): bool
    {
        if (!$user) return false;

        return MilestoneVerification::where('auditor_id', $user->id)
            ->whereHas('milestone', fn ($q) => $q->where('app_id', $application->id))
            ->exists();
    }

    public function canViewApplication(?User $user, ProgramApplication $application): bool
    {
        $program = $application->program;

        return $this->isApplicant($user, $application)
            || ($user && $application->program_owner_id && (int) $application->program_owner_id === (int) $user->id)
            || ($program && $this->ownsProgram($user, $program))
            || $this->isReviewer($user, $application)
            || $this->isAuditor($user, $application)
            || $this->reachesThroughCohort($user, $application);
    }

    /**
     * Cohort Management (Phase 3, engine on): staff given a role for a cohort open the deal room workspace of that
     * cohort's members, when the current route's permission reaches the application through the cohort. Nothing
     * else of the program opens for them.
     */
    private function reachesThroughCohort(?User $user, ProgramApplication $application): bool
    {
        if (! $user || ! $application->program || ! self::engineFor($application->program) || ! app()->bound('request')) {
            return false;
        }
        $entry = \App\Modules\Access\RouteMap::entryFor(request());

        return $entry !== null && ! \App\Modules\Access\RouteMap::isCategory($entry)
            && AccessEngine::reachesThroughCohort($user, $entry, $application);
    }

    // ── Guards (throw → 403) ─────────────────────────────────────────────────

    public function authorizeProgramOwner(?User $user, Program $program): void
    {
        $this->allow($this->ownsProgram($user, $program));
    }

    public function authorizeApplication(?User $user, ProgramApplication $application): void
    {
        $this->allow($this->canViewApplication($user, $application));
    }

    /** Round data is for the program's own team and the reviewers assigned to its rounds. */
    public function authorizeRound(?User $user, ProgramRound $round): void
    {
        $program = $round->program;

        if (self::engineFor($program)) {
            // Q-14 b: the program's team, or a Business Coach who accepted this round
            $this->allow($user && (AccessEngine::onTeamOf($user, $program) || Anchors::isAssigned($round, $user)));

            return;
        }

        $this->allow(
            ($program && $this->ownsProgram($user, $program))
            || ($user && RoundReviewer::where('round_id', $round->id)->where('user_id', $user->id)->exists())
        );
    }

    /** A milestone's records (budget, disbursements, verifications) follow its application. */
    public function authorizeMilestone(?User $user, ProgramMilestone $milestone): void
    {
        $application = $milestone->application;

        $this->allow($application && $this->canViewApplication($user, $application));
    }

    /** Everything about a program's applicants: the program's own team and its reviewers. */
    public function authorizeProgramStaff(?User $user, Program $program): void
    {
        if (self::engineFor($program)) {
            // Q-14 b: the program's team, or a Business Coach who accepted one of its rounds
            $this->allow($user && (AccessEngine::onTeamOf($user, $program) || Anchors::isAssigned($program, $user)));

            return;
        }

        $this->allow(
            $this->ownsProgram($user, $program)
            || ($user && RoundReviewer::where('user_id', $user->id)
                ->whereIn('round_id', ProgramRound::where('program_id', $program->id)->select('id'))
                ->exists())
        );
    }

    /**
     * The "program creator only" checks (Q-08 b): the person who created the program; with the access engine on for
     * its organization, also the organization's owner, Super Admins and Admins. Editors and custom roles stay creator
     * only until the approval engine takes these decisions over (Phase 2).
     */
    public static function actsAsCreator(User|int|null $user, ?Program $program): bool
    {
        if (! $program || ! $user) {
            return false;
        }
        $id = $user instanceof User ? (int) $user->id : (int) $user;
        if ($id && $id === (int) $program->user_id) {
            return true;
        }

        return self::engineFor($program) && self::leadsOrganizationOf($user instanceof User ? $user : User::find($id), $program);
    }

    /** The same for checks on an application's program_owner_id (the program's creator, saved on the application) */
    public static function actsAsProgramOwner(User|int|null $user, ?ProgramApplication $application): bool
    {
        if (! $application || ! $user) {
            return false;
        }
        $id = $user instanceof User ? (int) $user->id : (int) $user;
        if ($id && $application->program_owner_id !== null && $id === (int) $application->program_owner_id) {
            return true;
        }
        $program = $application->program;

        return self::engineFor($program) && self::leadsOrganizationOf($user instanceof User ? $user : User::find($id), $program);
    }

    /** The owner, a Super Admin or an Admin of the program's organization (the engine decides) */
    private static function leadsOrganizationOf(?User $user, Program $program): bool
    {
        if (! $user || ! AccessEngine::sameOrganization($user, $program)) {
            return false;
        }
        $held = AccessEngine::entitlements($user);

        return ($held['__owner'] ?? false)
            || isset($held['__roles'][SystemRoles::SUPER_ADMIN])
            || isset($held['__roles'][SystemRoles::ADMIN]);
    }

    /**
     * Is the access engine on for the program's organization? Then it decides for everyone acting on the program: its
     * team (by their roles and scopes) and its Business Coaches, external ones included (by the work given to them).
     */
    public static function engineFor(?Program $program): bool
    {
        return $program !== null && Features::platformOn() && Features::on($program->organizationId());
    }

    private function allow(bool $ok): void
    {
        if (!$ok) throw new AuthorizationException(self::DENIED);
    }
}
