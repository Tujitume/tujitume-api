<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Access additions (program expansion, Phase 10A; the access engine's switch). Additive only:
 *   access_roles.status          active | inactive (an inactive custom role gives nothing; system roles stay active)
 *   member_profiles              a member's biography in their organization
 *   access_role_profile_fields   extra profile fields a role defines (custom roles, or a system role per organization)
 *   member_profile_values        the answers: expertise tags (access_role_id null) and role fields, one row per list item
 * No JSON queries (D-007): list values are plain rows; a select field's options are kept as text and never queried.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('access_roles', 'status')) {
            Schema::table('access_roles', function (Blueprint $table) {
                $table->string('status', 20)->default('active');
            });
        }

        if (! Schema::hasTable('member_profiles')) {
            Schema::create('member_profiles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('user_id');
                $table->text('biography')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['organization_id', 'user_id'], 'member_profiles_org_user_uq');
            });
        }

        if (! Schema::hasTable('access_role_profile_fields')) {
            Schema::create('access_role_profile_fields', function (Blueprint $table) {
                $table->id();
                // The organization the field belongs to (a system role's fields are set per organization)
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('access_role_id');
                $table->string('key', 60);
                $table->string('label', 120);
                $table->string('type', 20)->default('text'); // text | long_text | list | select
                $table->text('options')->nullable();        // a select field's choices (JSON text, read only in PHP)
                $table->boolean('required')->default(false);
                $table->unsignedInteger('sort')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['organization_id', 'access_role_id', 'key'], 'arpf_org_role_key_uq');
            });
        }

        if (! Schema::hasTable('member_profile_values')) {
            Schema::create('member_profile_values', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('user_id');
                // null: the person's own expertise tags; else the role whose field this answers
                $table->unsignedBigInteger('access_role_id')->nullable();
                $table->string('field_key', 60);
                $table->text('value');
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();

                $table->index(['organization_id', 'user_id'], 'mpv_org_user_idx');
                $table->index(['organization_id', 'access_role_id', 'field_key'], 'mpv_org_role_key_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('member_profile_values');
        Schema::dropIfExists('access_role_profile_fields');
        Schema::dropIfExists('member_profiles');
        if (Schema::hasColumn('access_roles', 'status')) {
            Schema::table('access_roles', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }
    }
};
