<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial module: the pilot / proposal form is a private page. The basic website form opens an account for the
 * customer; the full answers are saved there (draft) and submitted. Adds to leads: the account behind the request,
 * who sent the form and when, the saved draft, and when the link was last emailed.
 */
return new class extends Migration
{
    private const COLUMNS = ['account_user_id', 'requested_by_user_id', 'draft', 'draft_saved_at', 'form_submitted_at', 'access_sent_at'];

    public function up(): void
    {
        Schema::table('commercial_leads', function (Blueprint $t) {
            $has = fn (string $c) => Schema::hasColumn('commercial_leads', $c);
            if (! $has('account_user_id')) $t->unsignedBigInteger('account_user_id')->nullable()->index('cl_account_user_idx');
            if (! $has('requested_by_user_id')) $t->unsignedBigInteger('requested_by_user_id')->nullable();
            if (! $has('draft')) $t->json('draft')->nullable();
            if (! $has('draft_saved_at')) $t->timestamp('draft_saved_at')->nullable();
            if (! $has('form_submitted_at')) $t->timestamp('form_submitted_at')->nullable();
            if (! $has('access_sent_at')) $t->timestamp('access_sent_at')->nullable();
        });

        // Requests from the earlier public 7-step form already carry every answer
        DB::table('commercial_leads')->whereNull('demo_request_id')->whereNull('form_submitted_at')->whereNotNull('qualification')
            ->update(['form_submitted_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('commercial_leads', function (Blueprint $t) {
            $t->dropIndex('cl_account_user_idx');
        });
        Schema::table('commercial_leads', function (Blueprint $t) {
            $t->dropColumn(self::COLUMNS);
        });
    }
};
