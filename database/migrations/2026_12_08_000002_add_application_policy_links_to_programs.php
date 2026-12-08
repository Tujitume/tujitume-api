<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->string('application_terms_url', 2048)->nullable();
            $table->string('application_terms_version', 120)->nullable();
            $table->string('privacy_notice_url', 2048)->nullable();
            $table->string('privacy_notice_version', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->dropColumn(['application_terms_url', 'application_terms_version', 'privacy_notice_url', 'privacy_notice_version']);
        });
    }
};
