<?php

namespace App\Modules\Commercial\Http\Controllers\Admin;

use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Policy\RecordApprovals;
use App\Modules\Commercial\Pricing\PricingCalculator;
use App\Modules\Commercial\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Pricing policy versions and credit rate cards (derived by the calculator, approved, activated). */
class PolicyAdminController extends Controller
{
    use Responds;

    public function policies()
    {
        return $this->ok('Policies.', Policy::orderByDesc('version')->get()->map(fn ($p) => $p->toArray() + ['missing' => (new PricingPolicy($p))->missing()]));
    }

    /** New draft version (copy of the newest version, overlaid with the request). */
    public function storePolicy(Request $request)
    {
        $base = Policy::orderByDesc('version')->first();
        $data = $this->policyData($request);
        $attrs = array_merge($base ? collect($base->getAttributes())->except(['id', 'version', 'status', 'approved_by', 'activated_at', 'created_at', 'updated_at'])->all() : [], $data);
        foreach (['min_subscription_minor', 'alert_thresholds', 'charge_policy'] as $j) if (isset($attrs[$j]) && is_string($attrs[$j])) $attrs[$j] = json_decode($attrs[$j], true);
        $p = Policy::create($attrs + ['version' => (int) Policy::max('version') + 1, 'status' => 'draft', 'created_by' => $request->user('admin')->id]);
        Audit::record('policy.created', $p, null, $p->toArray());

        return $this->ok('Draft policy created.', $p->fresh()->toArray() + ['missing' => (new PricingPolicy($p->fresh()))->missing()], 201);
    }

    public function updatePolicy(Request $request, int $policy)
    {
        $p = Policy::findOrFail($policy);
        if ($p->status !== 'draft') return $this->fail('record_not_editable', 'Approved policies are never changed: create a new version.', 409);
        $before = $p->toArray();
        $p->update($this->policyData($request));
        Audit::record('policy.updated', $p, $before, $p->toArray());

        return $this->ok('Policy saved.', $p->fresh()->toArray() + ['missing' => (new PricingPolicy($p->fresh()))->missing()]);
    }

    public function requestPolicyApproval(Request $request, int $policy, RecordApprovals $approvals)
    {
        try {
            return $this->ok('Approval requested.', $approvals->request('policy', Policy::findOrFail($policy), (int) $request->user('admin')->id), 201);
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }
    }

    public function rateCards()
    {
        return $this->ok('Rate cards.', RateCard::with('lines')->orderByDesc('version')->get());
    }

    /** Derive a draft rate card: credits_per_unit = reference loaded cost × prepaid factor / credit value. */
    public function deriveRateCard(Request $request)
    {
        $policy = PricingPolicy::forCalculator($request->integer('policy_id') ?: null);
        $actions = ActionType::where('active', true)->whereNotNull('reference_loaded_cost_micros')->get();
        $missing = ActionType::where('active', true)->where('is_billable', true)->whereNull('reference_loaded_cost_micros')->pluck('key');
        if ($missing->isNotEmpty()) return $this->fail('reference_costs_missing', 'Set reference costs for: '.$missing->implode(', ').'.', 422);
        $card = RateCard::create(['version' => (int) RateCard::max('version') + 1, 'status' => 'draft', 'policy_id' => $policy->id(), 'created_by' => $request->user('admin')->id]);
        foreach ($actions as $a) {
            $card->lines()->create(['action_type' => $a->key, 'reference_loaded_cost_micros' => $a->reference_loaded_cost_micros, 'factor_used' => $policy->prepaidFactor(),
                'credits_per_unit' => PricingCalculator::creditsPerUnit((int) $a->reference_loaded_cost_micros, $policy->prepaidFactor(), $policy->creditValue())]);
        }
        Audit::record('rate_card.derived', $card, null, ['lines' => $card->lines()->get()->toArray()]);

        return $this->ok('Draft rate card derived.', $card->load('lines'), 201);
    }

    public function requestRateCardApproval(Request $request, int $rateCard, RecordApprovals $approvals)
    {
        try {
            return $this->ok('Approval requested.', $approvals->request('rate_card', RateCard::findOrFail($rateCard), (int) $request->user('admin')->id), 201);
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }
    }

    private function policyData(Request $request): array
    {
        $dec = 'regex:/^\d{1,4}(\.\d{1,4})?$/';
        $data = $request->validate([
            'prepaid_factor' => ['sometimes', 'string', $dec], 'payg_factor' => ['sometimes', 'string', $dec], 'volume_factor_min' => ['sometimes', 'string', $dec],
            'volume_factor_max' => ['sometimes', 'string', $dec], 'credit_value' => ['sometimes', 'string', $dec],
            'min_subscription_minor' => 'sometimes|nullable|array', 'min_subscription_minor.*' => 'integer|min:0',
            'min_gross_margin_pct' => ['sometimes', 'nullable', 'string', $dec], 'impl_target_margin_pct' => ['sometimes', 'nullable', 'string', $dec],
            'contingency_pct' => ['sometimes', 'nullable', 'string', $dec], 'max_pilot_discount_months' => 'sometimes|integer|min:0|max:24',
            'alert_thresholds' => 'sometimes|array|min:1', 'alert_thresholds.*' => 'integer|min:1|max:100', 'default_control' => 'sometimes|in:hard_stop,admin_approval,capped_payg',
            'reservation_ttl_minutes' => 'sometimes|integer|min:1|max:1440', 'charge_policy' => 'sometimes|array', 'charge_policy.*' => 'boolean',
            'price_rounding_increment_minor' => 'sometimes|integer|min:1|max:1000000', 'default_credit_validity_days' => 'sometimes|nullable|integer|min:1|max:3650',
            'renewal_increase_threshold_pct' => ['sometimes', 'string', $dec], 'renewal_decrease_threshold_pct' => ['sometimes', 'string', $dec], 'notes' => 'sometimes|nullable|string|max:5000',
        ]);
        foreach (['min_gross_margin_pct', 'impl_target_margin_pct'] as $pct) {
            if (isset($data[$pct]) && \App\Modules\Commercial\Money\Dec::cmp($data[$pct], 100) >= 0) abort(422, "{$pct} must be below 100.");
        }

        return $data;
    }
}
