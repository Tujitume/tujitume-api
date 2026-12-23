<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Round activities (program expansion, Phase 4): a round has an activity type. Every existing round, and every round
 * made by today's endpoints, is an application form (the default), so nothing existing changes. The field is shown only
 * while the calendar module is on (CalendarServiceProvider).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('program_rounds', 'activity_type')) {
            Schema::table('program_rounds', function (Blueprint $table) {
                $table->string('activity_type', 40)->nullable()->default('application_form');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('program_rounds', 'activity_type')) {
            Schema::table('program_rounds', function (Blueprint $table) {
                $table->dropColumn('activity_type');
            });
        }
    }
};
