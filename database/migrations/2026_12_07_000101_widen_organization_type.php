<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Organization type follows the app's shared list (config/options.php organization_types, merged 2026-12-07 from the
 * sign-up list and the Commercial request form), so it is no longer a fixed enum. "company" became "corporate".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE organizations MODIFY organization_type VARCHAR(40) NOT NULL DEFAULT 'other'");
        }
        DB::table('organizations')->where('organization_type', 'company')->update(['organization_type' => 'corporate']);
    }

    public function down(): void
    {
        DB::table('organizations')->whereNotIn('organization_type', ['company', 'ngo', 'foundation', 'government', 'cooperative', 'other'])
            ->update(['organization_type' => 'other']);
        DB::table('organizations')->where('organization_type', 'corporate')->update(['organization_type' => 'company']);
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE organizations MODIFY organization_type ENUM('company','ngo','foundation','government','cooperative','other') NOT NULL DEFAULT 'company'");
        }
    }
};
