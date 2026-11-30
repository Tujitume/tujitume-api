<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial module, part 1: staff permissions, org flags, leads and scopes, cost knowledge, policies and rate cards.
 * Money: integer minor units (*_minor). Costs: integer micro-units (*_micros, 1,000,000 = 1.00). Credits: decimal(18,4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_staff_permissions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('admin_id');
            $t->string('permission', 20); // manage | approve | finance
            $t->unsignedBigInteger('assigned_by')->nullable();
            $t->timestamps();
            $t->unique(['admin_id', 'permission']);
        });

        Schema::create('commercial_org_flags', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id')->unique();
            $t->boolean('is_internal')->default(false);
            $t->string('enforcement', 10)->nullable(); // null = global setting; off | warn | enforce
            $t->text('note')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_leads', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 32)->unique();
            $t->string('source', 20); // start_pilot | request_proposal
            $t->string('org_name', 190);
            $t->string('country', 80)->nullable();
            $t->string('sector', 120)->nullable();
            $t->string('contact_name', 120);
            $t->string('contact_email', 190)->index();
            $t->string('contact_phone', 40)->nullable();
            $t->string('contact_role', 120)->nullable();
            $t->json('qualification')->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 20)->default('new')->index();
            $t->unsignedBigInteger('owner_admin_id')->nullable();
            $t->unsignedBigInteger('organization_id')->nullable()->index();
            $t->unsignedBigInteger('demo_request_id')->nullable()->index();
            $t->json('integration_tags')->nullable();
            $t->text('staff_notes')->nullable();
            $t->timestamp('consent_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->json('utm')->nullable();
            $t->json('spam_flags')->nullable();
            $t->string('lost_reason', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_scopes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedInteger('version');
            $t->text('summary')->nullable();
            $t->text('minimum_outcome')->nullable();
            $t->json('inclusions')->nullable();
            $t->json('exclusions')->nullable();
            $t->json('third_party_dependencies')->nullable();
            $t->json('volumes')->nullable(); // normal|high|exceptional → applications, documents, users, reviewers, review_rounds, milestones, verification_actions, ai_actions{action_type: units}
            $t->json('custom_development_items')->nullable(); // [{description, hours, separately_priced:true}]
            $t->json('integrations')->nullable();
            $t->string('ai_control_preference', 20)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['lead_id', 'version']);
        });

        Schema::create('commercial_cost_items', function (Blueprint $t) {
            $t->id();
            $t->string('category', 20); // hosting|database|storage|monitoring|backup|security|communications|other
            $t->string('name', 190);
            $t->bigInteger('monthly_amount_micros');
            $t->char('currency', 3)->default('USD');
            $t->string('allocation_driver', 20); // applications|documents|storage_gb|users|programs|equal|fixed
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_staff_rates', function (Blueprint $t) {
            $t->id();
            $t->string('role', 60);
            $t->bigInteger('hourly_cost_micros');
            $t->char('currency', 3)->default('USD');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['role', 'effective_from']);
        });

        Schema::create('commercial_time_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->unsignedBigInteger('organization_id')->nullable()->index();
            $t->unsignedBigInteger('contract_id')->nullable()->index();
            $t->string('type', 20); // implementation|support|account_management|custom_work
            $t->string('role', 60);
            $t->decimal('hours', 10, 2);
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->date('entry_date');
            $t->boolean('is_recurring_custom')->default(false);
            $t->string('note', 1000)->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_ai_cost_rates', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('version');
            $t->string('provider', 40);
            $t->string('model', 160)->default('*');
            $t->string('unit', 20); // input_token|output_token|ocr_page|document_page|request|storage_gb_month
            $t->bigInteger('unit_cost_micros_per_million'); // micros per 1,000,000 units (token prices are tiny)
            $t->char('currency', 3)->default('USD');
            $t->boolean('is_free_tier')->default(false);
            $t->string('status', 20)->default('draft'); // draft|pending_approval|active|retired
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamps();
            $t->index(['provider', 'model', 'unit', 'status']);
        });

        Schema::create('commercial_allocation_rules', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('version');
            $t->string('component', 40); // ocr_document_tools|retries_storage_monitoring|billing_support
            $t->string('method', 20); // pct_of_direct|fixed_per_unit|per_period
            $t->decimal('value', 18, 6); // pct (e.g. 25.000000) or micros per unit / per period
            $t->string('status', 20)->default('draft');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_action_types', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique();
            $t->string('label', 120);
            $t->string('unit', 20); // per_application|per_page|per_call|per_task
            $t->boolean('is_billable')->default(true);
            $t->boolean('active')->default(true);
            $t->bigInteger('reference_loaded_cost_micros')->nullable(); // Q-REFCOST: paid-provider-equivalent per unit
            $t->timestamps();
        });

        Schema::create('commercial_policies', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('version')->unique();
            $t->string('status', 20)->default('draft'); // draft|pending_approval|active|retired
            $t->decimal('prepaid_factor', 8, 4)->default('2.0000');
            $t->decimal('payg_factor', 8, 4)->default('2.2500');
            $t->decimal('volume_factor_min', 8, 4)->default('1.7500');
            $t->decimal('volume_factor_max', 8, 4)->default('2.0000');
            $t->decimal('credit_value', 12, 4)->default('1.0000'); // 1 credit = 1.00 USD of prepaid-rate value
            $t->json('min_subscription_minor')->nullable(); // {"USD": 100000}
            $t->decimal('min_gross_margin_pct', 6, 2)->nullable();
            $t->decimal('impl_target_margin_pct', 6, 2)->nullable();
            $t->decimal('contingency_pct', 6, 2)->nullable();
            $t->unsignedTinyInteger('max_pilot_discount_months')->default(6);
            $t->json('alert_thresholds')->nullable(); // [70,85,100]
            $t->string('default_control', 20)->default('admin_approval');
            $t->unsignedInteger('reservation_ttl_minutes')->default(30);
            $t->json('charge_policy')->nullable(); // {"retry":false,"failure":false,"internal_test":false,"system":false}
            $t->unsignedInteger('price_rounding_increment_minor')->default(100); // round recommendations to 1.00
            $t->unsignedInteger('default_credit_validity_days')->nullable(); // Q-EXPIRY: no default invented
            $t->decimal('renewal_increase_threshold_pct', 6, 2)->default('20.00');
            $t->decimal('renewal_decrease_threshold_pct', 6, 2)->default('40.00');
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('activated_at')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_credit_rate_cards', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('version')->unique();
            $t->string('status', 20)->default('draft');
            $t->unsignedBigInteger('policy_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('activated_at')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_credit_rate_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('rate_card_id')->index();
            $t->string('action_type', 40);
            $t->decimal('credits_per_unit', 18, 4);
            $t->bigInteger('reference_loaded_cost_micros');
            $t->decimal('factor_used', 8, 4);
            $t->timestamps();
            $t->unique(['rate_card_id', 'action_type']);
        });

        Schema::create('commercial_plan_templates', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique(); // bronze|silver|gold — reserved, inactive
            $t->string('name', 120);
            $t->json('definition')->nullable();
            $t->boolean('active')->default(false);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['commercial_plan_templates', 'commercial_credit_rate_lines', 'commercial_credit_rate_cards', 'commercial_policies',
            'commercial_action_types', 'commercial_allocation_rules', 'commercial_ai_cost_rates', 'commercial_time_entries',
            'commercial_staff_rates', 'commercial_cost_items', 'commercial_scopes', 'commercial_leads', 'commercial_org_flags',
            'commercial_staff_permissions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
