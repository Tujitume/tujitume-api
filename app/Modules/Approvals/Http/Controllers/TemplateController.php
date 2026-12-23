<?php

namespace App\Modules\Approvals\Http\Controllers;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Catalog;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Models\ApprovalTemplateVersion;
use App\Modules\Approvals\Services\Approvers;
use App\Modules\Approvals\Services\Engine;
use App\Modules\Approvals\Services\TemplateService;
use App\Modules\Approvals\Support\Conditions;
use App\Modules\Approvals\Support\Definition;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Approval templates (Q-16: only Super Admin and Admin hold approvals.*): list, read, create, change (a new version),
 * activate, deactivate, delete; the editor's options; moving someone's open decisions to another person.
 */
class TemplateController extends AccessController
{
    public function __construct(private TemplateService $templates)
    {
    }

    /** GET approvals/options: what the editor offers */
    public function options(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.view');

        $permissions = [];
        foreach (Catalog::permissions() as $permission) {
            if (in_array(Catalog::moduleOf($permission), TemplateService::NOT_APPROVABLE, true)) {
                continue;
            }
            $class = ApprovalGate::handlers()[$permission] ?? null;
            $permissions[] = [
                'key' => $permission,
                'module' => Catalog::moduleOf($permission),
                'action' => Catalog::actionOf($permission),
                'connected' => $class !== null, // an adapter acts on approval (funding.pay today)
                'context_fields' => $class && method_exists($class, 'contextFields') ? $class::contextFields() : [],
                'editable_fields' => ApprovalGate::editableFieldsFor($permission) ?? [],
            ];
        }
        $roles = AccessRole::availableTo($organizationId)->orderByDesc('is_system')->orderBy('name')->get()
            ->map(fn (AccessRole $r) => ['id' => (int) $r->id, 'key' => $r->key, 'name' => $r->name, 'is_system' => (bool) $r->is_system])->values()->all();
        $programs = Program::ofOrganization($request->user())->orderBy('id', 'desc')->limit(500)->get(['programs.id', 'programs.program_title'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'title' => $p->program_title])->values()->all();

        return $this->ok('Approval options.', [
            'permissions' => $permissions,
            'roles' => $roles,
            'members' => $this->members($organizationId),
            'programs' => $programs,
            'operators' => Conditions::OPERATORS,
            'rules' => Definition::RULES,
            'flows' => Definition::FLOWS,
            'max_steps' => Definition::MAX_STEPS,
            'max_hours' => Definition::MAX_HOURS,
        ]);
    }

    /** GET approvals/templates?permission=&status=&program_id= */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.view');
        $filters = $request->validate([
            'permission' => ['nullable', 'string', 'max:60'],
            'status' => ['nullable', 'in:active,inactive'],
            'program_id' => ['nullable', 'integer'],
        ]);
        $templates = ApprovalTemplate::where('organization_id', $organizationId)
            ->when($filters['permission'] ?? null, fn ($q, $v) => $q->where('permission', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['program_id'] ?? null, fn ($q, $v) => $q->where('program_id', $v))
            ->orderByRaw("case when status = 'active' then 0 else 1 end")->orderBy('name')->get();
        $open = ApprovalRequest::where('organization_id', $organizationId)->whereIn('status', ApprovalRequest::OPEN)
            ->whereIn('approval_template_id', $templates->pluck('id'))->selectRaw('approval_template_id, count(*) as c')
            ->groupBy('approval_template_id')->pluck('c', 'approval_template_id')->all();
        $context = $this->context($organizationId, $templates);

        return $this->ok('Approval templates.', ['items' => $templates->map(fn ($t) => $this->payload($t, $context, (int) ($open[$t->id] ?? 0)))->values()->all()]);
    }

    /** GET approvals/templates/{template} */
    public function show(Request $request, $template)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.view');
        $template = $this->find($organizationId, $template);

