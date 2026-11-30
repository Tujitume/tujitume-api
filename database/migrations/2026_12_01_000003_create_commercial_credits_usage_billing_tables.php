<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial module, part 3: allotments, append-only credit ledger, balances, reservations, usage events (append-only),
 * cost allocations, continuation requests, invoices, payments, FX, alerts, numbering, metering failures, audit log.
 */
return new class extends Migration
{
    private const TABLES = ['commercial_credit_allotments', 'commercial_credit_ledger', 'commercial_balances', 'commercial_credit_reservations',
        'commercial_usage_events', 'commercial_cost_allocations', 'commercial_period_closes', 'commercial_continuation_requests',
        'commercial_invoices', 'commercial_invoice_lines', 'commercial_payments', 'commercial_fx_rates', 'commercial_alerts_sent',
        'commercial_number_sequences', 'commercial_metering_failures', 'commercial_audit_logs'];

    public function up(): void
    {
        // MySQL cannot roll back CREATE TABLE: a run that failed part way left some of these tables behind without
        // recording the migration. They are new and empty, so they are dropped and rebuilt; never when one holds data.
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) continue;
            if (\Illuminate\Support\Facades\DB::table($table)->exists()) {
                throw new \RuntimeException("{$table} already exists and contains data; not recreating it. Check the database before migrating.");
            }
            Schema::drop($table);
        }

        Schema::create('commercial_credit_allotments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id')->index();
            $t->unsignedBigInteger('contract_id')->index();
            $t->string('source', 20); // included|prepaid_bundle|goodwill|adjustment|rollover
            $t->decimal('credits_total', 18, 4);
            $t->decimal('credits_remaining', 18, 4);
            $t->string('period_key', 20)->nullable(); // e.g. 2026-12 for included credits
            $t->timestamp('valid_from');
            $t->timestamp('expires_at')->nullable();
            $t->boolean('rollover')->default(false);
            $t->bigInteger('price_minor')->default(0);
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->unsignedBigInteger('bundle_option_id')->nullable();
            $t->timestamp('expired_at')->nullable();
            $t->string('idempotency_key', 120)->unique();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_credit_ledger', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id')->index();
            $t->unsignedBigInteger('contract_id')->index();
            $t->unsignedBigInteger('allotment_id')->nullable()->index();
            $t->string('entry_type', 10); // allot|reserve|consume|release|expire|adjust|refund
            $t->decimal('credits', 18, 4); // signed change of AVAILABLE credits
            $t->unsignedBigInteger('usage_event_id')->nullable();
            $t->unsignedBigInteger('reservation_id')->nullable();
            $t->string('idempotency_key', 160)->unique();
            $t->decimal('balance_after', 18, 4);
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('commercial_balances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->unique();
            $t->unsignedBigInteger('organization_id')->index();
            $t->decimal('available', 18, 4)->default('0.0000');
            $t->decimal('reserved', 18, 4)->default('0.0000');
            $t->string('payg_period', 7)->nullable(); // YYYY-MM
            $t->decimal('payg_credits', 18, 4)->default('0.0000'); // PAYG credits used in payg_period (money = credits × PAYG price, rounded only on the invoice line)
            $t->decimal('payg_uninvoiced_credits', 18, 4)->default('0.0000');
            $t->timestamps();
        });

        Schema::create('commercial_credit_reservations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->index();
            $t->unsignedBigInteger('organization_id');
            $t->string('reference_key', 160)->unique();
            $t->string('action_type', 40);
            $t->decimal('credits', 18, 4);
            $t->string('charge_basis', 10); // prepaid|payg
            $t->string('status', 10)->default('open'); // open|settled|released
            $t->timestamp('expires_at');
            $t->timestamps();
        });

        Schema::create('commercial_usage_events', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('idempotency_key', 190)->unique();
            $t->unsignedBigInteger('organization_id')->nullable()->index();
            $t->unsignedBigInteger('contract_id')->nullable()->index();
            $t->unsignedBigInteger('program_id')->nullable()->index();
            $t->unsignedBigInteger('round_id')->nullable();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action_type', 40)->index();
            $t->decimal('units', 18, 4)->default('1.0000');
            $t->string('status', 10); // success|failed|cancelled
            $t->string('usage_class', 15); // customer|retry|failure|internal_test|system
            $t->string('provider', 40)->nullable();
            $t->string('model', 160)->nullable();
            $t->unsignedBigInteger('tokens_in')->default(0);
            $t->unsignedBigInteger('tokens_out')->default(0);
            $t->unsignedInteger('pages')->default(0);
            $t->bigInteger('direct_cost_micros')->default(0);
            $t->bigInteger('loaded_cost_micros')->default(0);
            $t->boolean('cost_estimated')->default(false);
            $t->boolean('free_tier')->default(false);
            $t->json('cost_components')->nullable();
            $t->decimal('credits_charged', 18, 4)->default('0.0000');
            $t->string('charge_basis', 10)->default('none'); // included|prepaid|payg|none
            $t->decimal('payg_credits', 18, 4)->default('0.0000'); // part of credits_charged billed as PAYG
            $t->bigInteger('payg_amount_minor')->default(0); // informational (half-up per event); invoices use Σ payg_credits × price, rounded once
            $t->boolean('shadow')->default(true); // recorded while enforcement was off
            $t->unsignedInteger('rate_card_version')->nullable();
            $t->unsignedInteger('cost_rate_version')->nullable();
            $t->unsignedInteger('allocation_version')->nullable();
            $t->unsignedInteger('policy_version')->nullable();
            $t->timestamp('occurred_at')->index();
            $t->string('reference_type', 40)->nullable();
            $t->string('reference_id', 64)->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['reference_type', 'reference_id']);
        });

        Schema::create('commercial_cost_allocations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id')->index();
            $t->string('period', 7);
            $t->string('component', 40);
            $t->bigInteger('amount_micros');
            $t->json('driver_values')->nullable();
            $t->timestamps();
            // Explicit name: the default one is 67 characters, over MySQL's 64-character identifier limit
            $t->unique(['organization_id', 'period', 'component'], 'commercial_cost_alloc_org_period_component_unique');
        });

        Schema::create('commercial_period_closes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id')->index();
            $t->string('period', 7);
            $t->json('summary')->nullable(); // INTERNAL margin snapshot
            $t->timestamps();
            $t->unique(['organization_id', 'period']);
        });

        Schema::create('commercial_continuation_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->index();
            $t->unsignedBigInteger('organization_id');
            $t->string('type', 20)->nullable(); // bundle|payg_continuation (set on decision)
            $t->unsignedBigInteger('bundle_option_id')->nullable();
            $t->bigInteger('approved_up_to_minor')->nullable();
            $t->decimal('payg_used_credits', 18, 4)->default('0.0000');
            $t->string('status', 10)->default('open'); // open|approved|declined|expired
            $t->string('reason', 40)->nullable();
            $t->timestamp('requested_at');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('expires_at')->nullable(); // open: request expiry; approved payg: continuation end
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('number', 32)->nullable()->unique();
            $t->unsignedBigInteger('organization_id')->nullable()->index();
            $t->unsignedBigInteger('contract_id')->nullable()->index();
            $t->string('kind', 20)->default('period'); // first|period|bundle|usage|manual
            $t->string('status', 10)->default('draft')->index();
            $t->char('currency', 3)->default('USD');
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            $t->date('issue_date')->nullable();
            $t->date('due_date')->nullable();
            $t->bigInteger('subtotal_minor')->default(0);
            $t->bigInteger('tax_minor')->default(0);
            $t->bigInteger('total_minor')->default(0);
            $t->bigInteger('amount_paid_minor')->default(0);
            $t->decimal('fx_rate_snapshot', 18, 8)->nullable(); // KES per USD
            $t->unsignedBigInteger('fx_rate_id')->nullable();
            $t->string('pdf_path')->nullable();
            $t->string('idempotency_key', 120)->nullable()->unique();
            $t->unsignedBigInteger('bundle_option_id')->nullable();
            $t->unsignedBigInteger('continuation_request_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_invoice_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id')->index();
            $t->string('kind', 30);
            $t->string('description', 500);
            $t->decimal('quantity', 18, 4)->default('1.0000');
            $t->bigInteger('unit_price_minor');
            $t->bigInteger('amount_minor');
            $t->json('usage_summary')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id')->index();
            $t->unsignedBigInteger('organization_id')->nullable()->index();
            $t->bigInteger('amount_minor');
            $t->char('currency', 3)->default('USD');
            $t->bigInteger('amount_kes')->nullable(); // whole shillings sent by STK
            $t->string('method', 10); // mpesa|bank|manual|stripe
            $t->string('reference', 120)->nullable()->unique();
            $t->string('provider_transaction_id', 120)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('status', 10)->default('pending'); // pending|succeeded|failed
            $t->string('failure_reason', 500)->nullable();
            $t->timestamp('received_at')->nullable();
            $t->unsignedBigInteger('recorded_by_admin_id')->nullable();
            $t->unsignedBigInteger('initiated_by_user_id')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_fx_rates', function (Blueprint $t) {
            $t->id();
            $t->char('base', 3);
            $t->char('quote', 3);
            $t->decimal('rate', 18, 8);
            $t->timestamp('effective_at');
            $t->string('source', 60);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['base', 'quote', 'effective_at']);
        });

        Schema::create('commercial_alerts_sent', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id');
            $t->string('period_key', 40);
            $t->string('alert', 40); // threshold_70|threshold_85|threshold_100|discount_30|...|exhausted|paused_owner_{round}
            $t->timestamp('sent_at');
            $t->unique(['contract_id', 'period_key', 'alert']);
        });

        Schema::create('commercial_number_sequences', function (Blueprint $t) {
            $t->id();
            $t->string('series', 30)->unique(); // e.g. INV-2026
            $t->unsignedBigInteger('last_number')->default(0);
            $t->timestamps();
        });

        Schema::create('commercial_metering_failures', function (Blueprint $t) {
            $t->id();
            $t->string('idempotency_key', 190)->nullable()->index();
            $t->json('payload');
            $t->string('error', 1000);
            $t->unsignedInteger('attempts')->default(1);
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('commercial_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('actor_type', 10); // admin|user|system
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('action', 80);
            $t->string('subject_type', 40)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['commercial_audit_logs', 'commercial_metering_failures', 'commercial_number_sequences', 'commercial_alerts_sent',
            'commercial_fx_rates', 'commercial_payments', 'commercial_invoice_lines', 'commercial_invoices',
            'commercial_continuation_requests', 'commercial_period_closes', 'commercial_cost_allocations', 'commercial_usage_events',
            'commercial_credit_reservations', 'commercial_balances', 'commercial_credit_ledger', 'commercial_credit_allotments'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
