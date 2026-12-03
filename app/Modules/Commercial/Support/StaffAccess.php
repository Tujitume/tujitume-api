<?php

namespace App\Modules\Commercial\Support;

use App\Modules\Commercial\Models\StaffPermission;

/**
 * Platform staff permissions for the commercial console (Q-STAFF). Staff are `admins` (session guard `admin`).
 *   manage  leads, scoping, calculator, proposals (prepare), contracts, time entries, reports
 *   approve approve/reject proposals, concessions, policies, rate cards, cost rates, allotments (four-eyes: never your own)
 *   finance cost catalog, staff rates, invoices, payments, FX
 * One-admin mode (config commercial.single_admin, the default): every platform admin has every permission and approves
 * their own work, so nothing waits for a second person.
 */
class StaffAccess
{
    public const PERMISSIONS = ['manage', 'approve', 'finance'];

    /** One admin prepares, approves and sends everything. */
    public static function single(): bool
    {
        return (bool) config('commercial.single_admin');
    }

    public static function has(?int $adminId, string $permission): bool
    {
        if (! $adminId) return false;
        if (self::single()) return in_array($permission, self::PERMISSIONS, true);

        return StaffPermission::where('admin_id', $adminId)->where('permission', $permission)->exists();
    }

    public static function of(?int $adminId): array
    {
        if (! $adminId) return [];
        if (self::single()) return self::PERMISSIONS;

        return StaffPermission::where('admin_id', $adminId)->pluck('permission')->all();
    }

    public static function assign(int $adminId, string $permission, ?int $by = null): void
    {
        if (! in_array($permission, self::PERMISSIONS, true)) throw new \InvalidArgumentException("Unknown permission {$permission}");
        StaffPermission::firstOrCreate(['admin_id' => $adminId, 'permission' => $permission], ['assigned_by' => $by]);
        Audit::record('staff_permission.assigned', null, null, ['admin_id' => $adminId, 'permission' => $permission], $by ? ['admin', $by] : ['system', null]);
    }

    public static function revoke(int $adminId, string $permission, ?int $by = null): void
    {
        StaffPermission::where('admin_id', $adminId)->where('permission', $permission)->delete();
        Audit::record('staff_permission.revoked', null, ['admin_id' => $adminId, 'permission' => $permission], null, $by ? ['admin', $by] : ['system', null]);
    }
}
