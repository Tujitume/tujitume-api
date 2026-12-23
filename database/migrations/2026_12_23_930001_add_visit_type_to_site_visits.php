<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Online site visits (program expansion, Phase 10D): a visit is in person (the default, as today) or online, has a
 * start time, time zone and length, the officer's meeting link, the group key of the meeting booked for it, and who
 * cancelled it (the owner's new cancel action), when and why. Every existing visit stays in person with no time and
 * no meeting, so nothing existing changes. The fields are used only while the meetings module is on for the program's
 * organization.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('m_e_site_visits', function (Blueprint $table) {
            if (! Schema::hasColumn('m_e_site_visits', 'visit_type')) {
                $table->string('visit_type', 20)->default('in_person');
            }
            if (! Schema::hasColumn('m_e_site_visits', 'start_time')) {
                $table->string('start_time', 5)->nullable();
            }
            if (! Schema::hasColumn('m_e_site_visits', 'timezone')) {
                $table->string('timezone', 64)->nullable();
            }
            if (! Schema::hasColumn('m_e_site_visits', 'duration_minutes')) {
                $table->unsignedSmallInteger('duration_minutes')->default(60);
            }
            if (! Schema::hasColumn('m_e_site_visits', 'meeting_link')) {
                $table->string('meeting_link', 500)->nullable();
            }
            if (! Schema::hasColumn('m_e_site_visits', 'meeting_group_key')) {
                $table->string('meeting_group_key', 36)->nullable();
                $table->index('meeting_group_key', 'mesv_meeting_group_idx');
            }
            // The program owner cancelling a visit (a new owner action): who, when and why
            if (! Schema::hasColumn('m_e_site_visits', 'cancelled_at')) {
                $table->dateTime('cancelled_at')->nullable();
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->string('cancel_reason', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('m_e_site_visits', 'meeting_group_key')) {
            Schema::table('m_e_site_visits', function (Blueprint $table) {
                $table->dropIndex('mesv_meeting_group_idx');
            });
        }
        $columns = array_values(array_filter(
            [
                'visit_type', 'start_time', 'timezone', 'duration_minutes', 'meeting_link', 'meeting_group_key',
                'cancelled_at', 'cancelled_by', 'cancel_reason',
            ],
            fn ($column) => Schema::hasColumn('m_e_site_visits', $column)
        ));
        if ($columns) {
            Schema::table('m_e_site_visits', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
