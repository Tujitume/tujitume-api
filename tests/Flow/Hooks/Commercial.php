<?php

namespace Tests\Flow\Hooks;

use Illuminate\Support\Facades\DB;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\Placeholders;
use Tests\Flow\Support\FakeLlmState;

/** Helpers for the S13 stages (`do: php`): reading commercial state and scripting the fake AI provider. */
class Commercial
{
    /**
     * Make the fake AI provider fail the next call(s) for one application (args: ref e.g. APP-001, kind
     * server_error | rate_limited | quota_exhausted | auth_error, times). There is no API for this: it scripts the fake.
     */
    public function armAiError(Context $ctx, array $args, Placeholders $ph): array
    {
        FakeLlmState::armError((string) $args['ref'], (string) ($args['kind'] ?? 'server_error'), (int) ($args['times'] ?? 1));

        return ['armed' => $args['ref']];
    }

    /** What the fake provider was asked for one application since the run began (args: ref). */
    public function aiCalls(Context $ctx, array $args, Placeholders $ph): array
    {
        $calls = array_values(array_filter(FakeLlmState::calls(), fn ($c) => ($c['ref'] ?? null) === $args['ref']));

        return ['count' => count($calls), 'results' => array_column($calls, 'result'), 'kinds' => array_column($calls, 'kind')];
    }

    /** Issued (unpaid) invoices of a contract, oldest first (args: contract_id): {items: [{key, id, total_minor}], count}. */
    public function issuedInvoices(Context $ctx, array $args, Placeholders $ph): array
    {
        $rows = DB::table('commercial_invoices')->where('contract_id', (int) $args['contract_id'])->where('status', 'issued')
            ->orderBy('period_start')->orderBy('id')->get(['id', 'total_minor', 'kind', 'period_start']);

        return [
            'items' => $rows->map(fn ($r) => ['key' => 'INV-'.$r->id, 'id' => (int) $r->id, 'total_minor' => (int) $r->total_minor, 'kind' => $r->kind])->all(),
            'count' => $rows->count(),
        ];
    }

    /** Credit position of a contract (args: contract_id): balance row, allotments by source, ledger sums, alerts sent. */
    public function credits(Context $ctx, array $args, Placeholders $ph): array
    {
        $id = (int) $args['contract_id'];
        $balance = DB::table('commercial_balances')->where('contract_id', $id)->first();
        $live = DB::table('commercial_credit_allotments')->where('contract_id', $id)->whereNull('expired_at')->where('expires_at', '>', now())->get();

        return [
            'available' => (float) ($balance->available ?? 0),
            'reserved' => (float) ($balance->reserved ?? 0),
            'live_allotments' => $live->count(),
            'live_total' => (float) $live->sum('credits_total'),
            'live_remaining' => (float) $live->sum('credits_remaining'),
            'consumed' => -1 * (float) DB::table('commercial_credit_ledger')->where('contract_id', $id)->where('entry_type', 'consume')->sum('credits'),
            // usage alerts (70/85/100) and the other once-only notices (credits used up, round paused) kept in the same table;
            // the pilot price reminders (period_key "discount", S04/S05) are left out
            'alerts' => DB::table('commercial_alerts_sent')->where('contract_id', $id)->where('alert', 'like', 'threshold_%')->orderBy('id')->get(['period_key', 'alert'])
                ->map(fn ($a) => $a->period_key.':'.$a->alert)->all(),
            'notices' => DB::table('commercial_alerts_sent')->where('contract_id', $id)->where('alert', 'not like', 'threshold_%')->where('period_key', '!=', 'discount')->orderBy('id')->get(['period_key', 'alert'])
                ->map(fn ($a) => $a->period_key.':'.$a->alert)->all(),
            'open_requests' => DB::table('commercial_continuation_requests')->where('contract_id', $id)->where('status', 'open')->count(),
        ];
    }

    /** Status and class counts of the review usage events of one program (args: program_id). */
    public function reviewUsage(Context $ctx, array $args, Placeholders $ph): array
    {
        $rows = DB::table('commercial_usage_events')->where('program_id', (int) $args['program_id'])->where('action_type', 'application_review')->orderBy('id')->get();

        return [
            'events' => $rows->count(),
            'customer' => $rows->where('usage_class', 'customer')->count(),
            'failure' => $rows->where('usage_class', 'failure')->count(),
            'failure_credits' => (float) $rows->where('usage_class', 'failure')->sum('credits_charged'),
            'failure_cost_micros' => (int) $rows->where('usage_class', 'failure')->sum('loaded_cost_micros'),
            'customer_credits' => (float) $rows->where('usage_class', 'customer')->sum('credits_charged'),
            'page_credits' => (float) DB::table('commercial_usage_events')->where('program_id', (int) $args['program_id'])->where('action_type', '!=', 'application_review')->sum('credits_charged'),
            'page_events' => DB::table('commercial_usage_events')->where('program_id', (int) $args['program_id'])->where('action_type', '!=', 'application_review')->count(),
        ];
    }
}
