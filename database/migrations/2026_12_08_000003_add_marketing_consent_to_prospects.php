<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->timestamp('consent_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->char('unsubscribe_token_hash', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->dropColumn(['consent_at', 'withdrawn_at', 'unsubscribe_token_hash']);
        });
    }
};
