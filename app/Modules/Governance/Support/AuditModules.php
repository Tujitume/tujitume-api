<?php

namespace App\Modules\Governance\Support;

use App\Modules\Access\AccessAudit;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which module each audit action belongs to (the report's "module" filter and the coverage check). Record changes
 * and sign-ins come from the audit listener; the access engine's actions are its own; every module's named actions
 * (AccessAudit::register) start with its prefix.
 */
final class AuditModules
{
    public const RECORDS = ['created', 'updated', 'deleted'];
    public const SESSIONS = ['signed_in', 'signed_out'];

    /** action prefix => module */
    public const PREFIXES = [
        'approval_' => 'approvals', 'cohort_' => 'cohorts', 'calendar_' => 'calendar', 'session_' => 'calendar',
        'attendance_' => 'calendar', 'activity_' => 'calendar', 'trainer_' => 'trainers', 'library_' => 'library',
        'group_' => 'groups', 'message_' => 'groups', 'survey_' => 'surveys', 'delegation_' => 'delegation',
        'audit_' => 'governance', 'retention_' => 'governance', 'file_' => 'files',
    ];

    /** The modules in the order the filter shows them */
    public const KEYS = ['records', 'sessions', 'access', 'approvals', 'cohorts', 'calendar', 'trainers', 'library', 'groups', 'surveys', 'delegation', 'governance', 'files', 'other'];

    /**
     * The guide's section 12 events, each with the action names (or name starts) that record it. Covered when every
     * needle matches a registered action; partial when some do.
     */
    public const EVENTS = [
        'role_changes' => ['role_created', 'role_updated', 'role_deleted', 'role_given', 'role_changed', 'role_taken'],
        'invitations_offboarding' => ['created', 'offboarded'],
        'approval_decisions' => ['approval_'],
        'delegations' => ['delegation_created', 'delegation_accepted', 'delegation_reclaimed', 'delegation_completed'],
        'library_publication_downloads' => ['library_publish', 'library_download'],
        'survey_publication' => ['survey_publish'],
        'cohort_membership' => ['cohort_member_'],
        'group_membership' => ['group_member'],
        'file_access' => ['file_', 'library_download'],
        'acting_on_behalf' => ['@on_behalf_of'],
        'ip_device_session' => ['@session'],
        'exports' => ['audit_exported'],
        'retention' => ['audit_purged', 'retention_changed'],
    ];

    public static function moduleOf(string $action): string
    {
        if (in_array($action, self::RECORDS, true)) {
            return 'records';
        }
        if (in_array($action, self::SESSIONS, true)) {
            return 'sessions';
        }
        if (in_array($action, AccessAudit::ACTIONS, true)) {
            return 'access';
        }
        foreach (self::PREFIXES as $prefix => $module) {
            if (str_starts_with($action, $prefix)) {
                return $module;
            }
        }

        return 'other';
    }

    /** @return array<string, list<string>> module => its known actions */
    public static function byModule(): array
    {
        $out = array_fill_keys(self::KEYS, []);
        foreach (array_merge(self::RECORDS, self::SESSIONS, AccessAudit::actions()) as $action) {
            $out[self::moduleOf($action)][] = $action;
        }
        foreach ($out as $module => $actions) {
            $out[$module] = array_values(array_unique($actions));
            sort($out[$module]);
        }

        return $out;
    }

    /** The module filter: rows whose action belongs to one of these modules */
    public static function apply(Builder $q, array $modules): void
    {
        $modules = array_values(array_intersect($modules, self::KEYS));
        $q->where(function (Builder $w) use ($modules) {
            $w->whereRaw('1 = 0');
            foreach ($modules as $module) {
                if ($module === 'records' || $module === 'sessions') {
                    $w->orWhereIn('action', $module === 'records' ? self::RECORDS : self::SESSIONS);
                } elseif ($module === 'access') {
                    $w->orWhereIn('action', AccessAudit::ACTIONS);
                } elseif ($module === 'other') {
                    $w->orWhere(function (Builder $o) {
                        $o->whereNotIn('action', array_merge(self::RECORDS, self::SESSIONS, AccessAudit::ACTIONS));
                        foreach (array_keys(self::PREFIXES) as $prefix) {
                            $o->where('action', 'not like', $prefix.'%');
                        }
                    });
                } else {
                    foreach (array_keys(self::PREFIXES, $module, true) as $prefix) {
                        $w->orWhere('action', 'like', $prefix.'%');
                    }
                }
            }
        });
    }

    /** @return list<array{value:string, count:int}> rows per module, from the counts per action */
    public static function count(Builder $q): array
    {
        $byModule = [];
        foreach ($q->toBase()->select('action')->selectRaw('count(*) as aggregate')->groupBy('action')->get() as $row) {
            $module = self::moduleOf((string) $row->action);
            $byModule[$module] = ($byModule[$module] ?? 0) + (int) $row->aggregate;
        }

        return array_map(fn ($module, $count) => ['value' => $module, 'count' => $count], array_keys($byModule), array_values($byModule));
    }

    /** The coverage check: named actions per module, and the guide's events covered or missing */
    public static function coverage(bool $columnsReady): array
    {
        $actions = array_merge(self::RECORDS, self::SESSIONS, AccessAudit::actions());
        $events = [];
        foreach (self::EVENTS as $key => $needles) {
            $matched = [];
            $hits = 0;
            foreach ($needles as $needle) {
                if ($needle === '@on_behalf_of' || $needle === '@session') {
                    $hits += $columnsReady ? 1 : 0;
                    continue;
                }
                $found = array_values(array_filter($actions, fn ($a) => $a === $needle || (str_ends_with($needle, '_') || ! in_array($needle, $actions, true)) && str_starts_with($a, $needle)));
                if ($found) {
                    $hits++;
                    $matched = array_merge($matched, $found);
                }
            }
            $events[] = [
                'key' => $key,
                'status' => $hits === count($needles) ? 'covered' : ($hits > 0 ? 'partial' : 'missing'),
                'actions' => array_values(array_unique($matched)),
                'needs' => array_values(array_filter($needles, fn ($n) => ! str_starts_with($n, '@'))),
            ];
        }
        $modules = [];
        foreach (self::byModule() as $module => $list) {
            if ($list) {
                $modules[] = ['module' => $module, 'actions' => $list, 'count' => count($list)];
            }
        }

        return [
            'modules' => $modules,
            'events' => $events,
            'total_actions' => count(array_unique($actions)),
            'covered' => count(array_filter($events, fn ($e) => $e['status'] === 'covered')),
            'events_total' => count($events),
        ];
    }
}
