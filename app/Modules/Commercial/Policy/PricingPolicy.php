<?php

namespace App\Modules\Commercial\Policy;

use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Money\Dec;

/**
 * Read model over one `commercial_policies` version. Values without an approved number are NULL and are reported by
 * missing(); the calculator still runs (recommendations become null) but no proposal can be approved (Principle 12).
 */
final class PricingPolicy
{
    public const REQUIRED = ['min_gross_margin_pct', 'impl_target_margin_pct', 'contingency_pct', 'min_subscription_minor'];

    /** The same values as staff know them (Pricing settings) */
    public const LABELS = ['min_gross_margin_pct' => 'lowest margin on a subscription', 'impl_target_margin_pct' => 'margin on setup', 'contingency_pct' => 'safety margin on costs', 'min_subscription_minor' => 'lowest subscription per month'];

    public function __construct(public readonly Policy $model)
    {
    }

    public static function active(): ?self
    {
        $p = Policy::where('status', 'active')->orderByDesc('version')->first();

        return $p ? new self($p) : null;
    }

    /** The calculator uses the active version, else the newest draft so staff can work while values are being set. */
    public static function forCalculator(?int $id = null): self
    {
        $p = $id ? Policy::findOrFail($id) : (Policy::where('status', 'active')->orderByDesc('version')->first() ?? Policy::orderByDesc('version')->firstOrFail());

        return new self($p);
    }

    /** The policy version a contract was priced with (pinned), else the active one. */
    public static function forContract(?\App\Modules\Commercial\Models\Contract $contract): self
    {
        $p = $contract?->policy_id ? Policy::find($contract->policy_id) : null;

        return $p ? new self($p) : (self::active() ?? self::forCalculator());
    }

    public function id(): int { return (int) $this->model->id; }
    public function version(): int { return (int) $this->model->version; }
    public function isActive(): bool { return $this->model->status === 'active'; }

    public function prepaidFactor(): string { return Dec::input($this->model->prepaid_factor); }
    public function paygFactor(): string { return Dec::input($this->model->payg_factor); }
    public function volumeFactorMin(): string { return Dec::input($this->model->volume_factor_min); }
    public function volumeFactorMax(): string { return Dec::input($this->model->volume_factor_max); }
    public function creditValue(): string { return Dec::input($this->model->credit_value); }
    public function maxPilotDiscountMonths(): int { return (int) $this->model->max_pilot_discount_months; }
    public function alertThresholds(): array { return $this->model->alert_thresholds ?: [70, 85, 100]; }
    public function defaultControl(): string { return (string) $this->model->default_control; }
    public function reservationTtlMinutes(): int { return max(1, (int) $this->model->reservation_ttl_minutes); }
    public function roundingIncrementMinor(): int { return max(1, (int) $this->model->price_rounding_increment_minor); }
    public function defaultCreditValidityDays(): ?int { return $this->model->default_credit_validity_days !== null ? (int) $this->model->default_credit_validity_days : null; }

    public function minGrossMarginPct(): ?string { return $this->model->min_gross_margin_pct !== null ? Dec::input($this->model->min_gross_margin_pct) : null; }
    public function implTargetMarginPct(): ?string { return $this->model->impl_target_margin_pct !== null ? Dec::input($this->model->impl_target_margin_pct) : null; }
    public function contingencyPct(): ?string { return $this->model->contingency_pct !== null ? Dec::input($this->model->contingency_pct) : null; }

    public function minSubscriptionMinor(string $currency = 'USD'): ?int
    {
        $v = ($this->model->min_subscription_minor ?? [])[$currency] ?? null;

        return $v !== null ? (int) $v : null;
    }

    /** Does usage of this class consume credits? Only successful customer usage by default (Q-RETRY). */
    public function charges(string $usageClass): bool
    {
        if ($usageClass === 'customer') return true;

        return (bool) (($this->model->charge_policy ?? [])[$usageClass] ?? false);
    }

    /** PAYG price per credit = credit_value × payg / prepaid (1.125 at defaults). */
    public function paygPricePerCredit(): string
    {
        return Dec::div(Dec::mul($this->creditValue(), $this->paygFactor()), $this->prepaidFactor());
    }

    /** @return string[] required policy values that are NULL */
    public function missing(string $currency = 'USD'): array
    {
        $missing = [];
        foreach (self::REQUIRED as $field) {
            $value = $field === 'min_subscription_minor' ? $this->minSubscriptionMinor($currency) : $this->model->{$field};
            if ($value === null) $missing[] = $field === 'min_subscription_minor' ? "min_subscription_minor.{$currency}" : $field;
        }

        return $missing;
    }

    /** missing() in words. */
    public function missingText(string $currency = 'USD'): string
    {
        return implode(', ', array_map(fn ($f) => self::LABELS[explode('.', $f)[0]] ?? $f, $this->missing($currency)));
    }

    public function snapshot(): array
    {
        return [
            'policy_id' => $this->id(), 'policy_version' => $this->version(), 'status' => $this->model->status,
            'prepaid_factor' => $this->prepaidFactor(), 'payg_factor' => $this->paygFactor(),
            'volume_factor_min' => $this->volumeFactorMin(), 'volume_factor_max' => $this->volumeFactorMax(),
            'credit_value' => $this->creditValue(), 'min_gross_margin_pct' => $this->minGrossMarginPct(),
            'impl_target_margin_pct' => $this->implTargetMarginPct(), 'contingency_pct' => $this->contingencyPct(),
            'min_subscription_minor' => $this->model->min_subscription_minor, 'max_pilot_discount_months' => $this->maxPilotDiscountMonths(),
        ];
    }
}
