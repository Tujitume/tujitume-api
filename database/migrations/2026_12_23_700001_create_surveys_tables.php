<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Program surveys (program expansion, Phase 8; docs/program-expansion/PHASE8_DESIGN.md). Additive: nothing existing
 * changes. The respondent's identity (survey_participants) is kept apart from the answers (survey_responses,
 * survey_answers): an anonymous response has no person, no time of day and a random key, so it cannot be linked back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('surveys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('template_id')->nullable();   // the template it was made from
            $table->boolean('is_template')->default(false);
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->json('translations')->nullable();                // { "sw": { "title", "description", "consent_text" } }
            $table->json('languages')->nullable();                   // ["en", "sw"]: what the respondent may pick
            $table->string('status', 20)->default('draft');          // draft | scheduled | open | closed | archived
            $table->string('trigger_type', 30)->default('manual');   // manual | before_program | after_session | mid_program | after_mentorship | program_completion | follow_up
            $table->unsignedBigInteger('trigger_session_id')->nullable();
            $table->unsignedTinyInteger('follow_up_months')->nullable();
            $table->date('anchor_date')->nullable();
            $table->unsignedBigInteger('anchor_cohort_id')->nullable();
            $table->timestamp('opens_at')->nullable();
            $table->timestamp('closes_at')->nullable();
            $table->unsignedSmallInteger('respond_within_days')->nullable();
            $table->boolean('anonymous')->default(false);
            $table->string('participation', 20)->default('optional'); // required | optional
            $table->text('consent_text')->nullable();
            $table->boolean('consent_required')->default(false);
            $table->boolean('link_outcomes')->default(false);
            $table->json('reminder_days')->nullable();               // [3, 7]: days after being asked
            $table->unsignedInteger('responses_count')->default(0);
            $table->unsignedInteger('responses_logged')->default(0); // anonymous: the count last written to the audit log
            $table->timestamp('published_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'program_id']);
            $table->index(['status', 'opens_at']);
        });

        Schema::create('survey_bank_questions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('category', 80)->nullable();
            $table->string('question_type', 40);
            $table->string('question_text', 500);
            $table->string('help_text', 1000)->nullable();
            $table->json('options')->nullable();
            $table->json('translations')->nullable();               // { "sw": { "text", "help", "options" } }
            $table->boolean('is_required')->default(false);
            $table->unsignedInteger('times_used')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'category']);
        });

        Schema::create('survey_questions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('survey_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('bank_question_id')->nullable();
            $table->string('question_type', 40);
            $table->string('question_text', 500);
            $table->string('help_text', 1000)->nullable();
            $table->json('options')->nullable();
            $table->json('translations')->nullable();
            $table->boolean('is_required')->default(false);
            $table->unsignedInteger('display_order')->default(1);
            $table->timestamps();

            $table->index(['survey_id', 'display_order']);
            $table->foreign('survey_id')->references('id')->on('surveys')->cascadeOnDelete();
        });

        Schema::create('survey_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('survey_id');
            $table->string('target_type', 20);                      // program | cohort | role | user
            $table->unsignedBigInteger('target_id');
            $table->string('audience', 20)->nullable();             // program: participants | applicants
            $table->timestamps();

            $table->unique(['survey_id', 'target_type', 'target_id'], 'survey_targets_unique');
            $table->index(['target_type', 'target_id']);
            $table->foreign('survey_id')->references('id')->on('surveys')->cascadeOnDelete();
        });

        Schema::create('survey_participants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('survey_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('session_key')->default(0);  // the session of a session feedback survey (0: none)
            $table->string('source', 20);                           // program | cohort | role | user | session
            $table->string('status', 20)->default('pending');       // pending | in_progress | completed | removed
            $table->string('language', 5)->nullable();
            $table->text('draft')->nullable();                      // encrypted answers being written; deleted at submission
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->date('completed_on')->nullable();               // a day only: never the time of an anonymous answer
            $table->unsignedTinyInteger('reminders_sent')->default(0);
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();

            $table->unique(['survey_id', 'user_id', 'session_key'], 'survey_participants_unique');
            $table->index(['user_id', 'status']);
            $table->index(['survey_id', 'status']);
            $table->foreign('survey_id')->references('id')->on('surveys')->cascadeOnDelete();
        });

        Schema::create('survey_responses', function (Blueprint $table) {
            $table->uuid('id')->primary();                          // random: says nothing about order or time
            $table->unsignedBigInteger('survey_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id')->nullable();      // identified surveys only
            $table->unsignedBigInteger('application_id')->nullable(); // identified, with consent: the program outcome link
            $table->string('language', 5)->nullable();
            $table->boolean('consent_given')->default(false);
            $table->date('submitted_on');
            $table->boolean('released')->default(true);             // anonymous: false until 5 new responses can be shown together
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->unsignedBigInteger('session_id')->nullable();
            $table->string('gender', 30)->nullable();
            $table->string('age_band', 10)->nullable();
            $table->string('sector', 100)->nullable();
            $table->string('stage', 100)->nullable();
            $table->string('location', 100)->nullable();

            $table->index(['survey_id', 'submitted_on']);
            $table->index(['survey_id', 'user_id']);
            $table->foreign('survey_id')->references('id')->on('surveys')->cascadeOnDelete();
        });

        Schema::create('survey_answers', function (Blueprint $table) {
            $table->uuid('response_id');
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('survey_id');
            $table->text('value')->nullable();                      // JSON of the answer

            $table->primary(['response_id', 'question_id']);
            $table->index(['survey_id', 'question_id']);
            $table->foreign('response_id')->references('id')->on('survey_responses')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('survey_answers');
        Schema::dropIfExists('survey_responses');
        Schema::dropIfExists('survey_participants');
        Schema::dropIfExists('survey_targets');
        Schema::dropIfExists('survey_questions');
        Schema::dropIfExists('survey_bank_questions');
        Schema::dropIfExists('surveys');
    }
};
