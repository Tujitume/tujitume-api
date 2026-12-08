<?php

namespace App\Modules\Commercial\Pricing;

use App\Modules\Commercial\Intake\RequestBrief;
use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Support\MoneyView;
use Carbon\Carbon;

/**
 * Turns calculator input/output into proposal lines, and a proposal into the seven customer-facing sections, in
 * order: Pilot scope; Implementation; Subscription; Included AI allowance; Additional AI usage; Controls; Pilot terms.
 * The customer view shows normal value, the temporary pilot price and its exact expiry — never provider prices,
 * costs, factors or margins.
 */
class ProposalBuilder
{
    public const SECTIONS = [
        'pilot_scope' => 'Pilot scope', 'implementation' => 'Implementation', 'subscription' => 'Subscription',
        'included_ai_allowance' => 'Included AI allowance', 'additional_ai_usage' => 'Additional AI usage', 'controls' => 'Controls', 'pilot_terms' => 'Pilot terms',
    ];

    public const CONTROL_LABELS = [
        'hard_stop' => 'Hard stop', 'admin_approval' => 'Administrator approval', 'auto_recharge' => 'Auto-recharge', 'capped_payg' => 'Capped pay-as-you-go',
    ];

    /** @return array<int,array> line rows (without proposal_id) */
    public function lines(array $in, array $out): array
    {
        $period = $in['billing_period'] ?? 'monthly';
        $lines = [];
        $pos = 0;
        $fee = (int) ($out['implementation']['proposed_minor'] ?? 0);
        // A renewal without new setup work does not show a setup line
        if ($fee > 0 || empty($in['content']['renewal_of_contract'])) {
            $lines[] = ['kind' => 'implementation_fee', 'description' => $in['implementation']['description'] ?? 'Implementation: onboarding, program configuration, workflow setup, training and data preparation (one time)',
                'quantity' => '1', 'normal_price_minor' => $fee, 'is_recurring' => false, 'position' => $pos++];
        }
        $sub = $out['subscription'];
        $lines[] = ['kind' => 'subscription', 'description' => $in['subscription']['description'] ?? 'Custom subscription: platform access, hosting, maintenance, standard support and the contracted scope (per month)',
            'quantity' => '1', 'normal_price_minor' => (int) ($sub['proposed_minor'] ?? 0), 'pilot_price_minor' => $sub['pilot_minor'],
            'pilot_price_expires_at' => $sub['pilot_minor'] !== null ? ($in['subscription']['discount_expiry_date'] ?? null) : null,
            'is_recurring' => true, 'billing_period' => $period, 'position' => $pos++];
        $terms = $in['credit_terms'] ?? [];
        $lines[] = ['kind' => 'included_credits', 'description' => 'Included AI credits', 'quantity' => Credits::of($sub['included_credits'])->value, 'normal_price_minor' => 0,
            'is_recurring' => true, 'billing_period' => $terms['usage_period'] ?? 'monthly', 'position' => $pos++,
            'metadata' => ['credits' => $sub['included_credits'], 'eligible_actions' => $terms['eligible_actions'] ?? $this->billableActions(),
                'usage_period' => $terms['usage_period'] ?? 'monthly', 'rollover' => (bool) ($terms['rollover'] ?? false), 'validity_days' => $terms['validity_days'] ?? null]];
        foreach ($out['bundles'] as $b) {
            $lines[] = ['kind' => 'prepaid_bundle_option', 'description' => 'Prepaid AI credit bundle: '.$b['name'], 'quantity' => '1', 'normal_price_minor' => $b['price_minor'],
                'is_recurring' => false, 'position' => $pos++, 'metadata' => ['credits' => $b['credits'], 'validity_days' => $b['validity_days']]];
        }
        $lines[] = ['kind' => 'payg_rate', 'description' => 'Pay-as-you-go AI usage beyond the balance (when enabled by your control)', 'quantity' => '1', 'normal_price_minor' => 0,
            'is_recurring' => false, 'position' => $pos++, 'metadata' => ['price_per_credit' => $out['credits']['payg_price_per_credit']]];
        foreach ($in['custom_development'] ?? [] as $l) {
            $lines[] = ['kind' => 'custom_development', 'description' => 'Custom development: '.($l['description'] ?? ''), 'quantity' => '1', 'normal_price_minor' => (int) ($l['price_minor'] ?? 0), 'is_recurring' => false, 'position' => $pos++];
        }
        foreach ($in['integrations'] ?? [] as $l) {
            $lines[] = ['kind' => 'integration', 'description' => 'Integration: '.($l['description'] ?? ''), 'quantity' => '1', 'normal_price_minor' => (int) ($l['price_minor'] ?? 0), 'is_recurring' => false, 'position' => $pos++];
        }
        foreach ($in['support_addons'] ?? [] as $l) {
            $monthly = (bool) ($l['is_recurring'] ?? true);
            $lines[] = ['kind' => 'support_addon', 'description' => (trim((string) ($l['description'] ?? '')) ?: 'Support add-on').($monthly ? ' (per month)' : ' (one time)'), 'quantity' => '1',
                'normal_price_minor' => (int) ($l['price_minor'] ?? 0), 'is_recurring' => $monthly, 'billing_period' => $period, 'position' => $pos++];
        }

        return $lines;
    }

