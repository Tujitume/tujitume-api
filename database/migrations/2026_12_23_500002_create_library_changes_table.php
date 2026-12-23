<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Program Library (Phase 6, D-081): a change to a published item's material content (its title or FAQ text, a new
 * file or link version, a new audience) waits here for approval while an approval template covers library.publish;
 * the live content keeps being served until it is approved. Additive: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('library_item_id');
            $table->string('kind', 20);                              // content | version | audiences
            $table->json('payload')->nullable();                     // content: title, body; version: ask_again; audiences: add, restore
            $table->unsignedBigInteger('library_version_id')->nullable();
            $table->string('status', 20)->default('pending_approval'); // pending_approval | approved | rejected | returned | cancelled
            $table->unsignedBigInteger('approval_request_id')->nullable();
            $table->string('review_note', 1000)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['library_item_id', 'status']);
            $table->index('library_version_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_changes');
    }
};
