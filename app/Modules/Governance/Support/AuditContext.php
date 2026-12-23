<?php

namespace App\Modules\Governance\Support;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessAudit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * What every audit entry records besides who did what (guide section 12):
 *   on_behalf_of_user_id  the person the work was done for (AccessAudit::onBehalfOf: a delegate deciding for the
 *                         delegator); impersonation is not built
 *   session_id            "token:<id>" for an API token (its id, never the token), or "web:<hash>" of a web session
 * And the protection (governance module on for the entry's organization): an entry is never changed or deleted
 * through Eloquent, except by the retention purge.
 */
final class AuditContext
{
    private static ?bool $columns = null;

    private static bool $purging = false;

    public static function columnsReady(): bool
    {
        return self::$columns ??= Schema::hasTable('organization_audit_logs') && Schema::hasColumn('organization_audit_logs', 'on_behalf_of_user_id');
    }

    /** The `creating` listener: fill what the writer did not set */
    public static function fill(OrganizationAuditLog $log): void
    {
        try {
            if (! self::columnsReady()) {
                return;
            }
            if ($log->getAttribute('on_behalf_of_user_id') === null && ($for = AccessAudit::actingFor())) {
                $log->setAttribute('on_behalf_of_user_id', $for);
            }
            if ($log->getAttribute('session_id') === null && ($session = self::sessionId())) {
                $log->setAttribute('session_id', $session);
            }
        } catch (\Throwable $e) {
            // Never lose an audit entry over its context
        }
    }

    public static function sessionId(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }
        $request = request();
        $user = Auth::hasUser() ? Auth::user() : null;
        $token = $user && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken && $token->getKey()) {
            return 'token:'.$token->getKey();
        }
        if ($request->hasSession() && ($id = $request->session()->getId())) {
            return 'web:'.substr(hash('sha256', $id), 0, 16);
        }

        return null;
    }

    /** The `updating` and `deleting` listeners: an organization with the governance module on can trust its log */
    public static function guard(OrganizationAuditLog $log): void
    {
        if (! self::$purging && \App\Modules\Access\Modules::on('governance', (int) ($log->getRawOriginal('organization_id') ?? $log->organization_id))) {
            throw new AuditProtected('Audit entries cannot be changed or deleted.');
        }
    }

    /** Run the retention purge (the only work allowed to delete entries) */
    public static function purging(callable $work): mixed
    {
        $before = self::$purging;
        self::$purging = true;
        try {
            return $work();
        } finally {
            self::$purging = $before;
        }
    }

    /** "Chrome 120 on Windows" from a stored user agent, or null */
    public static function device(?string $userAgent): ?string
    {
        if (! $userAgent) {
            return null;
        }
        try {
            $agent = new \Jenssegers\Agent\Agent();
            $agent->setUserAgent($userAgent);
            $browser = (string) ($agent->browser() ?: '');
            $version = $browser !== '' ? (string) ($agent->version($browser) ?: '') : '';
            $version = $version !== '' ? explode('.', $version)[0] : '';
            $platform = (string) ($agent->platform() ?: '');
            $label = trim($browser.' '.$version);
            if ($platform !== '') {
                $label = $label !== '' ? $label.' on '.$platform : $platform;
            }

            return $label !== '' ? $label : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
