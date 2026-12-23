<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Access engine (program expansion, Phase 1): roles with module.action permissions and scopes, extra role assignments,
 * per-person permission versions and per-organization feature switches. New tables only; nothing existing changes.
 * The system roles are filled in by the next migration. See docs/program-expansion/PHASE1_DESIGN.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_features', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('feature', 40);
            $table->unsignedBigInteger('enabled_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'feature']);
        });

        Schema::create('access_roles', function (Blueprint $table) {
            $table->id();
            // null: a system role, the same for every organization
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->string('key', 60);
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->boolean('is_system')->default(false);
            // A system role that copies one of today's team roles: super_admin, editor, viewer, internal_reviewer
            $table->string('legacy_role', 40)->nullable();
            $table->unsignedBigInteger('based_on_role_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'key']);
        });

        Schema::create('access_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('access_role_id');
            $table->string('permission', 60);   // module.action
            $table->string('scope', 20);        // organization | assignment | assigned | own
            $table->timestamps();

            $table->unique(['access_role_id', 'permission']);
            $table->foreign('access_role_id')->references('id')->on('access_roles')->cascadeOnDelete();
        });

        Schema::create('access_role_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('access_role_id');
            $table->string('scope_type', 20)->default('organization'); // organization | programs | cohorts
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'user_id', 'access_role_id'], 'access_role_assignments_member_role_unique');
            $table->index(['organization_id', 'access_role_id']);
            $table->index('user_id');
            $table->foreign('access_role_id')->references('id')->on('access_roles')->restrictOnDelete();
        });

        Schema::create('access_assignment_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assignment_id');
            $table->string('target_type', 20); // program | cohort
            $table->unsignedBigInteger('target_id');
            $table->timestamps();

            $table->unique(['assignment_id', 'target_type', 'target_id'], 'access_assignment_targets_unique');
            $table->index(['target_type', 'target_id']);
            $table->foreign('assignment_id')->references('id')->on('access_role_assignments')->cascadeOnDelete();
        });

        Schema::create('access_versions', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedBigInteger('version')->default(1);
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_versions');
        Schema::dropIfExists('access_assignment_targets');
        Schema::dropIfExists('access_role_assignments');
        Schema::dropIfExists('access_role_permissions');
        Schema::dropIfExists('access_roles');
        Schema::dropIfExists('organization_features');
    }
};
