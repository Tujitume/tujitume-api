<?php

namespace App\Console\Commands;

use App\Support\Options;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saved option values in their one canonical form (config/options.php). Older spellings (aliases) become the value;
 * values no list knows are only reported. Dry run unless --apply.
 *
 *   php artisan options:normalize            what would change, and the unknown values
 *   php artisan options:normalize --apply
 */
class NormalizeOptionValues extends Command
{
    protected $signature = 'options:normalize {--apply : Write the changes}';

    protected $description = 'Store saved dropdown values in the form of the shared option lists (config/options.php)';

    /** [table, column, list, holds a JSON list] */
    public const COLUMNS = [
        ['organizations', 'organization_type', 'organization_types', false],
        ['organizations', 'legal_structure', 'legal_structures', false],
        ['organization_kyc_details', 'legal_structure', 'legal_structures', false],
        ['entrepreneur_kyc_details', 'legal_structure', 'legal_structures', false],
        ['services', 'legal_structure', 'legal_structures', false],
        ['services', 'social_impact_areas', 'impact_areas', true],
        ['listings', 'business_type', 'legal_structures', false],
        ['listings', 'stage', 'business_stages', false],
        ['listings', 'y_turnover', 'turnover_ranges', false],
        ['listings', 'social_impact_areas', 'impact_areas', true],
        ['users', 'gender', 'genders', false],
        ['capital_profiles', 'org_type', 'capital_org_types', false],
        ['capital_profiles', 'inv_range', 'investment_ranges', true],
        ['capital_profiles', 'turnover_range', 'turnover_ranges', true],
        ['capital_profiles', 'startup_stage', 'business_stages', true],
        ['capital_profiles', 'sectors', 'sectors', true],
        ['capital_profiles', 'social_impact_areas', 'impact_areas', true],
        ['capital_offers', 'startup_stage', 'business_stages', true],
        ['capital_offers', 'sectors', 'sectors', true],
        ['investor_profiles', 'inv_range', 'investment_ranges', true],
        ['investor_profiles', 'turnover_range', 'turnover_ranges', true],
        ['investor_profiles', 'stage', 'business_stages', true],
        ['investor_profiles', 'interested_sectors', 'sectors', true],
        ['investor_profiles', 'social_impact_areas', 'impact_areas', true],
        ['program_applications', 'social_impact_areas', 'impact_areas', true],
        ['program_applications', 'stage', 'business_stages', false],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $changedTotal = 0;
        $rows = [];

        foreach (self::COLUMNS as [$table, $column, $list, $json]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) continue;
            $changed = 0;
            $unknown = [];
            DB::table($table)->select(['id', $column])->whereNotNull($column)->orderBy('id')
                ->chunkById(500, function ($chunk) use ($table, $column, $list, $json, $apply, &$changed, &$unknown) {
                    foreach ($chunk as $row) {
                        $raw = $row->{$column};
                        if ($json) {
                            $values = is_string($raw) ? json_decode($raw, true) : $raw;
                            if (! is_array($values)) continue;
                            $new = Options::normalizeMany($list, $values);
                            foreach ($new as $v) if (! Options::isKnown($list, $v)) $unknown[(string) $v] = true;
                            if ($new === array_values($values)) continue;
                            $changed++;
                            if ($apply) DB::table($table)->where('id', $row->id)->update([$column => json_encode($new)]);
                        } else {
                            if ($raw === '') continue;
                            $new = Options::normalize($list, $raw);
                            if (! Options::isKnown($list, $new)) $unknown[(string) $raw] = true;
                            if ($new === $raw) continue;
                            $changed++;
                            if ($apply) DB::table($table)->where('id', $row->id)->update([$column => $new]);
                        }
                    }
                });
            $changedTotal += $changed;
            $rows[] = ["{$table}.{$column}", $list, $changed, implode(', ', array_slice(array_keys($unknown), 0, 8)).(count($unknown) > 8 ? ' …' : '')];
        }

        $this->table(['Column', 'List', $apply ? 'Changed' : 'Would change', 'Unknown values (left as they are)'], $rows);
        $this->info(($apply ? 'Changed ' : 'Would change ').$changedTotal.' row(s).'.($apply ? '' : ' Run with --apply to write.'));

        return self::SUCCESS;
    }
}
