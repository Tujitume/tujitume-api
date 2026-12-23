<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trainers and facilitators (program expansion, Phase 5; Q-03 b, Q-05, D-017): an organization's internal trainers
 * (team members) and external trainers (service provider accounts), their profile, topics, assignments to programs
 * and cohorts, availability, materials, deliverables, contracts and participant ratings. Additive: nothing existing
 * changes. Lists of ids and topics are plain rows (D-007).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trainers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('kind', 20);                              // internal | external
            $table->unsignedBigInteger('user_id')->nullable();       // null while an external invitation waits
            $table->string('invite_email', 191)->nullable();
            $table->string('invite_name', 160)->nullable();
            $table->string('invite_token_hash', 64)->nullable();     // sha256 of the emailed token
            $table->timestamp('invite_expires_at')->nullable();
            $table->unsignedBigInteger('invited_by')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('headline', 160)->nullable();
            $table->text('bio')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('status', 20)->default('active');         // invited | active | inactive | declined
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'user_id'], 'trainers_organization_user_unique');
            $table->index(['organization_id', 'kind', 'status']);
            $table->index('invite_token_hash');
            $table->index('invite_email');
        });

        Schema::create('trainer_topics', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trainer_id');
            $table->unsignedBigInteger('organization_id');
            $table->string('type', 20);                              // expertise | topic
            $table->string('name', 80);
            $table->timestamps();

            $table->index(['organization_id', 'type', 'name']);
            $table->foreign('trainer_id')->references('id')->on('trainers')->cascadeOnDelete();
        });

        Schema::create('trainer_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trainer_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->string('role', 30)->default('lead');             // lead | co_facilitator | guest
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'program_id']);
            $table->index(['trainer_id', 'program_id', 'cohort_id']);
            $table->foreign('trainer_id')->references('id')->on('trainers')->cascadeOnDelete();
        });

        Schema::create('trainer_availability_slots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trainer_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedTinyInteger('weekday');                  // 1 Monday ... 7 Sunday (ISO)
            $table->string('starts_at', 5);                          // HH:MM in the trainer's time zone
            $table->string('ends_at', 5);
            $table->timestamps();

            $table->index(['trainer_id', 'weekday']);
            $table->foreign('trainer_id')->references('id')->on('trainers')->cascadeOnDelete();
        });

        Schema::create('trainer_availability_exceptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trainer_id');
            $table->unsignedBigInteger('organization_id');
            $table->date('date');
            $table->boolean('available')->default(false);            // false: away all day; true: only between the times
            $table->string('starts_at', 5)->nullable();
            $table->string('ends_at', 5)->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestamps();

            $table->index(['trainer_id', 'date']);
            $table->foreign('trainer_id')->references('id')->on('trainers')->cascadeOnDelete();
        });

        Schema::create('trainer_materials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trainer_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->string('kind', 20);                              // link | library_item | file
            $table->string('title', 160);
            $table->string('description', 1000)->nullable();
            $table->string('url', 2000)->nullable();
            $table->unsignedBigInteger('library_item_id')->nullable();
            $table->unsignedBigInteger('stored_file_id')->nullable(); // App\Modules\SecureFiles
            $table->string('file_name', 200)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['trainer_id', 'program_id']);
            $table->foreign('trainer_id')->references('id')->on('trainers')->cascadeOnDelete();
        });

        Schema::create('trainer_deliverables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trainer_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->date('due_on')->nullable();
            $table->string('status', 20)->default('pending');        // pending | submitted | accepted | returned
            $table->string('submission_url', 2000)->nullable();
            $table->text('submission_note')->nullable();
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->string('file_name', 200)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_comment')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['trainer_id', 'status']);
            $table->index(['organization_id', 'status', 'due_on']);
            $table->foreign('trainer_id')->references('id')->on('trainers')->cascadeOnDelete();
        });

        Schema::create('trainer_contracts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trainer_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->string('title', 160);
            $table->decimal('fee_amount', 14, 2)->default(0);
            $table->string('currency', 3);
            $table->string('basis', 20);                             // per_session | per_day | fixed
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('status', 20)->default('draft');          // draft | active | completed | cancelled
            $table->string('document_url', 2000)->nullable();
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->string('file_name', 200)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['trainer_id', 'status']);
            $table->foreign('trainer_id')->references('id')->on('trainers')->cascadeOnDelete();
        });

        Schema::create('trainer_ratings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trainer_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('session_id');                // the Calendar module's session
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->unsignedBigInteger('rater_user_id');
            $table->unsignedTinyInteger('rating');                   // 1 to 5
            $table->string('comment', 1000)->nullable();
            $table->timestamps();

            $table->unique(['trainer_id', 'session_id', 'rater_user_id'], 'trainer_ratings_once_unique');
            $table->index(['organization_id', 'trainer_id']);
            $table->foreign('trainer_id')->references('id')->on('trainers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainer_ratings');
        Schema::dropIfExists('trainer_contracts');
        Schema::dropIfExists('trainer_deliverables');
        Schema::dropIfExists('trainer_materials');
        Schema::dropIfExists('trainer_availability_exceptions');
        Schema::dropIfExists('trainer_availability_slots');
        Schema::dropIfExists('trainer_assignments');
        Schema::dropIfExists('trainer_topics');
        Schema::dropIfExists('trainers');
    }
};
