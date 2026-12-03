<?php

namespace App\Modules\Commercial\Http\Controllers\Admin;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Intake\AutoScope;
use App\Modules\Commercial\Intake\CalculatorDefaults;
use App\Modules\Commercial\Intake\RequestBrief;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Models\TimeEntry;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Pricing\CustomerAccount;
use App\Modules\Commercial\Pricing\LeadService;
use App\Modules\Commercial\Pricing\NextStep;
use App\Modules\Commercial\Pricing\PricingCalculator;
use App\Modules\Commercial\Pricing\Reporting;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\MoneyView;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/** Staff pipeline: leads, scoping sessions (versioned), time entries. */
class LeadAdminController extends Controller
{
    use Responds;

    /** ?view=todo|waiting|running|closed: requests by who has to act next (with the number in each list). */
    public function index(Request $request)
    {
        $q = Lead::query()->withCount('proposals')
            ->when($request->query('status'), fn ($q, $s) => $q->whereIn('status', explode(',', $s)))
            ->when($request->query('source'), fn ($q, $s) => $q->where('source', $s))
            ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($w) => $w->where('org_name', 'like', "%{$s}%")->orWhere('contact_email', 'like', "%{$s}%")->orWhere('reference', 'like', "%{$s}%")))
            ->orderByDesc('id');
        if ($request->query('export') === 'csv') {
            return response(Reporting::csv($q->limit(5000)->get()->map(fn ($l) => $l->only(['reference', 'source', 'status', 'org_name', 'country', 'sector', 'contact_name', 'contact_email', 'created_at']))->map(fn ($r) => array_map('strval', $r))->all()),
                200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="leads.csv"']);
        }

        $view = (string) $request->query('view');
        if (! isset(NextStep::VIEWS[$view])) {
            $page = $q->paginate($this->perPage());
            $steps = NextStep::ofMany(collect($page->items()));

            return $this->ok('Leads.', $this->paginated($page, fn ($l) => $this->row($l, $steps[$l->id])));
        }
        $all = $q->limit(NextStep::RECENT)->get();
        $steps = NextStep::ofMany($all);
        $lists = array_map(fn (array $keys) => $all->filter(fn ($l) => in_array($steps[$l->id]['key'], $keys, true))->values(), NextStep::VIEWS);
        $number = LengthAwarePaginator::resolveCurrentPage();
        $page = new LengthAwarePaginator($lists[$view]->forPage($number, $this->perPage())->values(), $lists[$view]->count(), $this->perPage(), $number);

        return $this->ok('Leads.', $this->paginated($page, fn ($l) => $this->row($l, $steps[$l->id])) + ['counts' => array_map(fn ($l) => $l->count(), $lists)]);
    }

    public function show(int $lead)
    {
        $l = Lead::with(['scopes', 'proposals:id,lead_id,number,version,status,created_at', 'timeEntries'])->findOrFail($lead);

        $brief = RequestBrief::of($l);

        return $this->ok('Lead.', $this->row($l) + ['notes' => $l->notes, 'staff_notes' => $l->staff_notes, 'integration_tags' => $l->integration_tags, 'utm' => $l->utm,
            'organization_id' => $l->organization_id, 'demo_request_id' => $l->demo_request_id, 'customer' => app(CustomerAccount::class)->summary($l), 'lost_reason' => $l->lost_reason,
            'brief' => ['type' => $brief->type, 'sections' => $brief->display(), 'warnings' => $brief->warnings()],
            'scope' => $l->scopes->first() ?? (app(AutoScope::class)->build($l) + ['version' => null]), 'scopes' => $l->scopes, 'proposals' => $l->proposals, 'time_entries' => $l->timeEntries,
            'contract' => NextStep::contract($l)?->only(['id', 'status', 'organization_id'])]);
    }

    /**
     * The calculator filled in for this request: ?proposal= that proposal, else its newest one (a sent or expired one is
     * saved as a new version), else everything worked out from the answers (?fresh=1: worked out again; saving still
     * updates that proposal).
     */
    public function calculatorDefaults(Request $request, int $lead, CalculatorDefaults $defaults, PricingCalculator $calculator)
    {
        $l = Lead::findOrFail($lead);
        $proposal = $request->integer('proposal') ? $l->proposals()->findOrFail($request->integer('proposal')) : $l->proposals()->where('status', '!=', 'superseded')->first();
        if ($proposal && in_array($proposal->status, ['accepted', 'declined', 'superseded'], true)) $proposal = null; // the next one is a new proposal
        $d = $defaults->for($l);
        if ($proposal && ! $request->boolean('fresh')) {
            $d['input'] = $defaults->reopen($d['input'], $proposal->calculator_snapshot['input'] ?? []);
            $d['output'] = $calculator->run($d['input']);
            $d['assumptions'] = [];
        }

        return $this->ok('Calculator.', $d + ['lead' => $this->row($l), 'limits' => ['max_pilot_discount_months' => PricingPolicy::forCalculator()->maxPilotDiscountMonths()],
            'proposal' => $proposal ? $proposal->only(['id', 'number', 'version', 'status']) + ['new_version' => ! $proposal->isEditable() && $proposal->status !== 'pending_approval'] : null,
            // What the last period showed (renewals)
            'suggestions' => array_column($proposal->content['renewal_suggestions'] ?? [], 'message')]);
    }

    public function update(Request $request, int $lead, LeadService $leads)
    {
        $l = Lead::findOrFail($lead);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(Lead::STATUSES)], 'lost_reason' => 'nullable|string|max:500', 'owner_admin_id' => 'nullable|integer|exists:admins,id',
            'staff_notes' => 'nullable|string|max:10000', 'integration_tags' => 'nullable|array', 'integration_tags.*' => 'string|max:60',
            'organization_id' => 'nullable|integer|exists:organizations,id',
            'org_name' => 'sometimes|required|string|max:190', 'contact_name' => 'sometimes|required|string|max:120', 'contact_email' => 'sometimes|required|email|max:190',
            'contact_phone' => 'nullable|string|max:40', 'contact_role' => 'nullable|string|max:120', 'country' => 'nullable|string|max:80', 'sector' => 'nullable|string|max:120',
        ]);
        try {
            if (isset($data['status']) && $data['status'] !== $l->status) $leads->transition($l, $data['status'], $data['lost_reason'] ?? null);
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }
        $fields = array_intersect_key($data, array_flip(['owner_admin_id', 'staff_notes', 'integration_tags', 'organization_id', 'org_name', 'contact_name', 'contact_email', 'contact_phone', 'contact_role', 'country', 'sector']));
        if (isset($fields['contact_email'])) $fields['contact_email'] = strtolower($fields['contact_email']);
        if ($fields) {
            $before = $l->only(array_keys($fields));
            $l->update($fields);
            Audit::record('lead.updated', $l, $before, $l->only(array_keys($fields)));
        }

        return $this->ok('Lead updated.', $this->row($l->fresh()));
    }

    /** Emails the customer the link to their account (opened now when they have none). */
    public function invite(Request $request, int $lead, CustomerAccount $customers)
    {
        $l = Lead::findOrFail($lead);
        try {
            $customers->invite($l, (int) $request->user('admin')->id);
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok('The link was emailed to '.$l->contact_email.'.', $customers->summary($l->fresh()));
    }

    /** Organization picker: name, owner email or id (trial organizations are left out). */
    public function organizations(Request $request)
    {
        $s = trim((string) $request->query('q'));
        $rows = Organization::query()->where(fn ($q) => $q->whereNull('is_trial')->orWhere('is_trial', false))
            ->when($s !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")->orWhere('id', ctype_digit($s) ? (int) $s : 0)
                ->orWhereIn('owner_user_id', User::where('email', 'like', "%{$s}%")->select('id'))))
            ->orderByDesc('id')->limit(20)->get(['id', 'name', 'email', 'owner_user_id']);
        $owners = User::whereIn('id', $rows->pluck('owner_user_id')->filter())->pluck('email', 'id');

        return $this->ok('Organizations.', $rows->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'email' => $owners[$o->owner_user_id] ?? $o->email])->all());
    }

    public function storeScope(Request $request, int $lead, LeadService $leads)
    {
        $data = $request->validate([
            'summary' => 'nullable|string|max:5000', 'minimum_outcome' => 'nullable|string|max:2000', 'inclusions' => 'nullable|array', 'exclusions' => 'nullable|array',
            'third_party_dependencies' => 'nullable|array', 'volumes' => 'nullable|array', 'volumes.*' => 'array',
            'custom_development_items' => 'nullable|array', 'custom_development_items.*.description' => 'required_with:custom_development_items|string|max:500',
            'custom_development_items.*.hours' => ['nullable', 'regex:/^\d{1,5}(\.\d{1,2})?$/'],
            'integrations' => 'nullable|array', 'ai_control_preference' => 'nullable|in:hard_stop,admin_approval,capped_payg,auto_recharge',
        ]);
        foreach ($data['custom_development_items'] ?? [] as $i => $item) $data['custom_development_items'][$i]['separately_priced'] = true;

        return $this->ok('Scope saved.', $leads->addScope(Lead::findOrFail($lead), $data, (int) $request->user('admin')->id), 201);
    }

    public function timeEntries(Request $request)
    {
        $q = TimeEntry::query()->when($request->integer('lead_id'), fn ($q, $id) => $q->where('lead_id', $id))
            ->when($request->integer('organization_id'), fn ($q, $id) => $q->where('organization_id', $id))
            ->when($request->integer('contract_id'), fn ($q, $id) => $q->where('contract_id', $id))->orderByDesc('entry_date');

        return $this->ok('Time entries.', $this->paginated($q->paginate($this->perPage()), fn ($t) => $t->toArray()));
    }

    public function storeTimeEntry(Request $request)
    {
        $entry = TimeEntry::create($this->timeData($request) + ['admin_id' => $request->user('admin')->id]);
        Audit::record('time_entry.created', $entry, null, $entry->toArray());

        return $this->ok('Time logged.', $entry, 201);
    }

    public function updateTimeEntry(Request $request, int $entry)
    {
        $t = TimeEntry::findOrFail($entry);
        $before = $t->toArray();
        $t->update($this->timeData($request, true));
        Audit::record('time_entry.updated', $t, $before, $t->toArray());

        return $this->ok('Time entry updated.', $t);
    }

    public function destroyTimeEntry(int $entry)
    {
        $t = TimeEntry::findOrFail($entry);
        Audit::record('time_entry.deleted', $t, $t->toArray(), null);
        $t->delete();

        return $this->ok('Time entry deleted.');
    }

    private function timeData(Request $request, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'lead_id' => 'nullable|integer|exists:commercial_leads,id', 'organization_id' => 'nullable|integer|exists:organizations,id',
            'contract_id' => 'nullable|integer|exists:commercial_contracts,id', 'type' => "{$r}|in:implementation,support,account_management,custom_work",
            'role' => "{$r}|string|max:60", 'hours' => "{$r}|numeric|min:0.25|max:1000", 'entry_date' => "{$r}|date", 'is_recurring_custom' => 'nullable|boolean',
            'note' => 'nullable|string|max:1000',
        ]);
    }

    private function row(Lead $l, ?array $step = null): array
    {
        return ['id' => $l->id, 'reference' => $l->reference, 'source' => MoneyView::option($l->source, LeadService::SOURCES),
            'status' => MoneyView::status('lead', $l->status), 'org_name' => $l->org_name, 'country' => $l->country, 'sector' => $l->sector,
            'contact_name' => $l->contact_name, 'contact_email' => $l->contact_email, 'contact_phone' => $l->contact_phone, 'contact_role' => $l->contact_role,
            'owner_admin_id' => $l->owner_admin_id, 'proposals_count' => (int) ($l->proposals_count ?? $l->proposals()->count()), 'created_at' => $l->created_at?->toIso8601String(),
            'form_submitted_at' => $l->form_submitted_at?->toIso8601String(), 'draft_saved_at' => $l->draft_saved_at?->toIso8601String(), 'next_step' => $step ?? NextStep::of($l)];
    }
}
