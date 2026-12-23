<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit and governance (program expansion, Phase 9): who an action was done for (acting on behalf of, through a
 * delegation) and the session it came from on each audit entry; the organization's audit retention setting (Q-06:
 * 7 years by default) and a record of each retention purge. Additive: two nullable columns and two new tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_audit_logs') && ! Schema::hasColumn('organization_audit_logs', 'on_behalf_of_user_id')) {
            Schema::table('organization_audit_logs', function (Blueprint $table) {
                $table->unsignedBigInteger('on_behalf_of_user_id')->nullable();
                $table->string('session_id', 64)->nullable();
                $table->index(['organization_id', 'on_behalf_of_user_id'], 'org_audit_on_behalf_of');
            });
        }

        Schema::create('governance_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->unique();
            $table->unsignedTinyInteger('audit_retention_years')->default(7);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('governance_purge_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->date('run_on');
            $table->unsignedTinyInteger('retention_years');
            $table->timestamp('cutoff');
            $table->unsignedInteger('deleted')->default(0);
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'run_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_purge_runs');
        Schema::dropIfExists('governance_settings');
        if (Schema::hasColumn('organization_audit_logs', 'on_behalf_of_user_id')) {
            Schema::table('organization_audit_logs', function (Blueprint $table) {
                $table->dropIndex('org_audit_on_behalf_of');
                $table->dropColumn(['on_behalf_of_user_id', 'session_id']);
            });
        }
    }
};