    /** Customer-facing sections (explicit whitelist). */
    public function sections(Proposal $p): array
    {
        $p->loadMissing('lines', 'lead');
        $rate = $p->fx_rate !== null ? (string) $p->fx_rate : null;
        $content = $p->content ?? [];
        $money = fn (?int $minor) => MoneyView::of($minor, $rate, $p->currency);
        $line = fn ($l) => [
            'description' => $l->description,
            'normal_price' => $money((int) $l->normal_price_minor),
            'pilot_price' => $l->pilot_price_minor !== null ? $money((int) $l->pilot_price_minor) : null,
            'pilot_price_expires_at' => $l->pilot_price_expires_at?->toDateString(),
            'recurring' => (bool) $l->is_recurring, 'billing_period' => $l->billing_period,
        ];
        $by = fn (string ...$kinds) => $p->lines->whereIn('kind', $kinds)->values();
        $included = $by('included_credits')->first();
        $meta = $included?->metadata ?? [];
        $payg = $by('payg_rate')->first();
        $actionLabels = ActionType::pluck('label', 'key');
        $item = fn (string $label, $value) => ['label' => $label, 'value' => $value];
        $day = fn ($d) => $d?->format('j M Y');
        // Only a customer who asked for a pilot reads about a pilot
        $pilot = self::isPilot($p);

        return array_values(array_filter([
            ['key' => 'pilot_scope', 'title' => $pilot ? self::SECTIONS['pilot_scope'] : 'Scope', 'body' => $content['pilot_scope'] ?? null, 'items' => array_values(array_filter([
                isset($content['inclusions']) ? $item('Included', $content['inclusions']) : null,
                isset($content['exclusions']) ? $item('Not included', $content['exclusions']) : null,
                isset($content['third_party_dependencies']) ? $item('Third-party dependencies', $content['third_party_dependencies']) : null,
                isset($content['minimum_outcome']) ? $item($pilot ? 'Minimum pilot outcome' : 'What makes it a success', $content['minimum_outcome']) : null,
            ]))],
            $by('implementation_fee', 'custom_development', 'integration')->isEmpty() && empty($content['implementation']) ? null
                : ['key' => 'implementation', 'title' => self::SECTIONS['implementation'], 'body' => $content['implementation'] ?? null,
                    'lines' => $by('implementation_fee', 'custom_development', 'integration')->map($line)->all()],
            ['key' => 'subscription', 'title' => self::SECTIONS['subscription'], 'body' => $content['subscription'] ?? null,
                'lines' => $by('subscription', 'support_addon')->map($line)->all(),
                'items' => [$item('Billing period', ucfirst($p->billing_period)), $item('Support level', $content['support_level'] ?? 'Standard support'), $item('Capacity', $content['capacity'] ?? 'As scoped above')]],
            ['key' => 'included_ai_allowance', 'title' => self::SECTIONS['included_ai_allowance'], 'items' => [
                $item('Credit quantity', Credits::of($meta['credits'] ?? 0)->display().' credits per '.(['monthly' => 'month', 'quarterly' => 'quarter', 'annual' => 'year'][$meta['usage_period'] ?? 'monthly'] ?? 'period')),
                ...(($perReview = $p->credit_terms['credits_per_unit']['application_review'] ?? RateCard::with('lines')->find($p->rate_card_id)?->creditsPerUnit('application_review')) !== null
                    ? [$item('One AI application review', Credits::of($perReview)->display().' credits')] : []),
                $item('Eligible actions', collect($meta['eligible_actions'] ?? [])->map(fn ($k) => $actionLabels[$k] ?? $k)->implode(', ') ?: 'AI-assisted application review'),
                $item('Usage period', ucfirst($meta['usage_period'] ?? 'monthly')),
                $item('Rollover', ! empty($meta['rollover']) ? 'Unused included credits roll over once into the next period' : 'Unused included credits expire at the end of the period'),
                $item('Validity', isset($meta['validity_days']) ? $meta['validity_days'].' days' : 'Until the end of the usage period'),
            ]],
            ['key' => 'additional_ai_usage', 'title' => self::SECTIONS['additional_ai_usage'], 'lines' => $by('prepaid_bundle_option')->map(fn ($l) => $line($l) + [
                'credits' => Credits::of($l->metadata['credits'] ?? 0)->display(), 'validity_days' => $l->metadata['validity_days'] ?? null])->all(),
                'items' => [
                    $item('Pay-as-you-go rate', $payg ? MoneyView::unit((string) ($payg->metadata['price_per_credit'] ?? '0'), $rate)['display'].' per credit' : '—'),
                    $item('When credits run out', $this->exhaustionText($p)),
                ]],
            ['key' => 'controls', 'title' => self::SECTIONS['controls'], 'items' => [
                $item('Control when credits run out', self::CONTROL_LABELS[$p->control_mode] ?? 'Not selected'),
                $item('Alerts', 'At 70%, 85% and 100% of the period\'s credits'),
                $item('Administrator approvals', $p->control_mode === 'admin_approval' ? 'Your account administrator approves any additional usage' : 'Available on request'),
                $item('Auto-recharge', $pilot ? 'Not offered for this pilot' : 'Not offered'),
                $item('Monthly spending cap', $p->monthly_cap_minor ? MoneyView::of((int) $p->monthly_cap_minor, $rate)['display'] : ($p->control_mode === 'capped_payg' ? 'Required' : 'Not applicable')),
                $item('Usage reporting', 'Credits by program and AI action in Billing & AI usage'),
            ]],
            ['key' => 'pilot_terms', 'title' => $pilot ? self::SECTIONS['pilot_terms'] : 'Terms', 'items' => array_values(array_filter([
                $item($pilot ? 'Pilot period' : 'Period', ($day($p->pilot_start) ?? 'On launch').' – '.($day($p->pilot_end) ?? 'as agreed')),
                $p->discount_expiry_date ? $item($pilot ? 'Pilot price ends' : 'Introductory price ends', $day($p->discount_expiry_date).' (then the normal price applies; never extended automatically)') : null,
                $item('Review date', $p->review_after_days.' days after launch'),
                $item('Renewal method', $content['renewal_method'] ?? 'A renewal proposal based on actual usage, prepared before '.($pilot ? 'the pilot' : 'this period').' ends'),
                $item('Scope changes', $content['scope_change_process'] ?? 'Changes to scope are quoted separately and agreed in writing'),
                $item('Valid until', $day($p->valid_until)),
            ]))],
        ]));
    }

