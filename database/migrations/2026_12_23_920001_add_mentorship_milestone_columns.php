<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Funding and Mentorship Setup (program expansion, Phase 10C; module key "mentorship"). Additive only:
 *   program_milestones              milestone_type (funding default), start_date (a funding milestone's period starts;
 *                                   estimated_completion_date stays its end), and the mentorship fields: the coach, the
 *                                   number and length of sessions, the format and place, topics, completion questions,
 *                                   the coach's fee per session and payment order, the late notice and "not chosen";
 *   program_applications            award_option (all default, or choice) and award_choice (funding, mentorship);
 *   milestone_completion_submissions answers (the applicant's answers to the completion questions, read by PHP only).
 * Every existing milestone is a funding milestone and every application runs all its milestones, so nothing changes.
 * No foreign keys: the columns are plain ids (checked by the code), so rolling back works on every database.
 */
return new class extends Migration
{
    private const MILESTONE_COLUMNS = [
        'milestone_type', 'start_date', 'coach_user_id', 'sessions_required', 'session_minutes', 'session_format',
        'session_place', 'session_address', 'topics', 'completion_questions', 'coach_fee_per_session', 'coach_order_id',
        'late_notified_at', 'not_chosen_at',
    ];

    public function up(): void
    {
        Schema::table('program_milestones', function (Blueprint $table) {
            if (! Schema::hasColumn('program_milestones', 'milestone_type')) {
                $table->string('milestone_type', 20)->default('funding')->index('pm_milestone_type_idx');
            }
            if (! Schema::hasColumn('program_milestones', 'start_date')) {
                $table->date('start_date')->nullable();
            }
            if (! Schema::hasColumn('program_milestones', 'coach_user_id')) {
                $table->unsignedBigInteger('coach_user_id')->nullable()->index('pm_coach_user_idx');
            }
            if (! Schema::hasColumn('program_milestones', 'sessions_required')) {
                $table->unsignedSmallInteger('sessions_required')->nullable();
                $table->unsignedSmallInteger('session_minutes')->nullable();
                $table->string('session_format', 20)->nullable();
                $table->string('session_place', 20)->nullable();
                $table->string('session_address', 500)->nullable();
            }
            if (! Schema::hasColumn('program_milestones', 'topics')) {
                $table->text('topics')->nullable();
            }
            if (! Schema::hasColumn('program_milestones', 'completion_questions')) {
                $table->json('completion_questions')->nullable();
            }
            if (! Schema::hasColumn('program_milestones', 'coach_fee_per_session')) {
                $table->decimal('coach_fee_per_session', 12, 2)->nullable();
                $table->unsignedBigInteger('coach_order_id')->nullable();
            }
            if (! Schema::hasColumn('program_milestones', 'late_notified_at')) {
                $table->timestamp('late_notified_at')->nullable();
            }
            if (! Schema::hasColumn('program_milestones', 'not_chosen_at')) {
                $table->timestamp('not_chosen_at')->nullable();
            }
        });

        Schema::table('program_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('program_applications', 'award_option')) {
                $table->string('award_option', 20)->default('all');
            }
            if (! Schema::hasColumn('program_applications', 'award_choice')) {
                $table->string('award_choice', 20)->nullable();
            }
        });

        if (! Schema::hasColumn('milestone_completion_submissions', 'answers')) {
            Schema::table('milestone_completion_submissions', function (Blueprint $table) {
                $table->json('answers')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('milestone_completion_submissions', 'answers')) {
            Schema::table('milestone_completion_submissions', function (Blueprint $table) {
                $table->dropColumn('answers');
            });
        }

        $applicationColumns = array_values(array_filter(['award_option', 'award_choice'], fn ($c) => Schema::hasColumn('program_applications', $c)));
        if ($applicationColumns) {
            Schema::table('program_applications', function (Blueprint $table) use ($applicationColumns) {
                $table->dropColumn($applicationColumns);
            });
        }

        Schema::table('program_milestones', function (Blueprint $table) {
            if (Schema::hasColumn('program_milestones', 'milestone_type')) {
                $table->dropIndex('pm_milestone_type_idx');
            }
            if (Schema::hasColumn('program_milestones', 'coach_user_id')) {
                $table->dropIndex('pm_coach_user_idx');
            }
        });
        $milestoneColumns = array_values(array_filter(self::MILESTONE_COLUMNS, fn ($c) => Schema::hasColumn('program_milestones', $c)));
        if ($milestoneColumns) {
            Schema::table('program_milestones', function (Blueprint $table) use ($milestoneColumns) {
                $table->dropColumn($milestoneColumns);
            });
        }
    }
};
