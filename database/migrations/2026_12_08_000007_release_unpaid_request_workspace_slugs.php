<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Accounts opened by Request a Proposal / Start a Pilot own a workspace address only once their first invoice is paid
 * (owner, 2026-12-08). Those still unpaid give their name back and hold a placeholder; they get it (or a free one) on payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        $orgs = DB::table('organizations')->where('opened_by_request', true)->where('is_trial', false)
            ->whereNotExists(fn ($q) => $q->from('commercial_invoices')->whereColumn('commercial_invoices.organization_id', 'organizations.id')
                ->where('kind', 'first')->where('status', 'paid'))
            ->pluck('id');
        foreach (DB::table('workspaces')->whereIn('organization_id', $orgs)->where('slug', 'not like', 'request-%')->get(['id']) as $w) {
            $slug = 'request-'.Str::lower(Str::random(10));
            DB::table('workspaces')->where('id', $w->id)->update(['slug' => $slug, 'subdomain' => $slug]);
        }
    }

    public function down(): void
    {
        // The names are given out again on payment; nothing to restore
    }
};
