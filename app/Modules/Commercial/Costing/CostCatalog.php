<?php

namespace App\Modules\Commercial\Costing;

use App\Modules\Commercial\Models\CostItem;
use App\Modules\Commercial\Models\StaffRate;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Platform operating cost and staff time, allocated to one customer by driver share. */
class CostCatalog
{
    public const DRIVERS = ['applications', 'documents', 'storage_gb', 'users', 'programs', 'equal', 'fixed'];

    public function items(?CarbonInterface $at = null)
    {
        $date = ($at ?? now())->toDateString();

        return CostItem::whereDate('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))->get();
    }

    /**
     * Monthly platform cost attributable to a customer.
     * @param array $customer   driver values for this customer (applications, documents, storage_gb, users, programs)
     * @param array $platform   platform totals for the same drivers (INCLUDING this customer); defaults from DB counts + customer
     * @param int   $customers  number of customers sharing `equal` items (including this one)
     * @return array{total:Micros, items:array}
     */
    public function allocate(array $customer, ?array $platform = null, ?int $customers = null, ?CarbonInterface $at = null): array
    {
        $platform ??= $this->platformTotals($customer);
        $customers ??= max(1, (int) DB::table('commercial_contracts')->where('status', 'active')->count() + 1);
        $total = Micros::zero();
        $lines = [];
        foreach ($this->items($at) as $item) {
            $driver = $item->allocation_driver;
            $amount = Micros::of((int) $item->monthly_amount_micros);
            $share = match ($driver) {
                'fixed' => '1',
                'equal' => Dec::div(1, $customers),
                default => Dec::cmp(Dec::input($platform[$driver] ?? 0), 0) > 0
                    ? Dec::min(1, Dec::div(Dec::input($customer[$driver] ?? 0), Dec::input($platform[$driver])))
                    : '0',
            };
            $allocated = $amount->multiply($share);
            $total = $total->add($allocated);
            $lines[] = ['cost_item_id' => $item->id, 'name' => $item->name, 'category' => $item->category, 'driver' => $driver, 'share' => Dec::fixed($share, 6), 'micros' => $allocated->value];
        }

        return ['total' => $total, 'items' => $lines];
    }

    /** Current platform driver totals from existing tables (read-only), plus the prospective customer. */
    public function platformTotals(array $customer = []): array
    {
        $count = fn (string $table) => Schema::hasTable($table) ? (int) DB::table($table)->count() : 0;

        return [
            'applications' => $count('program_applications') + (int) ($customer['applications'] ?? 0),
            'documents' => $count('application_documents') + (int) ($customer['documents'] ?? 0),
            'users' => $count('users') + (int) ($customer['users'] ?? 0),
            'programs' => $count('programs') + (int) ($customer['programs'] ?? 0),
            'storage_gb' => Dec::input($customer['storage_gb'] ?? 0),
        ];
    }

    public function staffRate(string $role, ?CarbonInterface $at = null): ?StaffRate
    {
        $date = ($at ?? now())->toDateString();

        return StaffRate::where('role', $role)->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))->orderByDesc('effective_from')->first();
    }

    /** Roles that have a rate today, newest first. */
    public function staffRoles(): \Illuminate\Support\Collection
    {
        $today = now()->toDateString();

        return StaffRate::whereDate('effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->orderByDesc('effective_from')->pluck('role')->unique()->values();
    }

    /**
     * Cost of hours by role. Unknown roles are reported so the calculator can flag them.
     * @param array<int,array{role:string,hours:string|int}> $hours
     * @return array{total:Micros, lines:array, unknown_roles:string[]}
     */
    public function hoursCost(array $hours, ?CarbonInterface $at = null): array
    {
        $total = Micros::zero();
        $lines = [];
        $unknown = [];
        foreach ($hours as $h) {
            $role = (string) ($h['role'] ?? '');
            $qty = Dec::input($h['hours'] ?? 0);
            $rate = $this->staffRate($role, $at);
            if (! $rate) { $unknown[] = $role; continue; }
            $cost = Micros::of((int) $rate->hourly_cost_micros)->multiply($qty);
            $total = $total->add($cost);
            $lines[] = ['role' => $role, 'hours' => $qty, 'hourly_cost_micros' => (int) $rate->hourly_cost_micros, 'micros' => $cost->value];
        }

        return ['total' => $total, 'lines' => $lines, 'unknown_roles' => array_values(array_unique($unknown))];
    }
}