    /** A pilot (asked for as one, or as a focused first phase), and not the renewal of a contract. */
    public static function isPilot(Proposal $p): bool
    {
        if (! empty($p->calculator_snapshot['input']['content']['renewal_of_contract'] ?? null)) return false;

        return ! $p->lead || $p->lead->source !== 'request_proposal' || RequestBrief::of($p->lead)->get('readiness') === 'pilot';
    }

    private function exhaustionText(Proposal $p): string
    {
        return match ($p->control_mode) {
            'hard_stop' => 'AI actions pause until you add credits.',
            'admin_approval' => 'AI actions pause and your account administrator is asked to approve a prepaid bundle or a limited pay-as-you-go continuation.',
            'capped_payg' => 'AI actions continue at the pay-as-you-go rate up to your monthly spending cap, then pause.',
            'auto_recharge' => 'A prepaid bundle is bought automatically.',
            default => 'To be agreed before launch.',
        };
    }

    private function billableActions(): array
    {
        return ActionType::where('is_billable', true)->where('active', true)->pluck('key')->all();
    }

    public static function contentFromScope(?\App\Modules\Commercial\Models\Scope $scope): array
    {
        if (! $scope) return [];
        $join = fn ($v) => is_array($v) ? implode('; ', array_map(fn ($x) => is_array($x) ? ($x['description'] ?? json_encode($x)) : (string) $x, $v)) : $v;

        return array_filter([
            'pilot_scope' => $scope->summary, 'minimum_outcome' => $scope->minimum_outcome, 'inclusions' => $join($scope->inclusions),
            'exclusions' => $join($scope->exclusions), 'third_party_dependencies' => $join($scope->third_party_dependencies),
        ]);
    }

    public static function validUntil(): string
    {
        return Carbon::today()->addDays((int) config('commercial.proposals.valid_days', 30))->toDateString();
    }

    public static function dec(mixed $v): string { return Dec::input($v); }
}
