<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Group messaging and file sharing (program expansion, Phase 7): groups and channels, their members (owners,
 * moderators), messages with threads, mentions, pins and read receipts, attachments (stored by SecureFiles) and each
 * organization's retention and file settings. Additive: one-to-one messages (messages table) are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->string('kind', 20)->default('private');      // private | program | cohort
            $table->string('channel_key', 60)->nullable();       // program:{id} | cohort:{id} (automatic channels)
            $table->string('audience', 20)->default('mixed');    // mixed | staff | participants | trainers
            $table->string('posting', 20)->default('everyone');  // everyone | moderators (announcement-only)
            $table->string('status', 20)->default('active');     // active | archived
            $table->string('name', 120);
            $table->string('description', 1000)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('channel_key', 'message_groups_channel_key_unique');
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'program_id']);
        });

        Schema::create('message_group_members', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role', 20)->default('member');          // owner | moderator | member
            $table->string('member_type', 20)->default('participant'); // staff | participant | coach | trainer
            $table->string('source', 20)->default('manual');        // manual | cohort | program
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();               // null: still a member
            $table->string('left_reason', 40)->nullable();          // left | removed | left_cohort | access_ended | group_deleted
            $table->unsignedBigInteger('added_by')->nullable();
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            $table->timestamp('last_read_at')->nullable();
            $table->timestamp('muted_until')->nullable();
            $table->timestamps();

            $table->unique(['group_id', 'user_id'], 'message_group_members_group_user_unique');
            $table->index(['user_id', 'left_at']);
            $table->foreign('group_id')->references('id')->on('message_groups')->cascadeOnDelete();
        });

        Schema::create('message_group_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();    // the thread's first message
            $table->text('body')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('removed_at')->nullable();             // soft delete: "message removed"
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamp('body_wiped_at')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->unsignedBigInteger('pinned_by')->nullable();
            $table->unsignedInteger('reply_count')->default(0);
            $table->timestamp('last_reply_at')->nullable();
            $table->timestamps();

            $table->index(['group_id', 'parent_id', 'id']);
            $table->index(['organization_id', 'created_at']);
            $table->foreign('group_id')->references('id')->on('message_groups')->cascadeOnDelete();
        });

        Schema::create('message_group_mentions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('message_id');
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['message_id', 'user_id'], 'message_group_mentions_message_user_unique');
            $table->index(['user_id', 'group_id']);
            $table->foreign('message_id')->references('id')->on('message_group_messages')->cascadeOnDelete();
        });

        Schema::create('message_group_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('message_id')->nullable();   // null until the message is posted
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('kind', 20)->default('document');        // image | video | document
            $table->string('name', 255);
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('status', 20)->default('pending_scan');  // pending_scan | clean | infected | failed
            $table->timestamps();

            $table->index(['group_id', 'message_id']);
            $table->index('stored_file_id');
            $table->foreign('group_id')->references('id')->on('message_groups')->cascadeOnDelete();
        });

        Schema::create('message_group_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->unique();
            $table->unsignedSmallInteger('retention_months')->default(24);
            $table->boolean('auto_channels')->default(true);
            $table->unsignedSmallInteger('max_file_mb')->default(25);
            $table->string('allowed_kinds', 100)->default('image,video,document');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_group_settings');
        Schema::dropIfExists('message_group_attachments');
        Schema::dropIfExists('message_group_mentions');
        Schema::dropIfExists('message_group_messages');
        Schema::dropIfExists('message_group_members');
        Schema::dropIfExists('message_groups');
    }
};
