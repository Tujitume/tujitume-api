<?php

namespace App\Modules\Commercial\Http\Controllers\Admin;

use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Models\Approval;
use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Policy\PricingSettings;
use App\Modules\Commercial\Policy\RecordApprovals;
use App\Modules\Commercial\Pricing\RateCards;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Pricing settings (one form), pricing policy versions and credit rate cards (derived by the calculator, approved, activated). */
class PolicyAdminController extends Controller
{
    use Responds;

    public function policies()
    {
        return $this->ok('Policies.', Policy::orderByDesc('version')->get()->map(fn ($p) => $p->toArray() + ['missing' => (new PricingPolicy($p))->missing()]));
    }

    /** The few numbers behind every price, in one form. */
    public function settings(PricingSettings $settings)
    {
        return $this->ok('Pricing settings.', $settings->current());
    }

    public function saveSettings(Request $request, PricingSettings $settings)
    {
        $money = ['required', 'regex:/^\d{1,9}(\.\d{1,6})?$/'];
        $pct = ['required', 'regex:/^\d{1,2}(\.\d{1,2})?$/']; // below 100
        $data = $request->validate([
            'min_subscription' => $money, 'min_gross_margin_pct' => $pct, 'impl_target_margin_pct' => $pct, 'contingency_pct' => $pct,
            'max_pilot_discount_months' => 'required|integer|min:0|max:24', 'default_credit_validity_days' => 'required|integer|min:1|max:3650', 'default_control' => 'required|in:hard_stop,admin_approval,capped_payg',
            'implementation_hourly_cost' => $money, 'support_hourly_cost' => $money, 'ai_costs' => 'nullable|array', 'ai_costs.*' => ['nullable', 'regex:/^\d{1,9}(\.\d{1,6})?$/'],
            'fx_rate' => ['nullable', 'regex:/^\d{1,6}(\.\d{1,8})?$/'],
        ], ['*.regex' => 'Enter a number, e.g. 25 or 25.50 (percentages below 100).']);
        // JSON numbers become exact strings
        $data = array_map(fn ($v) => is_int($v) || is_float($v) ? Dec::trim(sprintf('%.6F', $v)) : $v, $data);
        $data['ai_costs'] = array_map(fn ($v) => is_int($v) || is_float($v) ? Dec::trim(sprintf('%.6F', $v)) : $v, $data['ai_costs'] ?? []);
        $last = (int) Approval::max('id');
        try {
            $current = $settings->save($data, (int) $request->user('admin')->id);
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }
        // With a second approver the price rules and the credit rates wait; hourly costs and the exchange rate never do
        $waits = Approval::whereNull('decision')->where('id', '>', $last)->orderBy('id')->pluck('subject_type')->unique()
            ->map(fn ($type) => ['policy' => 'the price rules', 'rate_card' => 'the AI credit rates'][$type] ?? $type)->implode(' and ');

        return $this->ok($waits === '' ? 'Saved. These settings are used from now on.' : 'Saved. Waiting for approval: '.$waits.'. The rest is used from now on.', $current);
    }

    /** New draft version (copy of the newest version, overlaid with the request). */
    public function storePolicy(Request $request)
    {
        $p = PricingSettings::newVersion($this->policyData($request), (int) $request->user('admin')->id);

        return $this->ok('Draft policy created.', $p->toArray() + ['missing' => (new PricingPolicy($p))->missing()], 201);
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
            $approval = $approvals->request('policy', Policy::findOrFail($policy), (int) $request->user('admin')->id);
            if (StaffAccess::single()) app(RateCards::class)->refreshActive((int) $request->user('admin')->id);

            return $this->ok(StaffAccess::single() ? 'The policy is in use.' : 'Approval requested.', $approval, 201);
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }
    }

    public function rateCards()
    {
        return $this->ok('Rate cards.', RateCard::with('lines')->orderByDesc('version')->get());
    }

    /** Derive a draft rate card: credits_per_unit = reference loaded cost × prepaid factor / credit value. */
    public function deriveRateCard(Request $request, RateCards $cards)
    {
        try {
            $card = $cards->derive(PricingPolicy::forCalculator($request->integer('policy_id') ?: null), (int) $request->user('admin')->id);
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }

        return $this->ok('Draft rate card derived.', $card, 201);
    }

    public function requestRateCardApproval(Request $request, int $rateCard, RecordApprovals $approvals)
    {
        try {
            return $this->ok(StaffAccess::single() ? 'The rate card is in use.' : 'Approval requested.', $approvals->request('rate_card', RateCard::findOrFail($rateCard), (int) $request->user('admin')->id), 201);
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
