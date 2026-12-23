<?php

use App\Modules\Access\Services\SystemRoleSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The locked system roles of the access engine (Super Admin, Admin, Editor, Viewer, Business Coach), and Q-24: each
 * supplier in the directory gets the organization of the team member who added it. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        SystemRoleSync::run();

        // Q-24: fill supplier_directories.organization_id from the person who added the supplier
        DB::table('supplier_directories')->whereNull('organization_id')->whereNotNull('added_by')->orderBy('id')
            ->chunkById(500, function ($rows) {
                $adders = $rows->pluck('added_by')->unique()->values();
                $memberOf = DB::table('users')->whereIn('id', $adders)->whereNotNull('organization_id')->pluck('organization_id', 'id');
                $ownerOf = DB::table('organizations')->whereIn('owner_user_id', $adders)->pluck('id', 'owner_user_id');
                foreach ($rows as $row) {
                    $organizationId = $memberOf[$row->added_by] ?? $ownerOf[$row->added_by] ?? null;
                    if ($organizationId) {
                        DB::table('supplier_directories')->where('id', $row->id)->update(['organization_id' => $organizationId]);
                    }
                }
            });
    }

    public function down(): void
    {
        $ids = DB::table('access_roles')->whereNull('organization_id')->where('is_system', true)->pluck('id');
        $assignments = DB::table('access_role_assignments')->whereIn('access_role_id', $ids)->pluck('id');
        DB::table('access_assignment_targets')->whereIn('assignment_id', $assignments)->delete();
        DB::table('access_role_assignments')->whereIn('id', $assignments)->delete();
        DB::table('access_role_permissions')->whereIn('access_role_id', $ids)->delete();
        DB::table('access_roles')->whereIn('id', $ids)->delete();
        // organization_id on supplier_directories is dropped with its column by the previous migration's down()
    }
};
