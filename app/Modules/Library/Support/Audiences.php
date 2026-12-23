<?php

namespace App\Modules\Library\Support;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Features;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\SystemRoles;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryItem;
use App\Service\Organization\OrganizationPermission;
use Illuminate\Support\Facades\DB;

/**
 * Who an audience reaches, computed at read time from the live records (memberships, cohorts, applications, coach
 * invitations, trainers, roles): someone who leaves a cohort or loses a role stops matching at once.
 *
 *   organization  the owner and active team members (staff)
 *   cohort        current members of the cohort
 *   participants  accepted participants of the program (or of every program of the organization)
 *   coaches       Business Coaches who accepted a round of the program (or of every program)
 *   trainers      the organization's active trainers (Trainers module), else its linked service providers
 *   role          active members holding the access role (base or extra role)
 *   user          that person
 */
final class Audiences
{
    /** Application statuses that make someone a participant of the program */
    public const ACCEPTED = ['approved', 'awarded', 'in_monitoring', 'completed'];

    /** The order a person's match is reported in (analytics: how they reached the item) */
    private const PRIORITY = [LibraryAudience::USER, LibraryAudience::COHORT, LibraryAudience::ROLE, LibraryAudience::ORGANIZATION,
        LibraryAudience::PARTICIPANTS, LibraryAudience::COACHES, LibraryAudience::TRAINERS];

    /** Nothing is kept between calls (answers are always read now); kept for callers that reset state between jobs */
    public static function forget(): void
    {
    }

    // ── Organization facts ─────────────────────────────────────────────────────────────────────────────

