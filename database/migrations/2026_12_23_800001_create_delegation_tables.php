<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delegation and handover (program expansion, Phase 9): a staff member passes some of their roles, for some programs
 * or cohorts, and their approval tasks to a colleague, for a while (temporary) or for good (permanent). The recipient
 * accepts or rejects. New tables only. See docs/program-expansion/PHASE9_DESIGN.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delegations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('from_user_id');
            $table->unsignedBigInteger('to_user_id');
            $table->string('kind', 20);                         // temporary | permanent
            $table->string('status', 20)->default('pending');   // config/status.php "delegation"
            $table->string('scope_type', 20)->default('organization'); // organization | programs | cohorts
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('include_approvals')->default(false);
            $table->boolean('move_programs')->default(false);
            $table->string('note', 500)->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedBigInteger('ended_by')->nullable();
            $table->string('end_reason', 30)->nullable();      // expired | reclaimed | cancelled | not_answered | member_left
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['to_user_id', 'status']);
            $table->index(['from_user_id', 'status']);
        });

        Schema::create('delegation_roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delegation_id');
            $table->unsignedBigInteger('access_role_id');
            $table->unsignedBigInteger('source_assignment_id')->nullable();
            $table->string('role_name', 120)->nullable();
            $table->timestamps();

            $table->unique(['delegation_id', 'access_role_id']);
            $table->foreign('delegation_id')->references('id')->on('delegations')->cascadeOnDelete();
        });

        Schema::create('delegation_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delegation_id');
            $table->string('target_type', 20); // program | cohort
            $table->unsignedBigInteger('target_id');
            $table->timestamps();

            $table->unique(['delegation_id', 'target_type', 'target_id'], 'delegation_targets_unique');
            $table->index(['target_type', 'target_id']);
            $table->foreign('delegation_id')->references('id')->on('delegations')->cascadeOnDelete();
        });

        Schema::create('delegation_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delegation_id');
            $table->unsignedBigInteger('approval_request_id');
            $table->timestamp('moved_at')->nullable();
            $table->timestamps();

            $table->unique(['delegation_id', 'approval_request_id']);
            $table->foreign('delegation_id')->references('id')->on('delegations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delegation_tasks');
        Schema::dropIfExists('delegation_targets');
        Schema::dropIfExists('delegation_roles');
        Schema::dropIfExists('delegations');
    }
};
