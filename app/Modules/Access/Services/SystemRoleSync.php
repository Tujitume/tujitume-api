<?php

namespace App\Modules\Access\Services;

use App\Modules\Access\SystemRoles;
use Illuminate\Support\Facades\DB;

/**
 * Writes the locked system roles (SystemRoles) into access_roles and access_role_permissions. Safe to run again: it
 * makes the rows match the code (adds, changes and removes permissions of system roles only, never custom roles).
 */
class SystemRoleSync
{
    /** @return array<string,int> system role key => access_roles.id */
    public static function run(): array
    {
        $ids = [];
        $now = now();

        DB::transaction(function () use (&$ids, $now) {
            foreach (SystemRoles::all() as $key => $role) {
                $existing = DB::table('access_roles')->whereNull('organization_id')->where('key', $key)->first();
                $values = [
                    'name' => $role['name'],
                    'description' => $role['description'],
                    'is_system' => true,
                    'legacy_role' => $role['legacy'],
                    'deleted_at' => null,
                    'updated_at' => $now,
                ];
                if ($existing) {
                    DB::table('access_roles')->where('id', $existing->id)->update($values);
                    $id = (int) $existing->id;
                } else {
                    $id = (int) DB::table('access_roles')->insertGetId($values + ['organization_id' => null, 'key' => $key, 'created_at' => $now]);
                }
                $ids[$key] = $id;

                $wanted = $role['permissions'];
                DB::table('access_role_permissions')->where('access_role_id', $id)->whereNotIn('permission', array_keys($wanted))->delete();
                $have = DB::table('access_role_permissions')->where('access_role_id', $id)->pluck('scope', 'permission')->all();
                foreach ($wanted as $permission => $scope) {
                    if (! array_key_exists($permission, $have)) {
                        DB::table('access_role_permissions')->insert(['access_role_id' => $id, 'permission' => $permission, 'scope' => $scope, 'created_at' => $now, 'updated_at' => $now]);
                    } elseif ($have[$permission] !== $scope) {
                        DB::table('access_role_permissions')->where('access_role_id', $id)->where('permission', $permission)->update(['scope' => $scope, 'updated_at' => $now]);
                    }
                }
            }
        });

        return $ids;
    }
}
