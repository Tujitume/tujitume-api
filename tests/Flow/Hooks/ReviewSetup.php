<?php

namespace Tests\Flow\Hooks;

use App\Models\Auth\User;
use Illuminate\Support\Facades\DB;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\MissingValue;
use Tests\Flow\Runner\Placeholders;
use Tests\Flow\Support\Refs;

/**
 * Round 2 review set-up that the product cannot do over HTTP today (each use is a logged workaround, see DECISIONS.md).
 * Called from the spec with `do: php`.
 */
class ReviewSetup
{
    /**
     * Workaround for F-500: load-balanced distribution only runs inside "accept". The coaches accepted in S2, before
     * any application existed, so Round 2 applications were never dealt. This puts the given coaches back to
     * "pending" (pivot and order) so they can accept again over HTTP, which is what a coach accepting late would do.
     * args: round_id, actors (dataset keys).
     */
    public function reopenAcceptance(Context $ctx, array $args, Placeholders $ph): array
    {
        $roundId = (int) ($args['round_id'] ?? 0);
        $ids = [];
        foreach ((array) ($args['actors'] ?? []) as $key) {
            $email = $ctx->dataset['accounts'][$key]['email'] ?? null;
            $user = $email ? User::where('email', $email)->first() : null;
            if (! $user) {
                throw new MissingValue("no account for {$key}");
            }
            $ids[] = $user->id;
        }
        if (! $roundId || ! $ids) {
            throw new MissingValue('round_id and actors are required');
        }
        $pivots = DB::table('round_reviewers')->where('round_id', $roundId)->whereIn('user_id', $ids)->where('acceptance_status', 'accepted')
            ->update(['acceptance_status' => 'pending', 'queue_position' => null, 'accepted_at' => null, 'updated_at' => now()]);
        $orders = DB::table('reviewer_orders')->where('round_id', $roundId)->whereIn('reviewer_id', $ids)->where('order_type', 'round_review')
            ->update(['acceptance_status' => 'pending', 'updated_at' => now()]);

        return ['pivots' => $pivots, 'orders' => $orders];
    }

    /**
     * Who holds each application in a round, as dataset account keys (args: round_id, app_id).
     * Returns {actor, reviewer_id, count}.
     */
    public function assignee(Context $ctx, array $args, Placeholders $ph): array
    {
        $rows = DB::table('reviewer_application_assignments')->where('round_id', (int) $args['round_id'])
            ->where('application_id', (int) $args['app_id'])->pluck('reviewer_id')->all();
        $actor = null;
        if ($rows) {
            $email = User::whereKey($rows[0])->value('email');
            foreach ($ctx->dataset['accounts'] as $key => $def) {
                if (strcasecmp($def['email'] ?? '', (string) $email) === 0) {
                    $actor = $key;
                }
            }
        }

        return ['actor' => $actor, 'reviewer_id' => $rows[0] ?? null, 'count' => count($rows)];
    }

    /**
     * Applications per coach in a round: {rev_a: 3, rev_b: 3, rev_c: 1, spread: 2, total: 7} (args: round_id).
     */
    public function split(Context $ctx, array $args, Placeholders $ph): array
    {
        $rows = DB::table('reviewer_application_assignments')->where('round_id', (int) $args['round_id'])->orderBy('application_id')->get();
        // application id → dataset key (APP-001…) from the captured refs app.APP-001.id
        $keys = [];
        foreach (Refs::all() as $name => $value) {
            if (preg_match('/^app\.(APP-\d+)\.id$/', $name, $m)) {
                $keys[(int) $value] = $m[1];
            }
        }
        $out = [];
        $apps = [];
        foreach ((array) ($args['actors'] ?? []) as $key) {
            $id = User::where('email', $ctx->dataset['accounts'][$key]['email'] ?? '')->value('id');
            $mine = $rows->where('reviewer_id', $id);
            $out[$key] = $mine->count();
            $apps[$key] = $mine->map(fn ($r) => $keys[(int) $r->application_id] ?? (string) $r->application_id)->values()->all();
        }
        $values = array_values($out) ?: [0];

        return $out + ['spread' => max($values) - min($values), 'total' => $rows->count(), 'apps' => $apps];
    }

    /**
     * S5.3: the AI credits one program used (args: program_id). Review and page credits, the ledger entries of the
     * contract, usage classes, free-tier flags, raw cost, the period usage the alerts are based on and the alerts sent.
     */
    public function credits(Context $ctx, array $args, Placeholders $ph): array
    {
        $events = DB::table('commercial_usage_events')->where('program_id', (int) $args['program_id'])->get();
        $reviews = $events->where('action_type', 'application_review');
        $pages = $events->where('action_type', 'document_analysis');
        $contractId = (int) ($events->first()->contract_id ?? 0);
        $ledger = DB::table('commercial_credit_ledger')->where('contract_id', $contractId)
            ->select('entry_type', DB::raw('count(*) as n'))->groupBy('entry_type')->pluck('n', 'entry_type')->map(fn ($n) => (int) $n)->all();
        $usage = [];
        if ($contract = \App\Modules\Commercial\Models\Contract::find($contractId)) {
            $usage = (new \App\Modules\Commercial\Credits\ThresholdAlerts())->usage($contract);
        }

        return [
            'review_events' => $reviews->count(),
            'review_credits' => (float) $reviews->sum('credits_charged'),
            'page_events' => $pages->count(),
            'pages' => (int) $pages->sum('pages'),
            'page_credits' => (float) $pages->sum('credits_charged'),
            'total_credits' => (float) $events->sum('credits_charged'),
            'two_credits_per_page' => (float) $pages->sum('credits_charged') === 2.0 * (int) $pages->sum('pages'),
            'classes' => $events->pluck('usage_class')->unique()->values()->all(),
            'free_tier_all' => $events->every(fn ($e) => (bool) $e->free_tier),
            'raw_cost_micros' => (int) $events->sum('direct_cost_micros'),
            'ledger' => $ledger,
            'period_total' => (float) ($usage['total'] ?? 0),
            'period_used' => (float) ($usage['used'] ?? 0),
            // credit alerts only: the pilot price reminders (period_key "discount", sent in S04/S05) share the table
            'alerts' => DB::table('commercial_alerts_sent')->where('contract_id', $contractId)->where('period_key', '!=', 'discount')->orderBy('id')->pluck('alert')->all(),
        ];
    }

    /**
     * NEG-13 set-up: drain or refill the program wallet (args: program_id, balance). There is no withdraw-from-program
     * endpoint, so the balance is set directly; the previous value is returned for the restore step.
     */
    public function setProgramWalletBalance(Context $ctx, array $args, Placeholders $ph): array
    {
        $wallet = DB::table('program_wallets')->where('program_id', (int) $args['program_id'])->whereNull('application_id')->first();
        if (! $wallet) {
            throw new MissingValue('the program has no wallet');
        }
        DB::table('program_wallets')->where('id', $wallet->id)->update(['balance' => $args['balance'], 'updated_at' => now()]);

        return ['previous' => (float) $wallet->balance, 'balance' => (float) $args['balance']];
    }
}
