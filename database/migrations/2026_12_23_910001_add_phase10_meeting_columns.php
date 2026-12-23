<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Shared Meetings (program expansion, Phase 10B; module key "meetings"). Additive only:
 *   meetings   group_key (the rows of one meeting, one per invited person), length, place, the record it is linked to,
 *              who booked it, attendance, who cancelled and why, reminders sent and a sequence for calendar files;
 *   schedules  meeting_link (the default link for sessions booked in someone's Office Hours);
 *   messages   type and meeting_id (a meeting card in a chat).
 * Old rows get a group_key from today's grouping (host + title + link + date + time + created_at), in chunks, without a
 * transaction. Everything else keeps its defaults (30 minutes, online), so old meetings read exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            if (! Schema::hasColumn('meetings', 'group_key')) {
                $table->string('group_key', 36)->nullable()->index('meetings_group_key_idx');
            }
            if (! Schema::hasColumn('meetings', 'duration_minutes')) {
                $table->unsignedSmallInteger('duration_minutes')->default(30);
            }
            if (! Schema::hasColumn('meetings', 'place_type')) {
                $table->string('place_type', 20)->default('online');
            }
            if (! Schema::hasColumn('meetings', 'location_address')) {
                $table->string('location_address', 500)->nullable();
                $table->decimal('location_lat', 10, 7)->nullable();
                $table->decimal('location_lng', 10, 7)->nullable();
            }
            if (! Schema::hasColumn('meetings', 'linkable_type')) {
                $table->string('linkable_type', 40)->nullable();
                $table->unsignedBigInteger('linkable_id')->nullable();
                $table->index(['linkable_type', 'linkable_id'], 'meetings_linkable_idx');
            }
            if (! Schema::hasColumn('meetings', 'organization_id')) {
                $table->unsignedBigInteger('organization_id')->nullable()->index('meetings_org_idx');
                $table->unsignedBigInteger('program_id')->nullable();
                $table->unsignedBigInteger('application_id')->nullable();
            }
            if (! Schema::hasColumn('meetings', 'booked_by')) {
                $table->unsignedBigInteger('booked_by')->nullable();
            }
            if (! Schema::hasColumn('meetings', 'attendance')) {
                $table->string('attendance', 20)->nullable();
                $table->string('attendance_note', 500)->nullable();
                $table->dateTime('attendance_marked_at')->nullable();
                $table->unsignedBigInteger('attendance_marked_by')->nullable();
            }
            if (! Schema::hasColumn('meetings', 'cancelled_by')) {
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->dateTime('cancelled_at')->nullable();
                $table->string('cancel_reason', 500)->nullable();
            }
            if (! Schema::hasColumn('meetings', 'reminders_sent')) {
                $table->unsignedTinyInteger('reminders_sent')->default(0);
            }
            if (! Schema::hasColumn('meetings', 'sequence')) {
                $table->unsignedInteger('sequence')->default(0);
            }
        });

        if (! Schema::hasColumn('schedules', 'meeting_link')) {
            Schema::table('schedules', function (Blueprint $table) {
                $table->string('meeting_link', 200)->nullable();
            });
        }

        Schema::table('messages', function (Blueprint $table) {
            if (! Schema::hasColumn('messages', 'type')) {
                $table->string('type', 20)->default('text');
            }
            if (! Schema::hasColumn('messages', 'meeting_id')) {
                $table->unsignedBigInteger('meeting_id')->nullable()->index('messages_meeting_idx');
            }
        });

        $this->backfillGroupKeys();
    }

    /** One uuid per meeting of today's grouping; a group split over two chunks keeps the key it got first */
    private function backfillGroupKeys(): void
    {
        $keys = [];
        DB::table('meetings')->whereNull('group_key')->orderBy('id')
            ->chunkById(500, function ($rows) use (&$keys) {
                foreach ($rows as $row) {
                    $legacy = implode('|', [$row->host_id, $row->title, $row->link, $row->date, $row->time, $row->created_at]);
                    if (isset($keys[$legacy])) {
                        continue;
                    }
                    $keys[$legacy] = (string) Str::uuid();
                    $query = DB::table('meetings')->whereNull('group_key')->where('host_id', $row->host_id)
                        ->where('link', $row->link)->where('date', $row->date)->where('time', $row->time);
                    $row->title === null ? $query->whereNull('title') : $query->where('title', $row->title);
                    $row->created_at === null ? $query->whereNull('created_at') : $query->where('created_at', $row->created_at);
                    $query->update(['group_key' => $keys[$legacy]]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            if (Schema::hasColumn('messages', 'meeting_id')) {
                $table->dropIndex('messages_meeting_idx');
                $table->dropColumn('meeting_id');
            }
            if (Schema::hasColumn('messages', 'type')) {
                $table->dropColumn('type');
            }
        });

        if (Schema::hasColumn('schedules', 'meeting_link')) {
            Schema::table('schedules', function (Blueprint $table) {
                $table->dropColumn('meeting_link');
            });
        }

        Schema::table('meetings', function (Blueprint $table) {
            if (Schema::hasColumn('meetings', 'group_key')) {
                $table->dropIndex('meetings_group_key_idx');
            }
            if (Schema::hasColumn('meetings', 'linkable_type')) {
                $table->dropIndex('meetings_linkable_idx');
            }
            if (Schema::hasColumn('meetings', 'organization_id')) {
                $table->dropIndex('meetings_org_idx');
            }
        });

        $columns = array_values(array_filter([
            'group_key', 'duration_minutes', 'place_type', 'location_address', 'location_lat', 'location_lng',
            'linkable_type', 'linkable_id', 'organization_id', 'program_id', 'application_id', 'booked_by',
            'attendance', 'attendance_note', 'attendance_marked_at', 'attendance_marked_by',
            'cancelled_by', 'cancelled_at', 'cancel_reason', 'reminders_sent', 'sequence',
        ], fn ($column) => Schema::hasColumn('meetings', $column)));
        if ($columns) {
            Schema::table('meetings', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
