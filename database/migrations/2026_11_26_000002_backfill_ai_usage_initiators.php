<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_usage_logs') || ! Schema::hasColumn('ai_usage_logs', 'evaluation_run_id')
            || ! Schema::hasColumn('application_ai_reviews', 'initiated_by_user_id')) {
            return;
        }

        // Recover only attribution already stored on the matching review. Never infer it from the applicant or worker.
        DB::table('ai_usage_logs')
            ->whereNull('user_id')
            ->whereNotNull('evaluation_run_id')
            ->whereIn('evaluation_run_id', DB::table('application_ai_reviews')->select('id')->whereNotNull('initiated_by_user_id'))
            ->update(['user_id' => DB::raw('(SELECT initiated_by_user_id FROM application_ai_reviews WHERE application_ai_reviews.id = ai_usage_logs.evaluation_run_id)')]);
    }

    public function down(): void
    {
        // Attribution is a data repair; rolling it back would discard recovered user IDs.
    }
};
