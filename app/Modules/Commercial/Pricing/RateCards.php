<?php

namespace App\Modules\Commercial\Pricing;

use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;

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

    /** Credits for $units of an action; zero when the action is not billable or has no line. */
    public function credits(?Contract $contract, string $actionType, string|int $units): Credits
    {
        if (! ActionType::where('key', $actionType)->where('is_billable', true)->exists()) return Credits::zero();
        $per = $this->forContract($contract)?->creditsPerUnit($actionType);
        if ($per === null) return Credits::zero();

        return Credits::of(Dec::mul(Dec::input($units), Dec::input($per)));
    }

    public function flush(): void { $this->cache = []; }
}
