<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference data the module needs to run. No business numbers are invented (Principle 12): the draft policy has NULL
 * margins / minimum subscription / contingency / credit validity, and action types have NULL reference costs, so no
 * proposal can be approved until staff set and approve them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        // Metering-point inventory (docs/commercial/DISCOVERY.md §2.2). Q-UNITS / Q-IMPORTAI: only reviews are billable at first.
        $actions = [
            ['application_review', 'Application review', 'per_application', true],
            ['document_analysis', 'Document analysis', 'per_page', false],
            ['ocr_page', 'OCR page', 'per_page', false],
            ['eligibility_check', 'Eligibility check', 'per_application', false],
            ['summary_or_report', 'Summary or report', 'per_task', false],
            ['knowledge_task', 'Assistant task', 'per_call', false],
            ['import_mapping', 'Import mapping', 'per_call', false],
            ['provider_probe', 'Provider health check', 'per_call', false],
        ];
        foreach ($actions as [$key, $label, $unit, $billable]) {
            DB::table('commercial_action_types')->insertOrIgnore([
                'key' => $key, 'label' => $label, 'unit' => $unit, 'is_billable' => $billable, 'active' => true,
                'reference_loaded_cost_micros' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        if (! DB::table('commercial_policies')->exists()) {
            DB::table('commercial_policies')->insert([
                'version' => 1, 'status' => 'draft',
                'prepaid_factor' => '2.0000', 'payg_factor' => '2.2500', 'volume_factor_min' => '1.7500', 'volume_factor_max' => '2.0000',
                'credit_value' => '1.0000', 'max_pilot_discount_months' => 6, 'alert_thresholds' => json_encode([70, 85, 100]),
                'default_control' => 'admin_approval', 'reservation_ttl_minutes' => 30,
                'charge_policy' => json_encode(['retry' => false, 'failure' => false, 'internal_test' => false, 'system' => false]),
                'price_rounding_increment_minor' => 100,
                'notes' => 'Seeded draft. Set min_gross_margin_pct, impl_target_margin_pct, contingency_pct, min_subscription_minor and default_credit_validity_days, then request approval.',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach (['bronze' => 'Bronze', 'silver' => 'Silver', 'gold' => 'Gold'] as $code => $name) {
            DB::table('commercial_plan_templates')->insertOrIgnore(['code' => $code, 'name' => $name, 'active' => false, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Free-tier / local providers stay listed with cost 0 (actual cost); the rate card uses reference costs instead.
        if (! DB::table('commercial_ai_cost_rates')->exists()) {
            $rows = [];
            foreach (['groq', 'amari', 'cerebras', 'cloudflare', 'mistral', 'gemini', 'openrouter', 'ollama', 'import_ai'] as $provider) {
                foreach (['input_token', 'output_token'] as $unit) {
                    $rows[] = ['version' => 1, 'provider' => $provider, 'model' => '*', 'unit' => $unit, 'unit_cost_micros_per_million' => 0,
                        'currency' => 'USD', 'is_free_tier' => true, 'status' => 'active', 'effective_from' => '2026-01-01',
                        'created_at' => $now, 'updated_at' => $now];
                }
            }
            foreach (['ocr_page', 'document_page'] as $unit) {
                $rows[] = ['version' => 1, 'provider' => 'local', 'model' => '*', 'unit' => $unit, 'unit_cost_micros_per_million' => 0,
                    'currency' => 'USD', 'is_free_tier' => true, 'status' => 'active', 'effective_from' => '2026-01-01',
                    'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('commercial_ai_cost_rates')->insert($rows);
        }

        // Approved default (Q-STAFF): existing platform admins can manage the commercial console; approve/finance are assigned explicitly.
        if (Schema::hasTable('admins')) {
            foreach (DB::table('admins')->pluck('id') as $adminId) {
                DB::table('commercial_staff_permissions')->insertOrIgnore(['admin_id' => $adminId, 'permission' => 'manage', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        // Reference data is removed with the tables (part 1 down()).
    }
};
