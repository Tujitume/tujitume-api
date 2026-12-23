<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationAuditLog;
use App\Service\Misc\ErrorLogService;
use App\Service\Organization\OrganizationAudit;
use Illuminate\Support\Str;

/**
 * Named audit entries for the access engine (A6), in the organization's audit log with old and new values: roles
 * created, changed and deleted; roles given and taken; units (departments, divisions, offices) and member profiles; offboarding; ownership
 * transfer; the feature switch; refused role and money attempts. Recording never fails the request, and never stores
 * secrets (codes, tokens, passwords).
 */
final class AccessAudit
{
    public const ACTIONS = [
        'role_created', 'role_updated', 'role_deleted', 'role_given', 'role_changed', 'role_taken',
        'unit_created', 'unit_updated', 'unit_deleted', 'profile_updated', 'offboarded',
        'transfer_started', 'transfer_confirmed', 'transfer_accepted', 'transfer_cancelled', 'feature_switched',
        'access_refused',
        // Phase 10A: a custom role switched off or on; the profile fields a role defines
        'role_status_changed', 'profile_field_created', 'profile_field_updated', 'profile_field_deleted',
    ];

    /** @var list<string> named actions added by the program expansion modules (approval_decided, library_published...) */
    private static array $moduleActions = [];

    /** A module names its audit actions (from its service provider), so the audit log can filter and label them */
    public static function register(array $actions): void
    {
        self::$moduleActions = array_values(array_unique(array_merge(self::$moduleActions, $actions)));
    }

    /** @return list<string> every named action: the access engine's and the modules' */
    public static function actions(): array
    {
        return array_values(array_unique(array_merge(self::ACTIONS, self::$moduleActions)));
    }

    public static function log(int $organizationId, ?User $actor, string $action, string $subjectType, ?int $subjectId, ?string $label, ?array $changes = null): void
    {
        try {
            $request = app()->bound('request') ? request() : null;
            $name = $actor ? (trim(($actor->first_name ?? '').' '.($actor->last_name ?? '')) ?: ($actor->display_name ?: $actor->email)) : 'Tujitume';
            OrganizationAuditLog::query()->create([
                'organization_id' => $organizationId,
                'actor_user_id' => $actor?->id,
                'actor_name' => Str::limit((string) $name, 200, ''),
                'actor_role' => $actor ? OrganizationAudit::roleOf($actor) : 'platform',
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'subject_label' => $label !== null ? Str::limit($label, 250, '') : null,
                'changes' => $changes,
                'ip' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250, '') : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['access_audit' => $action]);
        }
    }

    /** @var list<int> who the current work is done for, innermost last (Phase 9: a delegate acting for the delegator) */
    private static array $onBehalfOf = [];

    /**
     * Run work done for someone else (a delegate deciding an approval for the person who delegated it): every audit
     * entry written inside it records that person (organization_audit_logs.on_behalf_of_user_id, filled by the
     * governance module's listener). Existing callers do not change. Impersonation is not built.
     */
    public static function onBehalfOf(?int $userId, callable $work): mixed
    {
        if (! $userId) {
            return $work();
        }
        self::$onBehalfOf[] = $userId;
        try {
            return $work();
        } finally {
            array_pop(self::$onBehalfOf);
        }
    }

    /** The person the current work is done for, or null */
    public static function actingFor(): ?int
    {
        return self::$onBehalfOf ? (int) end(self::$onBehalfOf) : null;
    }

    /** A refused role, team or money action (the route gate) */
    public static function refused(User $user, string $permission, string $route): void
    {
        $organizationId = Features::organizationOf($user);
        if ($organizationId) {
            self::log($organizationId, $user, 'access_refused', 'permission', null, $permission, ['route' => ['old' => null, 'new' => $route]]);
        }
    }

    /** { field: { old, new } } for the fields that differ */
    public static function diff(array $old, array $new): array
    {
        $changes = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $field) {
            $before = $old[$field] ?? null;
            $after = $new[$field] ?? null;
            if ($before !== $after) {
                $changes[$field] = ['old' => $before, 'new' => $after];
            }
        }

        return $changes;
    }
}