    /** @return list<int> the organization's programs (its own, and older ones made by its team without an organization id) */
    public static function programIdsOf(int $organizationId): array
    {
        $team = User::where('organization_id', $organizationId)->pluck('id')
            ->push(Organization::whereKey($organizationId)->value('owner_user_id'))->filter()->unique()->values();

        return Program::query()->where(fn ($q) => $q->where('organization_id', $organizationId)
            ->orWhere(fn ($n) => $n->whereNull('organization_id')->whereIn('user_id', $team)))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public static function programBelongs(int $organizationId, int $programId): bool
    {
        return in_array($programId, self::programIdsOf($organizationId), true);
    }

    /** @return list<int> the owner and active members */
    public static function staffIds(int $organizationId): array
    {
        $owner = (int) Organization::whereKey($organizationId)->value('owner_user_id');
        $members = DB::table('organization_user_roles')->where('organization_id', $organizationId)->where('status', 'active')
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_filter(array_merge([$owner], $members))));
    }

    /** The person is on the organization's team now (owner or an active member) */
    public static function isStaff(User $user, int $organizationId): bool
    {
        if (Features::organizationOf($user) !== $organizationId) {
            return false;
        }
        $base = AccessEngine::baseRole($user);
        if ($base === OrganizationPermission::OWNER) {
            return true;
        }

        return $base !== null && $base !== OrganizationPermission::NONE
            && DB::table('organization_user_roles')->where('organization_id', $organizationId)->where('user_id', $user->id)->where('status', 'active')->exists();
    }

    /** @return list<int> the access role ids the person holds in their organization (the owner counts as Super Admin) */
    public static function roleIdsOf(User $user, int $organizationId): array
    {
        if (! self::isStaff($user, $organizationId)) {
            return [];
        }
        $roles = AccessEngine::entitlements($user)['__roles'] ?? [];
        if (AccessEngine::isOwner($user)) {
            $roles[SystemRoles::SUPER_ADMIN] = true;
        }
        $systemKeys = [];
        $custom = [];
        foreach (array_keys($roles) as $key) {
            if (str_starts_with((string) $key, 'custom:')) {
                $custom[] = (int) substr((string) $key, 7);
            } else {
                $systemKeys[] = (string) $key;
            }
        }
        $system = $systemKeys ? AccessRole::whereNull('organization_id')->whereIn('key', $systemKeys)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];

        return array_values(array_unique(array_merge($system, $custom)));
    }

    /** @return list<int> program ids where the person is an accepted participant */
    public static function participantProgramIds(int $userId): array
    {
        return DB::table('program_applications')->where('user_id', $userId)->whereIn('status', self::ACCEPTED)
            ->pluck('program_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return list<int> program ids where the person is a Business Coach who accepted a round */
    public static function coachProgramIds(int $userId): array
    {
        return DB::table('round_reviewers as rr')->join('program_rounds as r', 'r.id', '=', 'rr.round_id')
            ->where('rr.user_id', $userId)->where('rr.acceptance_status', 'accepted')
            ->pluck('r.program_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public static function trainersReady(): bool
    {
        return class_exists(\App\Modules\Trainers\Support\TrainerDirectory::class) && \App\Modules\Trainers\Support\TrainerDirectory::ready();
    }

    public static function isTrainer(int $userId, int $organizationId): bool
    {
        if (self::trainersReady()) {
            return \App\Modules\Trainers\Support\TrainerDirectory::isTrainer($userId, $organizationId);
        }

        return DB::table('organization_providers')->where('organization_id', $organizationId)->where('user_id', $userId)->exists();
    }

    /** @return list<int> */
    public static function trainerIds(int $organizationId): array
    {
        if (self::trainersReady()) {
            return \App\Modules\Trainers\Support\TrainerDirectory::trainersOf($organizationId)->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        }

        return DB::table('organization_providers')->where('organization_id', $organizationId)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> active members holding the role in the organization */
    public static function roleHolderIds(int $organizationId, int $roleId): array
    {
        $role = AccessRole::find($roleId);
        if (! $role || ($role->organization_id !== null && (int) $role->organization_id !== $organizationId)) {
            return [];
        }
        $active = DB::table('organization_user_roles')->where('organization_id', $organizationId)->where('status', 'active');
        $ids = AccessRoleAssignment::where('organization_id', $organizationId)->where('access_role_id', $roleId)
            ->whereIn('user_id', (clone $active)->select('user_id'))->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        if ($role->organization_id === null) {
            // A system role is also a base role: the members whose team role is it
            $names = DB::table('roles')->pluck('name', 'id');
            foreach ((clone $active)->get(['user_id', 'role_id']) as $row) {
                if (SystemRoles::forMembershipRole($names[$row->role_id] ?? null) === $role->key) {
                    $ids[] = (int) $row->user_id;
                }
            }
            if ($role->key === SystemRoles::SUPER_ADMIN) {
                $ids[] = (int) Organization::whereKey($organizationId)->value('owner_user_id');
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Someone the organization may share with by name: staff, an applicant or participant of its programs, a coach of
     * its rounds, a trainer or linked provider, a cohort member.
     */
    public static function knownTo(int $organizationId, int $userId): bool
    {
        if (in_array($userId, self::staffIds($organizationId), true)) {
            return true;
        }
        $programs = self::programIdsOf($organizationId);
        if ($programs && DB::table('program_applications')->where('user_id', $userId)->whereIn('program_id', $programs)->where('status', '!=', 'draft')->exists()) {
            return true;
        }
        if ($programs && array_intersect(self::coachProgramIds($userId), $programs)) {
            return true;
        }
        if (DB::table('round_reviewers as rr')->join('program_rounds as r', 'r.id', '=', 'rr.round_id')->where('rr.user_id', $userId)->whereIn('r.program_id', $programs ?: [0])->exists()) {
            return true;
        }
        if (self::isTrainer($userId, $organizationId) || DB::table('organization_providers')->where('organization_id', $organizationId)->where('user_id', $userId)->exists()) {
            return true;
        }

        return CohortDirectory::cohortIdsOf($userId, $organizationId) !== [];
    }

    // ── Matching ───────────────────────────────────────────────────────────────────────────────────────

    /** Does this one audience reach the person now? */
    public static function reaches(LibraryAudience $audience, User $user): bool
    {
        $uid = (int) $user->id;
        $org = (int) $audience->organization_id;
        $target = $audience->target_id ? (int) $audience->target_id : null;

        switch ($audience->type) {
            case LibraryAudience::USER:
                return $target === $uid;
            case LibraryAudience::ORGANIZATION:
                return self::isStaff($user, $org);
            case LibraryAudience::COHORT:
                return $target !== null && CohortDirectory::isMember($target, $uid);
            case LibraryAudience::ROLE:
                return $target !== null && in_array($target, self::roleIdsOf($user, $org), true);
            case LibraryAudience::PARTICIPANTS:
                $mine = self::participantProgramIds($uid);

                return $target !== null ? in_array($target, $mine, true) : (bool) array_intersect($mine, self::programIdsOf($org));
            case LibraryAudience::COACHES:
                $mine = self::coachProgramIds($uid);

                return $target !== null ? in_array($target, $mine, true) : (bool) array_intersect($mine, self::programIdsOf($org));
            case LibraryAudience::TRAINERS:
                return self::isTrainer($uid, $org);
        }

        return false;
    }

    /**
     * How the person reaches the item now (the audience type, for analytics), or null. A person whose access was revoked
     * (an exclude row) never reaches it.
     */
    public static function match(LibraryItem $item, User $user): ?string
    {
        $audiences = $item->relationLoaded('audiences') ? $item->audiences : $item->audiences()->get();
        if ($audiences->contains(fn (LibraryAudience $a) => $a->isExclude() && (int) $a->target_id === (int) $user->id)) {
            return null;
        }
        $include = $audiences->reject(fn (LibraryAudience $a) => $a->isExclude())
            ->sortBy(fn (LibraryAudience $a) => array_search($a->type, self::PRIORITY, true));
        foreach ($include as $audience) {
            if (self::reaches($audience, $user)) {
                return $audience->type;
            }
        }

        return null;
    }

    /**
     * Ids of the items shared with the person (any status: the caller keeps the live ones of organizations where the
     * module is on). One query over the audiences, from the person's current cohorts, programs, roles and team.
     *
     * @return list<int>
     */
    public static function itemIdsFor(User $user): array
    {
        $uid = (int) $user->id;
        $staffOrg = Features::organizationOf($user);
        $staffOrg = $staffOrg && self::isStaff($user, $staffOrg) ? $staffOrg : null;
        $roleIds = $staffOrg ? self::roleIdsOf($user, $staffOrg) : [];
        $cohortIds = CohortDirectory::cohortIdsOf($uid);
        $participant = self::withOrganizations(self::participantProgramIds($uid));
        $coach = self::withOrganizations(self::coachProgramIds($uid));
        $trainerOrgs = array_values(array_filter(
            LibraryAudience::where('type', LibraryAudience::TRAINERS)->where('effect', 'include')->distinct()->pluck('organization_id')->map(fn ($id) => (int) $id)->all(),
            fn (int $org) => self::isTrainer($uid, $org)
        ));

        $ids = LibraryAudience::query()->where('effect', 'include')->where(function ($w) use ($uid, $staffOrg, $roleIds, $cohortIds, $participant, $coach, $trainerOrgs) {
            $w->where(fn ($x) => $x->where('type', LibraryAudience::USER)->where('target_id', $uid));
            if ($staffOrg) {
                $w->orWhere(fn ($x) => $x->where('type', LibraryAudience::ORGANIZATION)->where('organization_id', $staffOrg));
                if ($roleIds) {
                    $w->orWhere(fn ($x) => $x->where('type', LibraryAudience::ROLE)->where('organization_id', $staffOrg)->whereIn('target_id', $roleIds));
                }
            }
            if ($cohortIds) {
                $w->orWhere(fn ($x) => $x->where('type', LibraryAudience::COHORT)->whereIn('target_id', $cohortIds));
            }
            foreach ([LibraryAudience::PARTICIPANTS => $participant, LibraryAudience::COACHES => $coach] as $type => $programs) {
                if ($programs) {
                    $w->orWhere(fn ($x) => $x->where('type', $type)->where(fn ($y) => $y->whereIn('target_id', array_keys($programs))
                        ->orWhere(fn ($z) => $z->whereNull('target_id')->whereIn('organization_id', array_values(array_unique($programs))))));
                }
            }
            if ($trainerOrgs) {
                $w->orWhere(fn ($x) => $x->where('type', LibraryAudience::TRAINERS)->whereIn('organization_id', $trainerOrgs));
            }
        })->distinct()->pluck('library_item_id')->map(fn ($id) => (int) $id)->all();

        if (! $ids) {
            return [];
        }
        $excluded = LibraryAudience::where('effect', 'exclude')->where('type', LibraryAudience::USER)->where('target_id', $uid)
            ->whereIn('library_item_id', $ids)->pluck('library_item_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_diff(array_unique($ids), $excluded));
    }

    /** @return array<int,int> program id => its organization id */
    private static function withOrganizations(array $programIds): array
    {
        if (! $programIds) {
            return [];
        }
        $out = [];
        foreach (Program::whereIn('id', $programIds)->get() as $program) {
            $org = $program->organizationId();
            if ($org) {
                $out[(int) $program->id] = (int) $org;
            }
        }

        return $out;
    }

    // ── Reach (who an audience or item reaches: notices, analytics) ────────────────────────────────────

    /** @return list<int> */
    public static function members(LibraryAudience $audience): array
    {
        $org = (int) $audience->organization_id;
        $target = $audience->target_id ? (int) $audience->target_id : null;
        $programs = $target !== null ? [$target] : self::programIdsOf($org);

        switch ($audience->type) {
            case LibraryAudience::USER:
                return $target ? [$target] : [];
            case LibraryAudience::ORGANIZATION:
                return self::staffIds($org);
            case LibraryAudience::COHORT:
                return $target ? CohortDirectory::memberUserIds($target) : [];
            case LibraryAudience::ROLE:
                return $target ? self::roleHolderIds($org, $target) : [];
            case LibraryAudience::PARTICIPANTS:
                return $programs ? DB::table('program_applications')->whereIn('program_id', $programs)->whereIn('status', self::ACCEPTED)
                    ->whereNotNull('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all() : [];
            case LibraryAudience::COACHES:
                return $programs ? DB::table('round_reviewers as rr')->join('program_rounds as r', 'r.id', '=', 'rr.round_id')
                    ->whereIn('r.program_id', $programs)->where('rr.acceptance_status', 'accepted')
                    ->pluck('rr.user_id')->map(fn ($id) => (int) $id)->unique()->values()->all() : [];
            case LibraryAudience::TRAINERS:
                return self::trainerIds($org);
        }

        return [];
    }

    /** @return list<int> everyone the item reaches now (its include audiences, without the people revoked) */
    public static function reach(LibraryItem $item): array
    {
        $audiences = $item->audiences()->get();
        $ids = [];
        foreach ($audiences->reject(fn (LibraryAudience $a) => $a->isExclude()) as $audience) {
            $ids = array_merge($ids, self::members($audience));
        }
        $excluded = $audiences->filter(fn (LibraryAudience $a) => $a->isExclude())->pluck('target_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_diff(array_unique($ids), $excluded));
    }
}
