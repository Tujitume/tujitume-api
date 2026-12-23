<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Program expansion, Phase 2: the approval templates engine (app/Modules/Approvals). New tables only; down() drops
 * exactly what up() added. Lists that are queried (who may decide a step) are plain rows, never JSON (D-007).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->string('name', 150);
            $table->string('description', 1000)->nullable();
            $table->string('permission', 60); // the catalog permission approved, e.g. funding.pay
            $table->unsignedBigInteger('program_id')->nullable(); // null: the whole organization
            $table->string('status', 20)->default('inactive'); // active | inactive
            $table->unsignedInteger('current_version')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'permission', 'status'], 'approval_templates_match_index');
        });

        Schema::create('approval_template_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('approval_template_id');
            $table->unsignedInteger('version');
            $table->text('definition'); // JSON: flow, prevent_self_approval, bypass_role_ids, steps (read in PHP only)
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['approval_template_id', 'version'], 'approval_template_versions_unique');
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('approval_template_id');
            $table->unsignedBigInteger('approval_template_version_id');
            $table->string('permission', 60);
            $table->unsignedBigInteger('program_id')->nullable();
            $table->string('subject_type', 150);
            $table->unsignedBigInteger('subject_id');
            $table->string('label', 255)->nullable();
            $table->text('context')->nullable();  // JSON: amount, currency... (conditions read it)
            $table->text('payload')->nullable();  // JSON: what the action needs (approvers may edit allowed fields)
            $table->text('snapshot')->nullable(); // JSON: the subject's material fields at submit
            $table->string('snapshot_hash', 64)->nullable();
            $table->string('status', 20)->default('pending'); // pending | returned | approved | rejected | cancelled | voided
            $table->unsignedInteger('round')->default(1);
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->boolean('bypassed')->default(false);
            $table->string('action_status', 20)->nullable(); // running | done | failed
            $table->string('action_error', 500)->nullable();
            $table->unsignedInteger('action_attempts')->default(0);
            $table->timestamp('action_started_at')->nullable();
            $table->timestamp('action_ran_at')->nullable();
            $table->string('voided_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status'], 'approval_requests_org_status_index');
            $table->index(['subject_type', 'subject_id', 'status'], 'approval_requests_subject_index');
            $table->index(['submitted_by', 'status'], 'approval_requests_submitter_index');
        });

        Schema::create('approval_request_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('approval_request_id')->index();
            $table->unsignedInteger('round')->default(1);
            $table->unsignedInteger('position');
            $table->unsignedInteger('stage');
            $table->string('name', 150);
            $table->string('status', 20)->default('waiting'); // waiting | active | approved | rejected | returned | skipped | cancelled
            $table->string('rule', 10)->default('one'); // one | quorum | all
            $table->unsignedInteger('quorum')->nullable();
            $table->boolean('checkpoint')->default(false);
            $table->boolean('requires_signature')->default(false);
            $table->boolean('comment_required')->default(false);
            $table->boolean('can_edit')->default(false);
            $table->text('definition'); // JSON: the step as the version defines it (roles, people, conditions, escalation)
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('reminders_sent')->default(0);
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'activated_at'], 'approval_request_steps_sweep_index');
        });

        Schema::create('approval_step_assignees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('approval_request_step_id')->index();
            $table->unsignedBigInteger('approval_request_id');
            $table->unsignedBigInteger('user_id');
            $table->string('source', 20); // role | person | escalation | fallback | reassigned | delegate
            $table->unsignedBigInteger('via_role_id')->nullable();
            $table->unsignedBigInteger('on_behalf_of_user_id')->nullable();
            $table->unsignedBigInteger('reassigned_from_user_id')->nullable();
            $table->boolean('active')->default(true);
            $table->string('removed_reason', 60)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'active'], 'approval_step_assignees_user_index');
            $table->index('approval_request_id', 'approval_step_assignees_request_index');
        });

        Schema::create('approval_decisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('approval_request_id')->index();
            $table->unsignedBigInteger('approval_request_step_id');
            $table->unsignedInteger('round')->default(1);
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('on_behalf_of_user_id')->nullable();
            $table->string('decision', 10); // approve | reject | return
            $table->text('comment')->nullable();
            $table->string('signature_name', 150)->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->string('signature_ip', 45)->nullable();
            $table->text('edits')->nullable(); // JSON: {field: {old, new}}
            $table->timestamp('created_at')->nullable();
            $table->index('approval_request_step_id', 'approval_decisions_step_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_decisions');
        Schema::dropIfExists('approval_step_assignees');
        Schema::dropIfExists('approval_request_steps');
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('approval_template_versions');
        Schema::dropIfExists('approval_templates');
    }
};
