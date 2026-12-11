<?php

use App\Models\Organizations\OrganizationAuditLog;
use App\Service\Organization\AuditReadable;
use App\Service\Organization\OrganizationAudit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The audit log tells the story of a program or an application, not of one database row: each entry keeps the
 * program and the application it belongs to, so "What has happened so far" for Duka Hub shows that it applied, its
 * documents, its answers and its checks, and for a program its rounds, questions and the applications it received.
 * Entries logged before this are filled in from the records they name.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_audit_logs') || Schema::hasColumn('organization_audit_logs', 'application_id')) {
            return;
        }

        Schema::table('organization_audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('program_id')->nullable()->after('subject_label');
            $table->unsignedBigInteger('application_id')->nullable()->after('program_id');
            $table->index(['organization_id', 'program_id', 'created_at'], 'org_audit_program_story');
            $table->index(['organization_id', 'application_id', 'created_at'], 'org_audit_application_story');
        });

        OrganizationAuditLog::query()->whereIn('subject_type', OrganizationAudit::storyTypes())->orderBy('id')
            ->chunkById(300, function ($logs) {
                $readable = (new AuditReadable)->describe($logs);
                foreach ($logs as $log) {
                    $story = $readable[$log->id] ?? [];
                    if (($story['program_id'] ?? null) || ($story['application_id'] ?? null)) {
                        OrganizationAuditLog::query()->whereKey($log->id)->update([
                            'program_id' => $story['program_id'] ?? null,
                            'application_id' => $story['application_id'] ?? null,
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('organization_audit_logs', 'application_id')) {
            return;
        }
        Schema::table('organization_audit_logs', function (Blueprint $table) {
            $table->dropIndex('org_audit_program_story');
            $table->dropIndex('org_audit_application_story');
            $table->dropColumn(['program_id', 'application_id']);
        });
    }
};
