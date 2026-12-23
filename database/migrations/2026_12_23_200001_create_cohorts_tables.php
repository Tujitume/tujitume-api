<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cohort Management (program expansion, Phase 3; Q-01, Q-02): a cohort is a group of a program's participants, with
 * their joining and leaving. Staff reach a cohort through the access engine's cohort scope (access_assignment_targets,
 * target_type "cohort"). Additive: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cohorts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id');
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('draft'); // draft | active | completed | archived
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'program_id']);
            $table->index(['program_id', 'status']);
        });

        Schema::create('cohort_members', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cohort_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('application_id')->nullable(); // the participant's application in the program
            $table->unsignedBigInteger('user_id')->nullable();        // the participant's account (null: a guest application)
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();                 // null: still a member
            $table->string('left_reason', 500)->nullable();
            $table->unsignedBigInteger('added_by')->nullable();
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamps();

            $table->unique(['cohort_id', 'application_id'], 'cohort_members_cohort_application_unique');
            $table->index(['user_id', 'left_at']);
            $table->index(['organization_id', 'program_id']);
            $table->foreign('cohort_id')->references('id')->on('cohorts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cohort_members');
        Schema::dropIfExists('cohorts');
    }
};
