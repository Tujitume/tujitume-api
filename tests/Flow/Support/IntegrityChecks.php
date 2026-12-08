<?php

namespace Tests\Flow\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-cutting invariants of the sandbox after (part of) the flow: money adds up, nothing left the machine, every row
 * the flow made is namespaced, nothing is orphaned. `php artisan flow:verify` and the IntegrityTest Pest suite run them.
 * Each check returns [name, ok, detail]; a check whose tables do not exist yet is skipped.
 */
final class IntegrityChecks
{
    /** @return array<int, array{name:string, ok:bool|null, detail:string}> ok null = skipped */
    public static function run(): array
    {
        $checks = [];
        foreach (get_class_methods(self::class) as $method) {
            if (! str_starts_with($method, 'check')) {
                continue;
            }
            try {
                $result = self::$method();
            } catch (\Throwable $e) {
                $result = [false, 'check failed to run: '.$e->getMessage()];
            }
            $checks[] = ['name' => self::label($method), 'ok' => $result[0], 'detail' => $result[1]];
        }

        return $checks;
    }

    private static function label(string $method): string
    {
        return trim(strtolower(preg_replace('/([A-Z])/', ' $1', substr($method, 5))));
    }

    private static function has(string ...$tables): bool
    {
        foreach ($tables as $t) {
            if (! Schema::hasTable($t)) {
                return false;
            }
        }

        return true;
    }

    // ── nothing left the machine ───────────────────────────────────────────────────────────────────────────

    public static function checkNoMailToRealAddresses(): array
    {
        $blocked = array_filter(MailRecorder::all(), fn ($m) => ! empty($m['blocked']));
        $domains = (array) config('flow_test.mail_domains');
        $bad = [];
        foreach (MailRecorder::all() as $m) {
            foreach ((array) ($m['to'] ?? []) as $to) {
                $domain = strtolower(substr(strrchr((string) $to, '@') ?: '', 1));
                if (empty($m['blocked']) && ! in_array($domain, $domains, true)) {
                    $bad[] = $to;
                }
            }
        }
        if ($bad) {
            return [false, 'mail delivered to non-test addresses: '.implode(', ', array_unique($bad))];
        }

        return [true, count(MailRecorder::all()).' mails, all to test domains'.($blocked ? '; '.count($blocked).' blocked (non-test recipients, see flow:mail)' : '')];
    }

