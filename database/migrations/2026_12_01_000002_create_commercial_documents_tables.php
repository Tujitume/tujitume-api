<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commercial module, part 2: proposals, lines, concessions, approvals, contracts, bundle options. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_proposals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('organization_id')->nullable()->index();
            $t->string('number', 32);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('previous_version_id')->nullable();
            $t->string('status', 20)->default('draft')->index();
            $t->char('currency', 3)->default('USD');
            $t->string('billing_period', 12)->default('monthly');
            $t->date('valid_until')->nullable();
            $t->date('pilot_start')->nullable();
            $t->date('pilot_end')->nullable();
            $t->date('discount_expiry_date')->nullable();
            $t->unsignedSmallInteger('review_after_days')->default(60);
            $t->string('control_mode', 20)->nullable();
            $t->bigInteger('monthly_cap_minor')->nullable();
            $t->json('credit_terms')->nullable(); // included_credits_per_period, usage_period, rollover, validity_days, eligible_actions
            $t->json('commitment')->nullable();
            $t->json('content')->nullable(); // customer-facing texts per section (scope, terms, renewal method, scope-change process)
            $t->json('calculator_snapshot')->nullable(); // INTERNAL
            $t->json('margin_snapshot')->nullable(); // INTERNAL
            $t->json('violations')->nullable(); // INTERNAL
            $t->unsignedBigInteger('policy_id')->nullable();
            $t->unsignedBigInteger('rate_card_id')->nullable();
            $t->decimal('fx_rate', 18, 8)->nullable();
            $t->unsignedBigInteger('fx_rate_id')->nullable();
            $t->string('share_token', 64)->nullable()->unique();
            $t->string('pdf_path')->nullable();
            $t->unsignedBigInteger('prepared_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->json('acceptance_meta')->nullable();
            $t->timestamps();
            $t->unique(['number', 'version']);
        });

        Schema::create('commercial_proposal_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('proposal_id')->index();
            $t->string('kind', 30); // implementation_fee|subscription|included_credits|prepaid_bundle_option|payg_rate|custom_development|integration|support_addon|other
            $t->string('description', 500);
            $t->decimal('quantity', 18, 4)->default('1.0000');
            $t->bigInteger('normal_price_minor')->default(0);
            $t->bigInteger('pilot_price_minor')->nullable();
            $t->date('pilot_price_expires_at')->nullable();
            $t->boolean('is_recurring')->default(false);
            $t->string('billing_period', 12)->nullable();
            $t->json('metadata')->nullable(); // credits, eligible_actions, usage_period, rollover, validity_days (factor kept INTERNAL)
            $t->unsignedInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('commercial_concessions', function (Blueprint $t) {
            $t->id();
            $t->string('subject_type', 20); // proposal|contract
            $t->unsignedBigInteger('subject_id');
            $t->string('type', 40); // discount|factor_below_standard|volume_pricing|subscription_below_minimum|extended_pilot|waived_fee|other
            $t->string('violation_code', 60)->nullable();
            $t->string('standard_value', 120)->nullable();
            $t->string('agreed_value', 120)->nullable();
            $t->text('reason');
            $t->text('strategic_reason')->nullable();
            $t->json('commitment')->nullable();
            $t->string('status', 20)->default('pending'); // pending|approved|rejected|expired
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->date('expires_at')->nullable();
            $t->timestamps();
            $t->index(['subject_type', 'subject_id']);
        });

        Schema::create('commercial_approvals', function (Blueprint $t) {
            $t->id();
            $t->string('subject_type', 30); // proposal|policy|rate_card|ai_cost_rate|allocation_rule|allotment
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->string('decision', 20)->nullable(); // approved|rejected|changes_requested (null = open)
            $t->json('violations')->nullable();
            $t->text('comment')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['subject_type', 'subject_id']);
        });

        Schema::create('commercial_contracts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id')->nullable()->index();
            $t->unsignedBigInteger('proposal_id')->nullable()->index();
            $t->unsignedBigInteger('lead_id')->nullable();
            $t->string('plan_code', 20)->default('custom'); // custom now; bronze|silver|gold reserved
            $t->string('status', 20)->default('pending')->index();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->date('pilot_end_date')->nullable();
            $t->string('billing_period', 12)->default('monthly');
            $t->bigInteger('subscription_minor');
            $t->bigInteger('pilot_subscription_minor')->nullable();
            $t->date('discount_expiry_date')->nullable();
            $t->bigInteger('implementation_fee_minor')->default(0);
            $t->char('currency', 3)->default('USD');
            $t->string('control_mode', 20)->nullable(); // hard_stop|admin_approval|auto_recharge|capped_payg
            $t->bigInteger('monthly_cap_minor')->nullable();
            $t->json('auto_recharge')->nullable();
            $t->json('credit_terms')->nullable();
            $t->json('commitment')->nullable();
            $t->unsignedBigInteger('policy_id')->nullable();
            $t->unsignedInteger('policy_version')->nullable();
            $t->unsignedBigInteger('rate_card_id')->nullable();
            $t->unsignedInteger('rate_card_version')->nullable();
            $t->json('factors_snapshot')->nullable(); // INTERNAL
            $t->unsignedBigInteger('billing_contact_user_id')->nullable();
            $t->string('billing_email', 190)->nullable();
            $t->date('review_due_at')->nullable();
            $t->unsignedBigInteger('renewal_of_id')->nullable();
            $t->date('next_invoice_date')->nullable();
            $t->timestamp('signed_at')->nullable();
            $t->json('signed_meta')->nullable();
            $t->timestamp('launched_at')->nullable();
            $t->unsignedBigInteger('launched_by')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_bundle_options', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->nullable()->index();
            $t->unsignedBigInteger('proposal_id')->nullable()->index();
            $t->string('name', 120);
            $t->decimal('credits', 18, 4);
            $t->bigInteger('price_minor');
            $t->char('currency', 3)->default('USD');
            $t->decimal('factor', 8, 4); // INTERNAL
            $t->unsignedInteger('validity_days')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('commercial_pilot_reviews', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->unique();
            $t->date('due_at');
            $t->string('status', 20)->default('open'); // open|done
            $t->json('report')->nullable();
            $t->text('outcome_notes')->nullable();
            $t->unsignedBigInteger('completed_by')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['commercial_pilot_reviews', 'commercial_bundle_options', 'commercial_contracts', 'commercial_approvals',
            'commercial_concessions', 'commercial_proposal_lines', 'commercial_proposals'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
