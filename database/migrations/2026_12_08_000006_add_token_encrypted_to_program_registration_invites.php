<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The sign-up link can be shown again on the paid invoice page until the account is made (only the hash was kept). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('program_registration_invites', function (Blueprint $table) {
            $table->text('token_encrypted')->nullable()->after('token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('program_registration_invites', function (Blueprint $table) {
            $table->dropColumn('token_encrypted');
        });
    }
};
