<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organization structure and team lifecycle (program expansion, Phase 1): units (departments, divisions or teams, offices
 * or locations), a profile per member (their units, job title, staff number, manager, offboarding) and
 * ownership transfers. New tables only, plus one nullable column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('kind', 20)->default('department'); // department | division | office
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->unsignedBigInteger('head_user_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'kind', 'name']);
        });

        Schema::create('organization_member_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('division_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('job_title', 120)->nullable();
            $table->string('staff_number', 60)->nullable();
            $table->unsignedBigInteger('manager_user_id')->nullable();
            $table->timestamp('offboarded_at')->nullable();
            $table->unsignedBigInteger('offboarded_by')->nullable();
            $table->string('offboard_reason', 500)->nullable();
            $table->unsignedBigInteger('work_transferred_to')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'user_id']);
            $table->index(['organization_id', 'department_id']);
            $table->index(['organization_id', 'division_id']);
            $table->index(['organization_id', 'office_id']);
            $table->index(['organization_id', 'staff_number']);
        });

        Schema::create('organization_ownership_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('from_user_id');
            $table->unsignedBigInteger('to_user_id');
            // awaiting_code: the owner must enter the emailed code; awaiting_acceptance: the new owner must accept;
            // accepted, cancelled, expired: done
            $table->string('status', 30)->default('awaiting_code');
            $table->string('code_hash', 64)->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->unsignedTinyInteger('code_attempts')->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->json('moved')->nullable(); // what moved with the ownership, for the audit and support
            $table->timestamps();
        });

        // Q-24: one supplier directory per organization (read by organization only while the access engine is on)
        if (! Schema::hasColumn('supplier_directories', 'organization_id')) {
            Schema::table('supplier_directories', function (Blueprint $table) {
                $table->unsignedBigInteger('organization_id')->nullable()->after('added_by')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('supplier_directories', 'organization_id')) {
            Schema::table('supplier_directories', function (Blueprint $table) {
                $table->dropIndex(['organization_id']);
                $table->dropColumn('organization_id');
            });
        }
        Schema::dropIfExists('organization_ownership_transfers');
        Schema::dropIfExists('organization_member_profiles');
        Schema::dropIfExists('organization_units');
    }
};
