<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Settings > Time format: times read 14:30 (24h, the default) or 2:30 PM (12h). Display only: the API keeps H:i. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('user_settings', 'time_format')) {
            return;
        }
        Schema::table('user_settings', function (Blueprint $table) {
            $table->string('time_format', 4)->default('24h')->after('date_format');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('user_settings', 'time_format')) {
            Schema::table('user_settings', function (Blueprint $table) {
                $table->dropColumn('time_format');
            });
        }
    }
};