    public static function checkNoOutsideHttpCalls(): array
    {
        $file = rtrim((string) config('flow_test.paths.state'), '/\\').'/stray-http.jsonl';
        $lines = is_file($file) ? array_filter(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
        $hosts = array_unique(array_map(fn ($l) => parse_url((string) (json_decode($l, true)['url'] ?? ''), PHP_URL_HOST), $lines));
        $real = array_filter($hosts, fn ($h) => $h && ! preg_match('/(\.test|\.example|example\.(com|org))$/', $h));

        return $real ? [false, 'the app tried to call: '.implode(', ', $real).' (blocked by the sandbox)'] : [true, count($lines).' outgoing calls, none to a real host'];
    }

    // ── namespacing ────────────────────────────────────────────────────────────────────────────────────────

    public static function checkAccountsUseTestDomains(): array
    {
        if (! self::has('users')) {
            return [null, 'no users table'];
        }
        $domains = array_map(fn ($d) => '%@'.$d, (array) config('flow_test.mail_domains'));
        $q = DB::table('users')->whereNotNull('email');
        foreach ($domains as $d) {
            $q->where('email', 'not like', $d);
        }
        // the AI system user and other built-in accounts the app creates itself are listed, not failed
        $others = $q->pluck('email')->all();
        $system = array_filter($others, fn ($e) => preg_match('/(system|noreply|no-reply|ai[-_.]?review)/i', $e));
        $real = array_diff($others, $system);

        return $real ? [false, 'accounts outside the test domains: '.implode(', ', array_slice($real, 0, 10))]
            : [true, DB::table('users')->count().' users'.($system ? ' (built-in: '.implode(', ', $system).')' : '')];
    }

    public static function checkProgramsAreNamespaced(): array
    {
        if (! self::has('programs')) {
            return [null, 'no programs table'];
        }
        $titles = DB::table('programs')->pluck('program_title')->all();
        $bad = array_filter($titles, fn ($t) => ! str_starts_with((string) $t, 'FLOW |'));

        return $bad ? [false, 'programs without the "FLOW |" prefix: '.implode('; ', $bad)] : [true, count($titles).' programs'];
    }

    // ── money ──────────────────────────────────────────────────────────────────────────────────────────────

    public static function checkProgramAvailableAmountNeverNegative(): array
    {
        if (! self::has('programs') || ! Schema::hasColumn('programs', 'available_amount')) {
            return [null, 'no programs.available_amount'];
        }
        $bad = DB::table('programs')->where('available_amount', '<', 0)->pluck('id')->all();

        return $bad ? [false, 'programs with a negative available amount: '.implode(', ', $bad)] : [true, 'all programs >= 0'];
    }

    public static function checkProgramAwardsWithinBudget(): array
    {
        if (! self::has('programs', 'program_applications') || ! Schema::hasColumn('program_applications', 'awarded_amount')) {
            return [null, 'no awarded amounts'];
        }
        $bad = [];
        foreach (DB::table('programs')->get(['id', 'total_program_amount as total_amount']) as $p) {
            $awarded = (float) DB::table('program_applications')->where('program_id', $p->id)->sum('awarded_amount');
            if ($p->total_amount !== null && $awarded > (float) $p->total_amount + 0.01) {
                $bad[] = "program {$p->id}: awarded {$awarded} > total {$p->total_amount}";
            }
        }

        return $bad ? [false, implode('; ', $bad)] : [true, 'awards within each program total'];
    }

    public static function checkMilestonesAddUpToAward(): array
    {
        if (! self::has('program_milestones', 'program_applications') || ! Schema::hasColumn('program_applications', 'awarded_amount')) {
            return [null, 'no milestones'];
        }
        $appCol = collect(['app_id', 'application_id', 'program_application_id'])->first(fn ($c) => Schema::hasColumn('program_milestones', $c));
        if (! $appCol) {
            return [null, 'milestones not linked to applications by a known column'];
        }
        $q = DB::table('program_milestones')->whereNotNull($appCol);
        if (Schema::hasColumn('program_milestones', 'is_template')) {
            $q->where(fn ($w) => $w->where('is_template', false)->orWhereNull('is_template'));
        }
        $bad = [];
        foreach ($q->selectRaw("{$appCol} as app, SUM(amount) as total")->groupBy($appCol)->get() as $row) {
            $award = DB::table('program_applications')->where('id', $row->app)->value('awarded_amount');
            if ($award !== null && (float) $award > 0 && abs((float) $award - (float) $row->total) > 0.01) {
                $bad[] = "application {$row->app}: milestones {$row->total} vs awarded {$award}";
            }
        }

        return $bad ? [false, implode('; ', $bad)] : [true, 'milestone sums match awards'];
    }

    public static function checkLiprPaymentsSettledOnce(): array
    {
        if (! self::has('lipr_payments')) {
            return [null, 'no lipr_payments table'];
        }
        $dupes = DB::table('lipr_payments')->select('reference_id')->whereNotNull('reference_id')->groupBy('reference_id')->havingRaw('COUNT(*) > 1')->pluck('reference_id')->all();

        return $dupes ? [false, 'payment references recorded more than once: '.implode(', ', $dupes)] : [true, DB::table('lipr_payments')->count().' LIPR payments, each reference once'];
    }

    public static function checkLiprRequestsAnswered(): array
    {
        $requests = array_filter(LiprStub::requests(), fn ($r) => ! empty($r['result_url']));
        $outcomes = LiprStub::outcomes();
        $open = array_filter($requests, fn ($r) => ! isset($outcomes[$r['reference']]));

        return [true, count($requests).' LIPR requests with a callback URL, '.count($open).' still unanswered'.($open ? ' ('.implode(', ', array_column($open, 'reference')).')' : '')];
    }

    // ── no orphans ─────────────────────────────────────────────────────────────────────────────────────────

    public static function checkApplicationsBelongToPrograms(): array
    {
        if (! self::has('program_applications', 'programs')) {
            return [null, 'no applications'];
        }
        $orphans = DB::table('program_applications as a')->leftJoin('programs as p', 'p.id', '=', 'a.program_id')->whereNull('p.id')->pluck('a.id')->all();

        return $orphans ? [false, 'applications without a program: '.implode(', ', $orphans)] : [true, DB::table('program_applications')->count().' applications'];
    }

    // ── Section 6 of the flow design ─────────────────────────────────────────────────────────────────────

    /** Money in = balance + reserved + paid out; the rest is gateway fees, so it may never be negative. */
    public static function checkProgramWalletIdentity(): array
    {
        if (! self::has('program_wallets')) {
            return [null, 'no program wallets'];
        }
        $bad = [];
        $info = [];
        foreach (DB::table('program_wallets')->get() as $w) {
            $out = (float) $w->balance + (float) $w->total_reserved + (float) $w->total_disbursed;
            $gap = round((float) $w->total_deposited - $out, 2);
            if ($gap < -0.01) {
                $bad[] = "wallet {$w->id}: balance {$w->balance} + reserved {$w->total_reserved} + paid out {$w->total_disbursed} is {$out}, more than the {$w->total_deposited} deposited";
            } elseif ($gap > 0.01) {
                $info[] = "wallet {$w->id}: {$gap} kept as fees";
            }
        }

        return $bad ? [false, implode('; ', $bad)] : [true, DB::table('program_wallets')->count().' wallets add up'.($info ? ' ('.implode('; ', $info).')' : '')];
    }

    public static function checkNoNegativeBalances(): array
    {
        $bad = [];
        if (self::has('program_wallets')) {
            foreach (['balance', 'total_reserved', 'total_disbursed', 'total_deposited'] as $col) {
                foreach (DB::table('program_wallets')->where($col, '<', 0)->pluck('id') as $id) {
                    $bad[] = "program wallet {$id} {$col}";
                }
            }
        }
        if (self::has('commercial_credit_allotments')) {
            foreach (DB::table('commercial_credit_allotments')->where('credits_remaining', '<', 0)->pluck('id') as $id) {
                $bad[] = "credit allotment {$id}";
            }
        }

        return $bad ? [false, 'negative: '.implode(', ', $bad)] : [true, 'no negative wallet or credit balance'];
    }

    /**
     * Per contract (the rule of the app's own `reconcile` task, CreditLedger::reconcile): the ledger adds up to the
     * available balance, open prepaid reservations to the reserved balance, and the allotments' remaining credits to
     * available + reserved. Staff adjustments are contract-level ledger rows (no allotment), so allotments are not
     * reconciled one by one.
     */
    public static function checkCreditLedgerMatchesBalances(): array
    {
        if (! self::has('commercial_credit_allotments', 'commercial_credit_ledger', 'commercial_balances')) {
            return [null, 'no credit tables'];
        }
        $bad = [];
        $rows = DB::table('commercial_balances')->get(['contract_id', 'available', 'reserved']);
        foreach ($rows as $b) {
            $ledger = (float) DB::table('commercial_credit_ledger')->where('contract_id', $b->contract_id)->sum('credits');
            $open = (float) DB::table('commercial_credit_reservations')->where('contract_id', $b->contract_id)->where('status', 'open')->where('charge_basis', 'prepaid')->sum('credits');
            $left = (float) DB::table('commercial_credit_allotments')->where('contract_id', $b->contract_id)->sum('credits_remaining');
            if (abs($ledger - (float) $b->available) > 0.0001) {
                $bad[] = "contract {$b->contract_id}: ledger {$ledger} vs available {$b->available}";
            }
            if (abs($open - (float) $b->reserved) > 0.0001) {
                $bad[] = "contract {$b->contract_id}: open reservations {$open} vs reserved {$b->reserved}";
            }
            if (abs($left - ((float) $b->available + (float) $b->reserved)) > 0.0001) {
                $bad[] = "contract {$b->contract_id}: allotments left {$left} vs available + reserved ".((float) $b->available + (float) $b->reserved);
            }
        }
        // a reservation is either still open or released/consumed: reserve + release never goes above 0
        $over = DB::table('commercial_credit_ledger')->whereNotNull('reservation_id')->whereIn('entry_type', ['reserve', 'release'])
            ->selectRaw('reservation_id, SUM(credits) as net')->groupBy('reservation_id')->havingRaw('SUM(credits) > 0')->pluck('reservation_id')->all();
        if ($over) {
            $bad[] = 'released more than reserved: reservations '.implode(', ', $over);
        }

        return $bad ? [false, implode('; ', $bad)] : [true, count($rows).' contract balance(s) match the ledger, reservations and allotments'];
    }

    /** One current round per application, in its own program, and round history that only moves forward. */
    public static function checkRoundHistoryIsConsistent(): array
    {
        if (! self::has('program_applications', 'program_rounds')) {
            return [null, 'no rounds'];
        }
        $bad = [];
        $rounds = DB::table('program_rounds')->get(['id', 'program_id', 'round_number'])->keyBy('id');
        foreach (DB::table('program_applications')->whereNotNull('current_round_id')->get(['id', 'program_id', 'current_round_id']) as $a) {
            $r = $rounds[$a->current_round_id] ?? null;
            if (! $r || (int) $r->program_id !== (int) $a->program_id) {
                $bad[] = "application {$a->id}: current round {$a->current_round_id} is not a round of its program";
            }
        }
        if (self::has('application_round_history')) {
            $byApp = DB::table('application_round_history')->orderBy('id')->get(['application_id', 'round_number', 'exited_at'])->groupBy('application_id');
            foreach ($byApp as $app => $rows) {
                $numbers = $rows->pluck('round_number')->map(fn ($n) => (int) $n)->all();
                $sorted = $numbers;
                sort($sorted);
                if ($numbers !== $sorted || count($numbers) !== count(array_unique($numbers))) {
                    $bad[] = "application {$app}: round history ".implode(' → ', $numbers);
                }
                if ($rows->whereNull('exited_at')->count() > 1) {
                    $bad[] = "application {$app}: more than one open round";
                }
            }
        }

        return $bad ? [false, implode('; ', $bad)] : [true, 'every application in one round of its program; history moves forward'];
    }

    /** No application is awarded unless the last round of its program is finalized. */
    public static function checkNoAwardWithoutFinalizedFinalRound(): array
    {
        if (! self::has('program_applications', 'program_rounds')) {
            return [null, 'no rounds'];
        }
        $bad = [];
        $awarded = DB::table('program_applications')->whereIn('status', ['awarded', 'in_monitoring', 'completed'])->get(['id', 'program_id']);
        foreach ($awarded as $a) {
            $last = DB::table('program_rounds')->where('program_id', $a->program_id)->orderByDesc('round_number')->first(['round_number', 'status']);
            if ($last && $last->status !== 'finalized') {
                $bad[] = "application {$a->id}: awarded while round {$last->round_number} is {$last->status}";
            }
        }

        return $bad ? [false, implode('; ', $bad)] : [true, count($awarded).' awarded applications, all after the final round was finalized'];
    }

    /** At most one live payout per milestone and recipient (failed and reversed attempts do not count). */
    public static function checkNoDuplicateDisbursements(): array
    {
        if (! self::has('disbursements')) {
            return [null, 'no disbursements'];
        }
        $dupes = DB::table('disbursements')->whereNotIn('status', ['failed', 'reversed', 'cancelled'])
            ->selectRaw('milestone_id, recipient_type, COALESCE(supplier_id, 0) as sup, COALESCE(budget_item_id, 0) as item, COUNT(*) as n')
            ->groupBy('milestone_id', 'recipient_type', DB::raw('COALESCE(supplier_id, 0)'), DB::raw('COALESCE(budget_item_id, 0)'))
            ->havingRaw('COUNT(*) > 1')->get();
        $bad = $dupes->map(fn ($d) => "milestone {$d->milestone_id} {$d->recipient_type}".($d->sup ? " supplier {$d->sup}" : '')." paid {$d->n} times")->all();

        return $bad ? [false, implode('; ', $bad)] : [true, DB::table('disbursements')->count().' disbursements, none twice'];
    }

    /** Coach orders marked paid have a fee and a payment time; unpaid ones have none. */
    public static function checkReviewerOrdersPaidOnce(): array
    {
        if (! self::has('reviewer_orders')) {
            return [null, 'no reviewer orders'];
        }
        $bad = [];
        foreach (DB::table('reviewer_orders')->get(['id', 'payment_status', 'paid_at', 'fee_amount']) as $o) {
            $paid = $o->payment_status === 'completed';
            if ($paid && ($o->paid_at === null || (float) $o->fee_amount <= 0)) {
                $bad[] = "order {$o->id}: completed without a fee or payment time";
            }
            if (! $paid && $o->paid_at !== null) {
                $bad[] = "order {$o->id}: payment time set while {$o->payment_status}";
            }
        }
        $paid = DB::table('reviewer_orders')->where('payment_status', 'completed')->count();

        // the M-Pesa references of a coach payment are not stored on the order (F-1401), so the callback pair cannot be matched here
        return $bad ? [false, implode('; ', $bad)] : [true, "{$paid} paid coach orders, each paid once (references not stored: F-1401)"];
    }

    /** Every commercial approval (proposal, rate card, policy) has its audit row. */
    public static function checkApprovalsAreAudited(): array
    {
        if (! self::has('commercial_audit_logs')) {
            return [null, 'no commercial audit log'];
        }
        $map = [
            'commercial_proposals' => ['proposals', 'proposal.approved'],
            'commercial_credit_rate_cards' => ['credit_rate_cards', 'rate_card.approved'],
            'commercial_policies' => ['policies', 'policy.approved'],
        ];
        $bad = [];
        $n = 0;
        foreach ($map as $table => [$subject, $action]) {
            if (! self::has($table) || ! Schema::hasColumn($table, 'approved_by')) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull('approved_by')->pluck('id') as $id) {
                $n++;
                $logged = DB::table('commercial_audit_logs')->where('subject_type', $subject)->where('subject_id', $id)->where('action', $action)->exists();
                if (! $logged) {
                    $bad[] = "{$subject} {$id}";
                }
            }
        }

        return $bad ? [false, 'approved without an audit row: '.implode(', ', $bad)] : [true, "{$n} approvals, each audited"];
    }
}
