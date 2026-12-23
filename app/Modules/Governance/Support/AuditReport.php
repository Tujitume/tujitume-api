<?php

namespace App\Modules\Governance\Support;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\Modules;
use App\Support\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The audit report on the existing audit log (GET /organizations/audit-logs), only while the governance module is on
 * for the person's organization: two more filters (module, acting for), four more fields per row (acting for, its
 * name, session, device) and every export recorded in the log itself. Off: the page answers exactly as before.
 * Period (when), action and person (actor) filters are the page's own.
 */
final class AuditReport
{
    public static function on(?User $user): bool
    {
        return $user !== null && Modules::onFor($user, 'governance') && AuditContext::columnsReady();
    }

    public static function extend(ListQuery $list, User $user): void
    {
        if (! self::on($user)) {
            return;
        }
        $list->options('module', fn (Builder $q, array $values) => AuditModules::apply($q, $values),
            label: 'governance:filters.module',
            optionLabels: array_combine(AuditModules::KEYS, array_map(fn ($k) => 'governance:modules.'.$k, AuditModules::KEYS)),
            values: AuditModules::KEYS, countBy: fn (Builder $q) => AuditModules::count($q), fallback: 'Module');
        $list->entity('on_behalf_of', 'on_behalf_of_user_id', fn (array $ids) => self::names($ids),
            label: 'governance:filters.onBehalfOf', fallback: 'Acting for');
    }

    /** @return array<int, array> log id => the extra fields */
    public static function rows(Collection $logs, User $user): array
    {
        if (! self::on($user)) {
            return [];
        }
        $names = self::names($logs->pluck('on_behalf_of_user_id')->filter()->unique()->values()->all());
        $out = [];
        foreach ($logs as $log) {
            /** @var OrganizationAuditLog $log */
            $for = $log->on_behalf_of_user_id ? (int) $log->on_behalf_of_user_id : null;
            $out[$log->id] = [
                'module' => AuditModules::moduleOf((string) $log->action),
                'on_behalf_of_user_id' => $for,
                'on_behalf_of_name' => $for ? ($names[$for] ?? null) : null,
                'session_id' => $log->session_id,
                'device' => AuditContext::device($log->user_agent),
            ];
        }

        return $out;
    }

    /** An export (export=1, its first block) is itself recorded: who, how many rows, with which filters */
    public static function exported(User $user, Request $request, int $rows): void
    {
        if (! self::on($user) || ! $request->boolean('export') || (int) $request->query('page', 1) > 1) {
            return;
        }
        $filters = $request->query('filters', []);
        $filters = is_array($filters) ? $filters : [];
        $search = trim((string) $request->query('search', ''));
        AccessAudit::log((int) $user->organization_id, $user, 'audit_exported', 'audit_log', null, 'Audit log export', [
            'rows' => ['old' => null, 'new' => $rows],
            'filters' => ['old' => null, 'new' => $filters ? Str::limit((string) json_encode($filters, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1000) : null],
            'search' => ['old' => null, 'new' => $search !== '' ? Str::limit($search, 100) : null],
        ]);
    }

    /** @return array<int,string> */
    private static function names(array $ids): array
    {
        return $ids ? User::query()->whereIn('id', $ids)->get(['id', 'first_name', 'last_name', 'email'])
            ->mapWithKeys(fn (User $u) => [$u->id => trim($u->first_name.' '.$u->last_name) ?: (string) $u->email])->all() : [];
    }
}
