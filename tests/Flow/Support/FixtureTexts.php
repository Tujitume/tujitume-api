<?php

namespace Tests\Flow\Support;

/**
 * The known text inside every generated document (tests/Fixtures/ProgramFlow/files), page by page. The fake AI quotes
 * these sentences verbatim, so quote verification can be checked; APP-003 also gets one quote that is in no document.
 */
final class FixtureTexts
{
    public const BUSINESSES = [
        'APP-001' => 'GreenLeaf Agritech Ltd', 'APP-002' => 'Maziwa Fresh Dairy Cooperative', 'APP-003' => 'Savannah Poultry Hub',
        'APP-004' => 'Lakeview Aqua Farms', 'APP-005' => 'Highland Grain Millers', 'APP-006' => 'FreshRoute Logistics',
        'APP-007' => 'Kilimo Smart Irrigation', 'APP-008' => 'Sunrise Honey Collective', 'APP-009' => 'Baraka Organic Fertilizers',
        'APP-010' => 'Mama Njeri Mushroom Growers',
    ];

    public const FABRICATED_QUOTE = 'We hold exclusive supply contracts with every county government in Kenya';

    /** @return array<int, string> page number (1-based) => text */
    public static function pitchDeck(string $ref): array
    {
        $name = self::BUSINESSES[$ref] ?? $ref;

        return [
            1 => "{$name} pitch deck. Problem: smallholder farmers lose value after harvest and lack reliable buyers.",
            2 => "{$name} solution: a service built for smallholder farmers in rural Kenya with a women-led team.",
            3 => "{$name} traction: 1,200 farmers onboarded and a cold chain partnership signed in 2026.",
        ];
    }

    /** @return array<int, string> */
    public static function businessPlan(string $ref): array
    {
        $name = self::BUSINESSES[$ref] ?? $ref;

        return [
            1 => "{$name} business plan. Executive summary: we serve smallholder farmers across rural counties.",
            2 => 'Revenue grew from KES 1.2M in 2024 to KES 3.4M in 2026',
            3 => "{$name} operations: two depots, twelve staff and a cold chain for perishable produce.",
            4 => "{$name} market: 40,000 smallholder farmers within reach and growing demand from retailers.",
            5 => "{$name} use of funds: equipment 40%, installation 30%, scale-up 30%.",
        ];
    }

    public static function quoteFor(string $ref, string $doc, int $page): string
    {
        $pages = $doc === 'business_plan' ? self::businessPlan($ref) : self::pitchDeck($ref);

        return $pages[$page] ?? reset($pages);
    }
}
