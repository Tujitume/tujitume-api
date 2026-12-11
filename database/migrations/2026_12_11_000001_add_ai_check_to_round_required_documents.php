<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the AI made of a required document: verified (it is what it says, for this applicant), flagged (a person should
 * look: the reason says why) or unreadable. A person's verify / reject always stands over the AI's answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('round_required_documents', function (Blueprint $table) {
            if (! Schema::hasColumn('round_required_documents', 'ai_verdict')) $table->string('ai_verdict', 20)->nullable()->after('verified_by');
            if (! Schema::hasColumn('round_required_documents', 'ai_reason')) $table->text('ai_reason')->nullable()->after('ai_verdict');
            if (! Schema::hasColumn('round_required_documents', 'ai_checked_at')) $table->timestamp('ai_checked_at')->nullable()->after('ai_reason');
            if (! Schema::hasColumn('round_required_documents', 'ai_file_hash')) $table->string('ai_file_hash', 64)->nullable()->after('ai_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('round_required_documents', function (Blueprint $table) {
            foreach (['ai_verdict', 'ai_reason', 'ai_checked_at', 'ai_file_hash'] as $column) {
                if (Schema::hasColumn('round_required_documents', $column)) $table->dropColumn($column);
            }
        });
    }
};
