<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Funding and Mentorship Setup (Phase 10C): a coach's mentorship sessions are paid like coach review fees, through a
 * Business Coach payment order. Adds 'mentorship' to reviewer_orders.order_type (round_review and site_visit stay).
 * Rolling back turns mentorship orders into nothing else: it refuses while any exist, so no order is lost or changed.
 */
return new class extends Migration
{
    private const NEW = ['round_review', 'site_visit', 'mentorship'];
    private const OLD = ['round_review', 'site_visit'];

    public function up(): void
    {
        $this->allow(self::NEW);
    }

    public function down(): void
    {
        if (DB::table('reviewer_orders')->where('order_type', 'mentorship')->exists()) {
            throw new \RuntimeException('Mentorship payment orders exist: settle or remove them before rolling this migration back.');
        }
        $this->allow(self::OLD);
    }

    private function allow(array $values): void
    {
        $list = implode(',', array_map(fn ($value) => "'{$value}'", $values));
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE reviewer_orders MODIFY order_type ENUM({$list}) NOT NULL");
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE reviewer_orders DROP CONSTRAINT IF EXISTS reviewer_orders_order_type_check');
            DB::statement("ALTER TABLE reviewer_orders ADD CONSTRAINT reviewer_orders_order_type_check CHECK (order_type IN ({$list}))");
        } elseif ($driver === 'sqlite') {
            // SQLite keeps the enum as a CHECK constraint: rebuild the table with the new list, keeping its indexes
            $sql = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'reviewer_orders'")->sql;
            $rebuilt = preg_replace('/("order_type"\s+varchar[^,]*?check\s*\(\s*"order_type"\s+in\s*\()[^)]*(\))/i', '${1}'.$list.'${2}', $sql, 1, $count);
            if (! $count) {
                return;
            }
            $indexes = collect(DB::select("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'reviewer_orders' AND sql IS NOT NULL"))->pluck('sql');
            $rebuilt = preg_replace('/^CREATE TABLE\s+"?reviewer_orders"?/i', 'CREATE TABLE "reviewer_orders_rebuild"', $rebuilt);
            DB::statement('PRAGMA foreign_keys = OFF');
            DB::statement($rebuilt);
            DB::statement('INSERT INTO reviewer_orders_rebuild SELECT * FROM reviewer_orders');
            DB::statement('DROP TABLE reviewer_orders');
            DB::statement('ALTER TABLE reviewer_orders_rebuild RENAME TO reviewer_orders');
            foreach ($indexes as $index) {
                DB::statement($index);
            }
            DB::statement('PRAGMA foreign_keys = ON');
        }
    }
};