        return $this->ok('Approval template.', $this->detail($organizationId, $template));
    }

    /** GET approvals/templates/{template}/versions */
    public function versions(Request $request, $template)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.view');
        $template = $this->find($organizationId, $template);
        $versions = $template->versions()->orderByDesc('version')->get();
        $names = $this->names($versions->pluck('created_by')->all());
        $used = ApprovalRequest::where('approval_template_id', $template->id)->selectRaw('approval_template_version_id, count(*) as c')
            ->groupBy('approval_template_version_id')->pluck('c', 'approval_template_version_id')->all();

        return $this->ok('Template versions.', ['items' => $versions->map(fn (ApprovalTemplateVersion $v) => [
            'id' => (int) $v->id,
            'version' => (int) $v->version,
            'current' => (int) $v->version === (int) $template->current_version,
            'definition' => $v->definition,
            'requests_count' => (int) ($used[$v->id] ?? 0),
            'created_by' => $v->created_by ? ['id' => (int) $v->created_by, 'name' => $names[$v->created_by] ?? null] : null,
            'created_at' => $v->created_at?->toISOString(),
        ])->values()->all()]);
    }

    /** POST approvals/templates */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.create');
        $data = $this->input($request, $request->validate($this->rules(false)));
        $template = $this->templates->create($request->user(), $organizationId, $data);

        return $this->ok('Approval template created.', $this->detail($organizationId, $template), 201);
    }

    /** PATCH approvals/templates/{template} */
    public function update(Request $request, $template)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.edit');
        $template = $this->find($organizationId, $template);
        $data = $this->input($request, $request->validate($this->rules(true)));
        $template = $this->templates->update($request->user(), $template, $data);

        return $this->ok('Approval template saved.', $this->detail($organizationId, $template));
    }

    /** DELETE approvals/templates/{template} */
    public function destroy(Request $request, $template)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.delete');
        $this->templates->delete($request->user(), $this->find($organizationId, $template));

        return $this->ok('Approval template deleted.');
    }

    /** POST approvals/templates/{template}/activate */
    public function activate(Request $request, $template)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.edit');
        $template = $this->templates->activate($request->user(), $this->find($organizationId, $template));

        return $this->ok('Approval template activated.', $this->detail($organizationId, $template));
    }

    /** POST approvals/templates/{template}/deactivate */
    public function deactivate(Request $request, $template)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.edit');
        $template = $this->templates->deactivate($request->user(), $this->find($organizationId, $template));

        return $this->ok('Approval template deactivated. Open requests continue on their version.', $this->detail($organizationId, $template));
    }

    /** POST approvals/reassign: move a person's open decisions (all, or some requests) to another team member */
    public function reassign(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'approvals.edit');
        $data = $request->validate([
            'from_user_id' => ['required', 'integer'],
            'to_user_id' => ['required', 'integer', 'different:from_user_id'],
            'request_ids' => ['nullable', 'array', 'max:200'],
            'request_ids.*' => ['integer'],
        ]);
        $from = $this->member($organizationId, $data['from_user_id']);
        $to = $this->member($organizationId, $data['to_user_id']);
        if (! Approvers::isMember($organizationId, (int) $to->id)) {
            throw new AccessRefused('Choose an active team member.', 'invalid', 422, ['errors' => ['to_user_id' => ['Choose an active team member.']]]);
        }
        $moved = app(Engine::class)->reassign($organizationId, (int) $from->id, (int) $to->id, $data['request_ids'] ?? null, $request->user());

        return $this->ok($moved === 1 ? '1 decision moved.' : "{$moved} decisions moved.", ['moved' => $moved]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────────────────

    private function rules(bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'permission' => [$required, 'string', 'max:60'],
            'program_id' => ['sometimes', 'nullable', 'integer'],
            'status' => $partial ? ['prohibited'] : ['sometimes', 'in:active,inactive'],
            'definition' => [$required, 'array'],
            'definition.flow' => ['sometimes', 'string'],
            'definition.prevent_self_approval' => ['sometimes', 'boolean'],
            'definition.bypass_role_ids' => ['sometimes', 'array', 'max:20'],
            'definition.steps' => [$partial ? 'required_with:definition' : 'required', 'array', 'min:1', 'max:'.Definition::MAX_STEPS],
            'definition.steps.*' => ['array'],
            'definition.steps.*.approver_role_ids' => ['sometimes', 'array', 'max:20'],
            'definition.steps.*.approver_user_ids' => ['sometimes', 'array', 'max:50'],
            'definition.steps.*.editable_fields' => ['sometimes', 'array', 'max:20'],
            'definition.steps.*.conditions' => ['sometimes', 'array', 'max:10'],
        ];
    }

    /** The definition as sent (Definition::normalize checks every part of it; validated() would drop the keys without rules) */
    private function input(Request $request, array $data): array
    {
        if ($request->has('definition')) {
            $data['definition'] = (array) $request->input('definition');
        }

        return $data;
    }

    private function find(int $organizationId, $id): ApprovalTemplate
    {
        $template = is_numeric($id) ? ApprovalTemplate::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $template) {
            throw new AccessRefused('Approval template not found.', 'not_found', 404);
        }

        return $template;
    }

    private function detail(int $organizationId, ApprovalTemplate $template): array
    {
        $template = $template->fresh();
        $context = $this->context($organizationId, collect([$template]));
        $open = ApprovalRequest::where('approval_template_id', $template->id)->whereIn('status', ApprovalRequest::OPEN)->count();

        return $this->payload($template, $context, $open) + [
            'definition' => $template->currentVersion()?->definition,
            'versions_count' => $template->versions()->count(),
        ];
    }

    private function payload(ApprovalTemplate $template, array $context, int $openRequests): array
    {
        return [
            'id' => (int) $template->id,
            'name' => $template->name,
            'description' => $template->description,
            'permission' => $template->permission,
            'module' => Catalog::moduleOf($template->permission),
            'action' => Catalog::actionOf($template->permission),
            'connected' => isset(ApprovalGate::handlers()[$template->permission]),
            'program_id' => $template->program_id,
            'program_title' => $template->program_id ? ($context['programs'][$template->program_id] ?? null) : null,
            'scope' => $template->program_id ? 'program' : 'organization',
            'status' => $template->status,
            'version' => (int) $template->current_version,
            'open_requests' => $openRequests,
            'created_by' => $template->created_by ? ['id' => (int) $template->created_by, 'name' => $context['names'][$template->created_by] ?? null] : null,
            'updated_by' => $template->updated_by ? ['id' => (int) $template->updated_by, 'name' => $context['names'][$template->updated_by] ?? null] : null,
            'created_at' => $template->created_at?->toISOString(),
            'updated_at' => $template->updated_at?->toISOString(),
        ];
    }

    private function context(int $organizationId, $templates): array
    {
        $programIds = $templates->pluck('program_id')->filter()->unique()->values()->all();
        $programs = $programIds ? Program::whereIn('id', $programIds)->pluck('program_title', 'id')->all() : [];

        return [
            'programs' => $programs,
            'names' => $this->names(array_merge($templates->pluck('created_by')->all(), $templates->pluck('updated_by')->all())),
        ];
    }

    /** @return array<int,string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids ? User::whereIn('id', $ids)->get()->mapWithKeys(fn (User $u) => [(int) $u->id => self::personName($u)])->all() : [];
    }

    /** The active team: the owner and every active membership */
    private function members(int $organizationId): array
    {
        $ids = DB::table('organization_user_roles')->where('organization_id', $organizationId)->where('status', 'active')->pluck('user_id')
            ->push(Approvers::ownerOf($organizationId))->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        return User::whereIn('id', $ids)->where('organization_id', $organizationId)->orderBy('first_name')->get()
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => self::personName($u), 'email' => $u->email])->values()->all();
    }
}
