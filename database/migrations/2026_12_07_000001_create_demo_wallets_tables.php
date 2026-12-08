<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The test money of 7-day demo accounts (DemoMoney). These wallets exist only here: they are never created at the
 * payment provider, every account starts with "demo-", and they are deleted with the demo. Real money never touches them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('demo_wallets')) {
            Schema::create('demo_wallets', function (Blueprint $t) {
                $t->id();
                $t->string('account', 64)->unique();
                $t->unsignedBigInteger('organization_id')->nullable()->index();
                $t->unsignedBigInteger('user_id')->nullable()->index();
                $t->string('label', 191)->nullable();
                $t->decimal('balance', 18, 2)->default(0);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('demo_wallet_entries')) {
            Schema::create('demo_wallet_entries', function (Blueprint $t) {
                $t->id();
                $t->string('account', 64)->index();
                $t->decimal('amount', 18, 2); // + in, - out
                $t->decimal('balance_after', 18, 2);
                $t->string('kind', 40); // opening, deposit, transfer_in, transfer_out, payout
                $t->string('reference', 100)->nullable()->index();
                $t->string('counterparty', 100)->nullable();
                $t->string('narration', 191)->nullable();
                $t->timestamps();
            });
        } else {
            // An earlier demo-wallet migration (2026_12_01_000301, since removed from the code) made a smaller table
            Schema::table('demo_wallet_entries', function (Blueprint $t) {
                if (! Schema::hasColumn('demo_wallet_entries', 'balance_after')) $t->decimal('balance_after', 18, 2)->default(0)->after('amount');
                if (! Schema::hasColumn('demo_wallet_entries', 'counterparty')) $t->string('counterparty', 100)->nullable()->after('reference');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_wallet_entries');
        Schema::dropIfExists('demo_wallets');
    }
};
