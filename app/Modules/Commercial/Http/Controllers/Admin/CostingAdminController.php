<?php

namespace App\Modules\Commercial\Http\Controllers\Admin;

use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\AiCostRate;
use App\Modules\Commercial\Models\AllocationRule;
use App\Modules\Commercial\Models\CostItem;
use App\Modules\Commercial\Models\StaffRate;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Policy\RecordApprovals;
use App\Modules\Commercial\Pricing\RateCards;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Cost knowledge (finance): cost items, staff rates, AI cost rates, allocation rules, action types.
 * Amounts arrive as decimal strings in base currency and are stored as micros. AI cost rates and allocation rules are
 * versioned and need approval (draft → request → approve); cost items and staff rates are effective-dated and audited.
 */
class CostingAdminController extends Controller
{
    use Responds;

    private const MODELS = ['cost-items' => CostItem::class, 'staff-rates' => StaffRate::class, 'ai-cost-rates' => AiCostRate::class,
        'allocation-rules' => AllocationRule::class, 'action-types' => ActionType::class];

    public function index(Request $request, string $kind)
    {
        $class = self::MODELS[$kind] ?? abort(404);
        $q = $class::query()->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))->orderByDesc('id');

        return $this->ok(ucfirst(str_replace('-', ' ', $kind)).'.', $this->paginated($q->paginate($this->perPage()), fn ($m) => $this->present($kind, $m)));
    }

    public function store(Request $request, string $kind)
    {
        $class = self::MODELS[$kind] ?? abort(404);
        $data = $this->validated($request, $kind);
        $adminId = (int) $request->user('admin')->id;
        if (in_array($kind, ['ai-cost-rates', 'allocation-rules'], true)) {
            $data['status'] = 'draft';
            $data['version'] = (int) $class::max('version') + 1;
        }
        if ($kind !== 'action-types') $data['created_by'] = $adminId;
        $m = $class::create($data);
        Audit::record(str_replace('-', '_', $kind).'.created', $m, null, $m->toArray());
        $this->useNow($kind, $m, $adminId);

        return $this->ok('Saved.', $this->present($kind, $m->fresh()), 201);
    }

    public function update(Request $request, string $kind, int $id)
    {
        $class = self::MODELS[$kind] ?? abort(404);
        $m = $class::findOrFail($id);
        if (in_array($kind, ['ai-cost-rates', 'allocation-rules'], true) && $m->status !== 'draft') {
            return $this->fail('record_not_editable', 'Approved rates are never changed: create a new version with a new effective date.', 409);
        }
        $before = $m->toArray();
        $m->update($this->validated($request, $kind, true));
        Audit::record(str_replace('-', '_', $kind).'.updated', $m, $before, $m->toArray());
        $this->useNow($kind, $m, (int) $request->user('admin')->id);

        return $this->ok('Saved.', $this->present($kind, $m->fresh()));
    }

    public function requestApproval(Request $request, string $kind, int $id, RecordApprovals $approvals)
    {
        $type = ['ai-cost-rates' => 'ai_cost_rate', 'allocation-rules' => 'allocation_rule'][$kind] ?? abort(404);
        try {
            $approval = $approvals->request($type, (self::MODELS[$kind])::findOrFail($id), (int) $request->user('admin')->id);
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok(StaffAccess::single() ? 'In use from its effective date.' : 'Approval requested.', $approval, 201);
    }

    /** One-admin mode: a saved rate is in use at once, and a changed reference cost gives a new credit rate card. */
    private function useNow(string $kind, Model $m, int $adminId): void
    {
        if (! StaffAccess::single()) return;
        $type = ['ai-cost-rates' => 'ai_cost_rate', 'allocation-rules' => 'allocation_rule'][$kind] ?? null;
        if ($type && $m->status === 'draft') app(RecordApprovals::class)->request($type, $m, $adminId);
        if ($kind === 'action-types') app(RateCards::class)->refreshActive($adminId);
    }

    private function validated(Request $request, string $kind, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';
        $money = 'regex:/^\d{1,12}(\.\d{1,6})?$/';
        $data = match ($kind) {
            'cost-items' => $request->validate(['category' => "{$r}|in:hosting,database,storage,monitoring,backup,security,communications,other", 'name' => "{$r}|string|max:190",
                'monthly_amount' => [$r, 'string', $money], 'currency' => 'nullable|in:USD', 'allocation_driver' => "{$r}|in:applications,documents,storage_gb,users,programs,equal,fixed",
                'effective_from' => "{$r}|date", 'effective_to' => 'nullable|date|after_or_equal:effective_from']),
            'staff-rates' => $request->validate(['role' => "{$r}|string|max:60", 'hourly_cost' => [$r, 'string', $money], 'currency' => 'nullable|in:USD',
                'effective_from' => "{$r}|date", 'effective_to' => 'nullable|date|after_or_equal:effective_from']),
            'ai-cost-rates' => $request->validate(['provider' => "{$r}|string|max:40", 'model' => 'nullable|string|max:160', 'unit' => "{$r}|in:input_token,output_token,ocr_page,document_page,request,storage_gb_month",
                'unit_cost_per_million' => [$r, 'string', $money], 'is_free_tier' => 'nullable|boolean', 'effective_from' => "{$r}|date", 'effective_to' => 'nullable|date']),
            'allocation-rules' => $request->validate(['component' => "{$r}|in:ocr_document_tools,retries_storage_monitoring,billing_support", 'method' => "{$r}|in:pct_of_direct,fixed_per_unit,per_period",
                'value' => [$r, 'string', $money], 'effective_from' => "{$r}|date", 'effective_to' => 'nullable|date']),
            'action-types' => $request->validate(['key' => ($partial ? 'prohibited' : 'required|string|max:40|alpha_dash|unique:commercial_action_types,key'), 'label' => "{$r}|string|max:120",
                'unit' => "{$r}|in:per_application,per_page,per_call,per_task", 'is_billable' => 'nullable|boolean', 'active' => 'nullable|boolean',
                'reference_loaded_cost' => ['nullable', 'string', $money]]),
        };
        // decimal strings → micros (never floats)
        foreach (['monthly_amount' => 'monthly_amount_micros', 'hourly_cost' => 'hourly_cost_micros', 'unit_cost_per_million' => 'unit_cost_micros_per_million', 'reference_loaded_cost' => 'reference_loaded_cost_micros'] as $in => $col) {
            if (array_key_exists($in, $data)) {
                $data[$col] = $data[$in] === null ? null : Micros::ofDecimal($data[$in])->value;
                unset($data[$in]);
            }
        }
        if ($kind === 'allocation-rules' && isset($data['value'])) {
            $data['value'] = ($data['method'] ?? AllocationRule::find($request->route('id'))?->method) === 'pct_of_direct' ? Dec::fixed($data['value'], 6) : (string) Micros::ofDecimal($data['value'])->value;
        }
        if ($kind === 'ai-cost-rates' && array_key_exists('model', $data)) $data['model'] = $data['model'] ?: '*';

        return $data;
    }

    private function present(string $kind, $m): array
    {
        $a = $m->toArray();
        foreach (['monthly_amount_micros' => 'monthly_amount', 'hourly_cost_micros' => 'hourly_cost', 'unit_cost_micros_per_million' => 'unit_cost_per_million', 'reference_loaded_cost_micros' => 'reference_loaded_cost'] as $col => $out) {
            if (array_key_exists($col, $a)) $a[$out] = $a[$col] === null ? null : Micros::of((int) $a[$col])->toDecimal();
        }

        return $a;
    }
}
