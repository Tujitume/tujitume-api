<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calendar, scheduling and attendance (program expansion, Phase 4): sessions (meetings, trainings, workshops...), who
 * is invited, the people that resolves to with their attendance, materials, sent reminders and attendance requirements.
 * New tables only. See docs/program-expansion/PHASE4_DESIGN.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('round_id')->nullable();
            $table->string('activity_type', 40);
            $table->string('title', 200);
            $table->text('instructions')->nullable();
            $table->dateTime('starts_at');                  // UTC
            $table->dateTime('ends_at');                    // UTC
            $table->unsignedInteger('duration_minutes');
            $table->string('timezone', 64);
            $table->string('format', 20)->default('physical'); // physical | virtual | hybrid
            $table->string('venue_name', 200)->nullable();
            $table->string('venue_address', 500)->nullable();
            $table->string('map_url', 500)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('virtual_url', 500)->nullable();
            $table->string('virtual_notes', 500)->nullable();
            $table->string('facilitator_kind', 20)->nullable(); // team | provider
            $table->unsignedBigInteger('facilitator_user_id')->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->boolean('attendance_required')->default(true);
            $table->string('checkin_method', 10)->default('both'); // qr | manual | both
            $table->string('completion_rule', 20)->default('attended'); // attended | present_only
            $table->string('completion_notes', 1000)->nullable();
            $table->json('reminders')->nullable();          // minutes before the start, e.g. [1440, 60]
            $table->unsignedBigInteger('feedback_survey_id')->nullable();
            $table->string('status', 20)->default('draft');  // draft | scheduled | cancelled | completed
            $table->string('uid', 120);
            $table->unsignedInteger('sequence')->default(0);
            $table->string('checkin_nonce', 40);
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'starts_at']);
            $table->index(['program_id', 'starts_at']);
            $table->index(['facilitator_user_id', 'starts_at']);
            $table->index(['status', 'starts_at']);
            $table->index('round_id');
        });

        Schema::create('calendar_session_participants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('organization_id');
            $table->string('kind', 20);                      // cohort | round | application | user | guest
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->unsignedBigInteger('round_id')->nullable();
            $table->unsignedBigInteger('application_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('guest_name', 120)->nullable();
            $table->string('guest_email', 190)->nullable();
            $table->unsignedBigInteger('added_by')->nullable();
            $table->timestamps();

            $table->index(['session_id', 'kind']);
            $table->index('cohort_id');
            $table->foreign('session_id')->references('id')->on('calendar_sessions')->cascadeOnDelete();
        });

        Schema::create('calendar_session_attendees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('application_id')->nullable();
            $table->string('email', 190)->nullable();
            $table->string('name', 160)->nullable();
            $table->string('source', 20);                    // cohort | round | application | user | guest
            $table->unsignedBigInteger('cohort_id')->nullable(); // the cohort they came from, when they came from one
            $table->string('status', 20)->default('expected'); // expected | present | late | absent | excused
            $table->timestamp('checked_in_at')->nullable();
            $table->string('checkin_method', 20)->nullable(); // qr | manual | guest_link
            $table->unsignedBigInteger('marked_by')->nullable();
            $table->timestamp('marked_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['session_id', 'status']);
            $table->index(['user_id', 'session_id']);
            $table->index('cohort_id');
            $table->foreign('session_id')->references('id')->on('calendar_sessions')->cascadeOnDelete();
        });

        Schema::create('calendar_session_materials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->string('phase', 10);                     // before | after
            $table->string('kind', 20);                      // link | recording | library_item
            $table->string('title', 200);
            $table->string('url', 500)->nullable();
            $table->unsignedBigInteger('library_item_id')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['session_id', 'phase']);
            $table->foreign('session_id')->references('id')->on('calendar_sessions')->cascadeOnDelete();
        });

        Schema::create('calendar_session_reminders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedInteger('offset_minutes');
            $table->unsignedInteger('sequence');
            $table->unsignedInteger('recipients')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['session_id', 'offset_minutes', 'sequence'], 'calendar_reminders_once');
            $table->foreign('session_id')->references('id')->on('calendar_sessions')->cascadeOnDelete();
        });

        Schema::create('calendar_attendance_requirements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->unsignedTinyInteger('min_percent');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'program_id'], 'cal_att_req_org_program_index'); // MySQL: names over 64 characters fail
            $table->index(['organization_id', 'cohort_id'], 'cal_att_req_org_cohort_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_attendance_requirements');
        Schema::dropIfExists('calendar_session_reminders');
        Schema::dropIfExists('calendar_session_materials');
        Schema::dropIfExists('calendar_session_attendees');
        Schema::dropIfExists('calendar_session_participants');
        Schema::dropIfExists('calendar_sessions');
    }
};
