<?php

namespace App\Modules\Commercial\Pricing;

use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Policy\RecordApprovals;
use App\Modules\Commercial\Support\Audit;

/** The credit rate card that applies to a contract (pinned version) or the active card. */
class RateCards
{
    private array $cache = [];

    public function forContract(?Contract $contract): ?RateCard
    {
        $id = $contract?->rate_card_id;
        $key = $id ? "id:{$id}" : 'active';
        if (array_key_exists($key, $this->cache)) return $this->cache[$key];
        $card = $id ? RateCard::with('lines')->find($id) : RateCard::with('lines')->where('status', 'active')->orderByDesc('version')->first();

        return $this->cache[$key] = $card;
    }

    /** Credits for $units of an action; zero when the action is not billable or has no line. The contract's own price (set for this customer) comes first. */
    public function credits(?Contract $contract, string $actionType, string|int $units): Credits
    {
        if (! ActionType::where('key', $actionType)->where('is_billable', true)->exists()) return Credits::zero();
        $per = $contract?->credit_terms['credits_per_unit'][$actionType] ?? $this->forContract($contract)?->creditsPerUnit($actionType);
        if ($per === null) return Credits::zero();

        return Credits::of(Dec::mul(Dec::input($units), Dec::input($per)));
    }

    public function flush(): void { $this->cache = []; }

    /** @return string[] billable actions whose reference cost is not set yet */
    public static function missingReferences(): array
    {
        return ActionType::where('active', true)->where('is_billable', true)->whereNull('reference_loaded_cost_micros')->pluck('key')->all();
    }

    /** A draft card: credits_per_unit = reference loaded cost × prepaid factor / credit value. */
    public function derive(PricingPolicy $policy, ?int $adminId): RateCard
    {
        if ($missing = self::missingReferences()) throw new \DomainException('reference_costs_missing:Set reference costs for: '.implode(', ', $missing).'.');
        $card = RateCard::create(['version' => (int) RateCard::max('version') + 1, 'status' => 'draft', 'policy_id' => $policy->id(), 'created_by' => $adminId]);
        foreach ($this->referenceLines($policy) as $line) $card->lines()->create($line);
        Audit::record('rate_card.derived', $card, null, ['lines' => $card->lines()->get()->toArray()]);

        return $card->load('lines');
    }

    /**
     * One-admin mode: after a policy or reference-cost change the card is derived again and used from now on (contracts keep
     * the card they were launched with). Nothing happens while values are missing or when the card would be the same.
     */
    public function refreshActive(int $adminId): ?RateCard
    {
        $policy = PricingPolicy::active();
        if (! $policy || self::missingReferences() || ! $this->referenceLines($policy)) return null;
        $active = RateCard::with('lines')->where('status', 'active')->orderByDesc('version')->first();
        $key = fn ($lines) => collect($lines)->mapWithKeys(fn ($l) => [$l['action_type'] => Dec::fixed((string) $l['credits_per_unit'], 4).'|'.Dec::fixed((string) $l['factor_used'], 4)])->sortKeys()->all();
        if ($active && $key($active->lines->toArray()) === $key($this->referenceLines($policy))) return null;

        $card = $this->derive($policy, $adminId);
        app(RecordApprovals::class)->request('rate_card', $card, $adminId);
        $this->flush();

        return $card->fresh('lines');
    }

    private function referenceLines(PricingPolicy $policy): array
    {
        return ActionType::where('active', true)->whereNotNull('reference_loaded_cost_micros')->get()->map(fn ($a) => [
            'action_type' => $a->key, 'reference_loaded_cost_micros' => $a->reference_loaded_cost_micros, 'factor_used' => $policy->prepaidFactor(),
            'credits_per_unit' => PricingCalculator::creditsPerUnit((int) $a->reference_loaded_cost_micros, $policy->prepaidFactor(), $policy->creditValue()),
        ])->all();
    }
}
