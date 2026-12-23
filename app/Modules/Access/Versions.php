<?php

namespace App\Modules\Access;

use Illuminate\Support\Facades\DB;

/**
 * One number per person that goes up with every change to their access, in the same transaction as the change.
 * Permissions are cached under it, so a change is seen at once and an old copy is never read again (the guide:
 * "immediate authorization cache invalidation"), whatever the cache store.
 */
final class Versions
{
    public static function current(int $userId): int
    {
        return (int) (DB::table('access_versions')->where('user_id', $userId)->value('version') ?? 1);
    }

    /** @param iterable<int>|int $userIds */
    public static function bump(iterable|int $userIds): void
    {
        $ids = collect(is_int($userIds) ? [$userIds] : $userIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }
        $now = now();
        $existing = DB::table('access_versions')->whereIn('user_id', $ids)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        if ($existing) {
            DB::table('access_versions')->whereIn('user_id', $existing)->update(['version' => DB::raw('version + 1'), 'updated_at' => $now]);
        }
        $missing = $ids->diff($existing)->values();
        foreach ($missing->chunk(500) as $chunk) {
            DB::table('access_versions')->insert($chunk->map(fn ($id) => ['user_id' => $id, 'version' => 2, 'updated_at' => $now])->all());
        }
        AccessEngine::forgetMemo();
    }

    /** Everyone whose access an organization-wide change touches: the owner and every member */
    public static function bumpOrganization(int $organizationId): void
    {
        $members = DB::table('organization_user_roles')->where('organization_id', $organizationId)->pluck('user_id');
        $owner = DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
        $extra = DB::table('access_role_assignments')->where('organization_id', $organizationId)->pluck('user_id');
        self::bump($members->merge($extra)->push($owner)->filter()->all());
    }
}
