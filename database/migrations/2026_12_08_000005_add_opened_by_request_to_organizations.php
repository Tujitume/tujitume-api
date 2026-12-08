<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organizations opened by a "Request a Proposal" or "Start a Pilot" request (owner, 2026-12-08): they only see the
 * request form, outside the dashboard, until their first invoice is paid. Book a Demo accounts are not marked.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('organizations', 'opened_by_request')) {
            Schema::table('organizations', function (Blueprint $t) {
                $t->boolean('opened_by_request')->default(false);
            });
        }
        // Existing ones: the account a request opened (its owner is the request's account and the organization was
        // made with or after the request)
        if (! Schema::hasTable('commercial_leads')) return;
        $leads = DB::table('commercial_leads')->whereIn('source', ['start_pilot', 'request_proposal'])->whereNotNull('account_user_id')->get(['account_user_id', 'created_at']);
        foreach ($leads as $lead) {
            DB::table('organizations')->where('owner_user_id', $lead->account_user_id)->where(fn ($q) => $q->whereNull('is_trial')->orWhere('is_trial', false))
                ->where('created_at', '>=', \Carbon\Carbon::parse($lead->created_at)->subMinutes(2))->update(['opened_by_request' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('organizations', 'opened_by_request')) {
            Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn('opened_by_request'));
        }
    }
};
