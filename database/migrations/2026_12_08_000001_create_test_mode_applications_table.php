<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Test Mode: the applications the generator made (Admin › Test Mode). Kept so the generator can submit them in later
 * rounds and so their real AI review cost can be read against their size (files, pages, text).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('test_mode_applications')) return;

        Schema::create('test_mode_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('program_applications')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('program_id')->index();
            $table->unsignedBigInteger('round_id')->nullable();
            $table->string('profile', 10);
            $table->unsignedInteger('files_count')->default(0);
            $table->unsignedInteger('pages_count')->default(0);
            $table->unsignedInteger('text_chars')->default(0);
            $table->string('batch', 40)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique('application_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_mode_applications');
    }
};
