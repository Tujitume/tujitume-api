<?php

namespace App\Modules\Commercial\Http\Controllers\Org;

use App\Http\Controllers\Controller as BaseController;
use App\Modules\Commercial\Credits\AllotmentService;
use App\Modules\Commercial\Credits\CreditGate;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Credits\ThresholdAlerts;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Http\Resources\Customer\BillingResource;
use App\Modules\Commercial\Intake\CustomerRequests;
use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\ContinuationRequest;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Pricing\ContractService;
use App\Modules\Commercial\Support\MoneyView;
use App\Modules\Commercial\Support\OrgAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** GET billing/overview · GET credits · GET usage · PATCH controls · GET ai-status (customer whitelist only). */
class BillingController extends Controller
{
    use Responds;

    public function overview(Request $request)
    {
        return $this->ok('Billing overview.', $this->overviewData($request));
    }

    public function credits(Request $request)
    {
        $contract = OrgAccess::contractFor($this->org($request));
        if (! $contract) return $this->fail('no_contract', 'Your organization has no commercial contract.', 404);
        $rate = $this->rate();
        $u = app(ThresholdAlerts::class)->usage($contract);
        $balance = app(CreditLedger::class)->balance($contract);
        $policy = PricingPolicy::forContract($contract);
        $payg = app(CreditLedger::class)->paygCreditsThisMonth($contract);

        return $this->ok('Credits.', [
            'totals' => ['available' => MoneyView::credits($balance->available), 'reserved' => MoneyView::credits($balance->reserved),
                'used_this_period' => MoneyView::credits($u['used']), 'total_this_period' => MoneyView::credits($u['total']), 'percent_used' => $u['percent']],
            'by_source' => app(AllotmentService::class)->currentAllotments($contract)->map(fn ($a) => BillingResource::allotment($a))->values()->all(),
            'payg' => [
                'accrued_this_period' => MoneyView::of(\App\Modules\Commercial\Money\Money::ofDecimal(Dec::mul($payg->value, $policy->paygPricePerCredit()))->minor, $rate),
                'monthly_cap' => $contract->monthly_cap_minor ? MoneyView::of((int) $contract->monthly_cap_minor, $rate) : null,
                'price_per_credit' => MoneyView::unit($policy->paygPricePerCredit(), $rate),
            ],
        ]);
    }

    public function usage(Request $request)
    {
        $orgId = $this->org($request);
        $from = $request->date('from') ?? now()->startOfMonth();
        $to = ($request->date('to') ?? now()->endOfMonth())->copy()->endOfDay();
        $q = UsageEvent::where('organization_id', $orgId)->where('usage_class', 'customer')->where('status', 'success')
            ->where('credits_charged', '>', 0)->whereBetween('occurred_at', [$from, $to])
            ->when($request->integer('program_id'), fn ($q, $id) => $q->where('program_id', $id));
        $labels = ActionType::pluck('label', 'key');
        $titles = DB::table('programs')->whereIn('id', (clone $q)->distinct()->pluck('program_id')->filter())->pluck('program_title', 'id');
        $basis = ['included' => 'Included credits', 'prepaid' => 'Prepaid credits', 'payg' => 'Pay-as-you-go', 'none' => '—'];

        return $this->ok('Usage.', [
            'period' => ['from' => Carbon::parse($from)->toDateString(), 'to' => Carbon::parse($to)->toDateString()],
            'total_credits' => MoneyView::credits((string) ((clone $q)->sum('credits_charged') ?: '0')),
            'by_program' => (clone $q)->selectRaw('program_id, sum(credits_charged) as c, count(*) as n')->groupBy('program_id')->get()
                ->map(fn ($r) => ['program_id' => $r->program_id, 'program_title' => $titles[$r->program_id] ?? null, 'credits' => MoneyView::credits((string) $r->c), 'actions' => (int) $r->n])->values()->all(),
            'by_action' => (clone $q)->selectRaw('action_type, sum(units) as u, sum(credits_charged) as c')->groupBy('action_type')->get()
                ->map(fn ($r) => ['action_type' => $r->action_type, 'label' => $labels[$r->action_type] ?? $r->action_type, 'units' => MoneyView::credits((string) $r->u), 'credits' => MoneyView::credits((string) $r->c)])->values()->all(),
            'recent' => (clone $q)->orderByDesc('occurred_at')->limit(50)->get()->map(fn ($e) => [
                'occurred_at' => $e->occurred_at?->toIso8601String(), 'action_label' => $labels[$e->action_type] ?? $e->action_type,
                'program_title' => $titles[$e->program_id] ?? null, 'credits' => MoneyView::credits($e->credits_charged),
                'charge_basis' => MoneyView::option($e->charge_basis, $basis)])->values()->all(),
        ]);
    }

    public function controls(Request $request)
    {
        $data = $request->validate(['control_mode' => 'required|string|in:hard_stop,admin_approval,capped_payg,auto_recharge', 'monthly_cap_minor' => 'nullable|integer|min:1|max:100000000000']);
        $contract = OrgAccess::contractFor($this->org($request));
        if (! $contract) return $this->fail('no_contract', 'Your organization has no commercial contract.', 404);
        try {
            app(ContractService::class)->updateControls($contract, $data['control_mode'], $data['monthly_cap_minor'] ?? null, ['user', $request->user()->id]);
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }

        return $this->ok('Controls updated.', $this->overviewData($request));
    }

    public function aiStatus(Request $request)
    {
        $orgId = $this->org($request);
        $state = app(CreditGate::class)->pauseState($orgId);
        $contract = OrgAccess::contractFor($orgId);

        return $this->ok('AI status.', $state + [
            'alert' => $contract ? app(ThresholdAlerts::class)->current($contract) : null,
            'open_continuation_request_id' => $contract ? ContinuationRequest::where('contract_id', $contract->id)->where('status', 'open')->value('id') : null,
            'can_manage' => OrgAccess::isAccountAdmin($request->user()),
            'request' => app(CustomerRequests::class)->banner($request->user(), $orgId),
            'plan' => $contract ? \App\Modules\Commercial\Billing\PlanStatus::of($contract) : null,
        ]);
    }

    private function overviewData(Request $request): array
    {
        $orgId = $this->org($request);
        $contract = OrgAccess::contractFor($orgId);
        $rateRow = app(Fx::class)->current();
        $rate = $rateRow ? (string) $rateRow->rate : null;
        $alerts = [];
        if ($contract && ($a = app(ThresholdAlerts::class)->current($contract))) {
            $alerts[] = $a + ['message' => 'You have used '.$a['percent_used'].'% of this period\'s AI credits.'];
        }

        return [
            'has_contract' => (bool) $contract, 'can_manage' => OrgAccess::isAccountAdmin($request->user()),
            'contract' => $contract ? BillingResource::contract($contract, $rate) : null,
            'plan' => $contract ? \App\Modules\Commercial\Billing\PlanStatus::of($contract) : null,
            'metering_only' => OrgAccess::enforcement($orgId) !== 'enforce',
            'alerts' => $alerts, 'ai_paused' => app(CreditGate::class)->pauseState($orgId),
            'fx' => MoneyView::fx($rate, $rateRow?->effective_at),
        ];
    }

    private function org(Request $request): int
    {
        return (int) $request->attributes->get('commercial_organization_id');
    }

    private function rate(): ?string
    {
        $r = app(Fx::class)->current();

        return $r ? (string) $r->rate : null;
    }
}
