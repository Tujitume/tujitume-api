<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Video guides (owner 2026-12-15): short how-to videos per part of the app ("how do I set up funding?"). Admin adds
 * them (Admin › Video guides); every portal lists its own on its Video guides page, a screen links to its section
 * (?topic=program.funding_setup) and Amari offers "Watch a video" next to "Guide me". topic is a value of the
 * video_guide_topics list in config/options.php; its meta says which portals show it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('video_guides')) return;

        Schema::create('video_guides', function (Blueprint $table) {
            $table->id();
            $table->string('topic', 80)->index();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->string('video_url', 500);
            $table->string('thumbnail_url', 500)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('language', 5)->default('en');
            $table->integer('sort_order')->default(0);
            $table->boolean('is_published')->default(false)->index();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('created_by_admin_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_guides');
    }
};
