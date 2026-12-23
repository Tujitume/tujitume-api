<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Program Library (program expansion, Phase 6): folders, categories, items with tags and versions, who each item is
 * shared with, acknowledgements, and view/download analytics. Files themselves live in Secure Files (stored_file_id).
 * Additive: nothing existing changes. docs/program-expansion/PHASE6_DESIGN.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_folders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'parent_id']);
            $table->index(['organization_id', 'program_id']);
        });

        Schema::create('library_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('name', 80);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'name']);
        });

        Schema::create('library_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->unsignedBigInteger('folder_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('type', 20);                       // document | video | link | image | template | form | policy | training | recording | faq
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->longText('body')->nullable();             // a FAQ's answer
            $table->string('status', 20)->default('draft');   // draft | pending_approval | scheduled | published | expired | archived
            $table->timestamp('publish_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->boolean('allow_download')->default(true);
            $table->boolean('required_reading')->default(false);
            $table->boolean('requires_acknowledgement')->default(false);
            $table->unsignedInteger('ack_from_version')->default(1); // acknowledgements of this version or later count
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->unsignedInteger('version_count')->default(0);
            $table->unsignedBigInteger('approval_request_id')->nullable();
            $table->string('review_note', 1000)->nullable();  // the last rejection or return reason
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'program_id']);
            $table->index(['organization_id', 'folder_id']);
            $table->index(['status', 'publish_at']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('library_item_tags', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('library_item_id');
            $table->unsignedBigInteger('organization_id');
            $table->string('tag', 40);

            $table->unique(['library_item_id', 'tag']);
            $table->index(['organization_id', 'tag']);
        });

        Schema::create('library_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('library_item_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedInteger('number');
            $table->string('kind', 10);                        // file | url
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->string('url', 1000)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->string('mime', 150)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->string('note', 500)->nullable();
            $table->string('status', 20)->default('ready');   // pending_scan | ready | infected | failed
            $table->unsignedInteger('restored_from')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['library_item_id', 'number']);
            $table->index('stored_file_id');
        });

        Schema::create('library_audiences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('library_item_id');
            $table->unsignedBigInteger('organization_id');
            $table->string('type', 20);                        // organization | cohort | participants | coaches | trainers | role | user
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('effect', 10)->default('include');  // include | exclude (a person whose access was revoked)
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['library_item_id', 'effect']);
            $table->index(['type', 'target_id']);
            $table->index(['organization_id', 'type']);
        });

        Schema::create('library_acknowledgements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('library_item_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('version');
            $table->timestamp('acknowledged_at');

            $table->unique(['library_item_id', 'user_id', 'version'], 'library_ack_item_user_version_unique');
            $table->index(['user_id', 'library_item_id']);
        });

        Schema::create('library_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('library_item_id');
            $table->unsignedInteger('version')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->string('event', 10);                       // view | download
            $table->string('audience', 20)->nullable();        // how the person matched (staff for a preview)
            $table->timestamp('created_at')->nullable();

            $table->index(['library_item_id', 'event']);
            $table->index(['user_id', 'library_item_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_events');
        Schema::dropIfExists('library_acknowledgements');
        Schema::dropIfExists('library_audiences');
        Schema::dropIfExists('library_versions');
        Schema::dropIfExists('library_item_tags');
        Schema::dropIfExists('library_items');
        Schema::dropIfExists('library_categories');
        Schema::dropIfExists('library_folders');
    }
};
