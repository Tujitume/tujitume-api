<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer without a Tujitume account yet (a demo customer who accepted a proposal) pays the first invoice from an
 * emailed link, without signing in; the full account opens once it is paid (owner, 2026-12-08).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('commercial_invoices', 'pay_token')) return;
        Schema::table('commercial_invoices', function (Blueprint $t) {
            $t->string('pay_token', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('commercial_invoices', 'pay_token')) return;
        Schema::table('commercial_invoices', function (Blueprint $t) {
            $t->dropUnique(['pay_token']);
            $t->dropColumn('pay_token');
        });
    }
};
