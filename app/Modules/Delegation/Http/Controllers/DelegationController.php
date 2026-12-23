<?php

namespace App\Modules\Delegation\Http\Controllers;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Safeguards;
use App\Modules\Access\SystemRoles;
use App\Modules\Delegation\Models\Delegation;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Support\ApprovalTasks;
use App\Modules\Delegation\Support\DelegatedAccess;
use App\Modules\Delegation\Support\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Delegation and handover (Phase 9). Behind program.module:delegation and access.gate. Records are looked up inside the
 * person's organization only (another organization's delegation is "not found"); the two people of a delegation see
 * it, and so do holders of delegation.view.
 */
class DelegationController extends AccessController
{
    public function __construct(private DelegationService $service)
    {
    }

    /** GET delegation/mine: my delegations, given (outgoing) and received (incoming), newest first */
    public function mine(Request $request): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $me = $request->user();
        $load = fn (string $column) => Delegation::where('organization_id', $organizationId)->where($column, $me->id)
            ->with(['roles', 'targets', 'tasks', 'from', 'to'])->orderByDesc('id')->limit(100)->get()
            ->map(fn (Delegation $d) => $this->present($d, $me))->values();

        return $this->ok('Your delegations.', ['outgoing' => $load('from_user_id'), 'incoming' => $load('to_user_id')]);
    }

    /** GET delegation: every delegation of the organization (delegation.view) */
    public function index(Request $request): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'delegation.view');
        $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', Delegation::STATUSES)],
            'kind' => ['nullable', 'string', 'in:'.implode(',', Delegation::KINDS)],
            'user_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = Delegation::where('organization_id', $organizationId)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('kind'), fn ($q, $k) => $q->where('kind', $k))
            ->when($request->query('user_id'), fn ($q, $id) => $q->where(fn ($w) => $w->where('from_user_id', $id)->orWhere('to_user_id', $id)))
            ->with(['roles', 'targets', 'tasks', 'from', 'to'])->orderByDesc('id')
            ->paginate((int) $request->query('per_page', 25));
        $me = $request->user();

        return $this->ok('Delegations.', [
            'items' => collect($page->items())->map(fn (Delegation $d) => $this->present($d, $me))->values(),
            'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET delegation/{delegation}: one delegation with its history (its audit entries) */
    public function show(Request $request, $delegation): JsonResponse
    {
        $d = $this->find($request, $delegation);
        $history = DB::table('organization_audit_logs')->where('organization_id', $d->organization_id)
            ->where('subject_type', 'delegation')->where('subject_id', $d->id)->orderBy('id')->limit(100)
            ->get(['id', 'action', 'actor_user_id', 'actor_name', 'changes', 'created_at'])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'action' => $row->action,
                'actor_user_id' => $row->actor_user_id ? (int) $row->actor_user_id : null,
                'actor_name' => $row->actor_name,
                'changes' => $row->changes ? (json_decode($row->changes, true) ?: (object) []) : (object) [],
                'created_at' => $row->created_at ? \Illuminate\Support\Carbon::parse($row->created_at)->toISOString() : null,
            ])->values();

        return $this->ok('Delegation.', $this->present($d, $request->user()) + ['history' => $history]);
    }

    /** GET delegation/options: what I can delegate and to whom */
    public function options(Request $request): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'delegation.create');
        $me = $request->user();
        $iAmSuperAdmin = AccessEngine::isSuperAdmin($me);

        $roles = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $me->id)->with(['role', 'targets'])->get()
            ->filter(fn ($a) => $a->role && ! $a->role->trashed())
            ->map(function (AccessRoleAssignment $a) use ($organizationId) {
                $superAdmin = $a->role->is_system && $a->role->key === SystemRoles::SUPER_ADMIN;

                return [
                    'role_id' => (int) $a->access_role_id,
                    'name' => $a->role->name,
                    'key' => $a->role->key,
                    'is_system' => (bool) $a->role->is_system,
                    'scope_type' => $a->scope_type,
                    'programs' => $a->scope_type === 'programs' ? Scope::programLabels($a->targetIds()) : [],
                    'cohorts' => $a->scope_type === 'cohorts' ? Scope::cohortLabels($organizationId, $a->targetIds()) : [],
                    'delegable' => ! $superAdmin,
                    'reason' => $superAdmin ? 'super_admin_protected' : null,
                ];
            })->values();

        $programIds = AccessEngine::programIds($me, 'programs.view');
        $programs = Program::ofOrganization($me)->when($programIds !== null, fn ($q) => $q->whereIn('programs.id', $programIds ?: [0]))
            ->orderBy('programs.id')->get(['programs.id', 'programs.program_title'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'title' => (string) $p->program_title])->values();
        $cohorts = [];
        if (Scope::cohortsReady() && $programs->isNotEmpty()) {
            $query = DB::table('cohorts')->where('organization_id', $organizationId)->whereIn('program_id', $programs->pluck('id')->all());
            if (\Illuminate\Support\Facades\Schema::hasColumn('cohorts', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $cohorts = $query->orderBy('id')->get(['id', 'name', 'program_id'])
                ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name, 'program_id' => (int) $c->program_id])->values()->all();
        }

        $ownerId = (int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
        $superAdmins = Safeguards::superAdminMemberIds($organizationId);
        $people = User::query()->whereIn('id', DB::table('organization_user_roles')->where('organization_id', $organizationId)->where('status', 'active')->select('user_id'))
            ->where('organization_id', $organizationId)->whereNotIn('id', [$me->id, $ownerId])->orderBy('first_name')->limit(500)
            ->get(['id', 'first_name', 'last_name', 'display_name', 'email'])
            ->map(fn (User $u) => [
                'id' => (int) $u->id, 'name' => self::personName($u), 'email' => $u->email,
                // An Admin cannot delegate to a Super Admin (Phase 1 safeguard)
                'protected' => ! $iAmSuperAdmin && in_array((int) $u->id, $superAdmins, true),
            ])->values();

        return $this->ok('What you can delegate.', [
            'roles' => $roles,
            'programs' => $programs,
            'cohorts' => $cohorts,
            'people' => $people,
            'approvals' => ['available' => ApprovalTasks::available(), 'tasks' => ApprovalTasks::pendingOf((int) $me->id, $organizationId)],
            'max_days' => (int) config('delegation_module.max_days', 365),
            'kinds' => Delegation::KINDS,
            'scope_types' => Delegation::SCOPE_TYPES,
        ]);
    }

    /** POST delegation */
    public function store(Request $request): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'delegation.create');
        $data = $request->validate([
            'to_user_id' => ['required', 'integer'],
            'kind' => ['required', 'string', 'in:'.implode(',', Delegation::KINDS)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'required_if:kind,temporary'],
            'scope_type' => ['required', 'string', 'in:'.implode(',', Delegation::SCOPE_TYPES)],
            'program_ids' => ['nullable', 'array', 'max:100'],
            'program_ids.*' => ['integer'],
            'cohort_ids' => ['nullable', 'array', 'max:100'],
            'cohort_ids.*' => ['integer'],
            'role_ids' => ['nullable', 'array', 'max:30'],
            'role_ids.*' => ['integer'],
            'include_approvals' => ['nullable', 'boolean'],
            'approval_request_ids' => ['nullable', 'array', 'max:200'],
            'approval_request_ids.*' => ['integer'],
            'move_programs' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $delegation = $this->service->create($request->user(), $organizationId, $data);

        return $this->ok($delegation->isTemporary() ? 'Sent. It works once they accept.' : 'Sent. The handover happens once they accept.', $this->present($delegation, $request->user()), 201);
    }

    public function accept(Request $request, $delegation): JsonResponse
    {
        $d = $this->service->accept($request->user(), $this->find($request, $delegation));

        return $this->ok($d->status === Delegation::COMPLETED ? 'Accepted. The responsibilities are now yours.' : 'Accepted.', $this->present($d, $request->user()));
    }

    public function reject(Request $request, $delegation): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $d = $this->service->reject($request->user(), $this->find($request, $delegation), $data['note'] ?? null);

        return $this->ok('Rejected.', $this->present($d, $request->user()));
    }

    public function reclaim(Request $request, $delegation): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $d = $this->service->reclaim($request->user(), $this->find($request, $delegation), $data['reason'] ?? null);

        return $this->ok($d->status === Delegation::CANCELLED ? 'Cancelled.' : 'Taken back. Their access returned to you.', $this->present($d, $request->user()));
    }

    /** A delegation of my organization that I may see (one of its two people, or delegation.view), or 404 */
    private function find(Request $request, $id): Delegation
    {
        $organizationId = $this->organizationId($request);
        $me = $request->user();
        $d = is_numeric($id) ? Delegation::where('organization_id', $organizationId)->with(['roles', 'targets', 'tasks', 'from', 'to'])->find((int) $id) : null;
        if (! $d || (! in_array((int) $me->id, [(int) $d->from_user_id, (int) $d->to_user_id], true) && ! AccessEngine::can($me, 'delegation.view'))) {
            throw new AccessRefused('Delegation not found.', 'not_found', 404);
        }

        return $d;
    }

    private function present(Delegation $d, User $viewer): array
    {
        $organizationId = (int) $d->organization_id;
        $targets = $d->targetIds();
        $mineOut = (int) $viewer->id === (int) $d->from_user_id;
        $mineIn = (int) $viewer->id === (int) $d->to_user_id;
        $manager = ! $mineOut && AccessEngine::can($viewer, 'delegation.delete');
        $open = $d->status === Delegation::PENDING || ($d->status === Delegation::ACTIVE && $d->isTemporary());

        return [
            'id' => (int) $d->id,
            'kind' => $d->kind,
            'status' => $d->status,
            'effective' => $d->isEffective(),
            'from' => ['id' => (int) $d->from_user_id, 'name' => self::personName($d->from)],
            'to' => ['id' => (int) $d->to_user_id, 'name' => self::personName($d->to)],
            'scope_type' => $d->scope_type,
            'programs' => $d->scope_type === 'programs' ? Scope::programLabels($targets) : [],
            'cohorts' => $d->scope_type === 'cohorts' ? Scope::cohortLabels($organizationId, $targets) : [],
            'roles' => $d->roles->map(fn ($r) => ['id' => (int) $r->access_role_id, 'name' => $r->role_name])->values(),
            'include_approvals' => (bool) $d->include_approvals,
            'approval_request_ids' => $d->tasks->pluck('approval_request_id')->map(fn ($id) => (int) $id)->values(),
            'move_programs' => (bool) $d->move_programs,
            'starts_at' => $d->starts_at?->toISOString(),
            'ends_at' => $d->ends_at?->toISOString(),
            'note' => $d->note,
            'decision_note' => $d->decision_note,
            'decided_at' => $d->decided_at?->toISOString(),
            'started_at' => $d->started_at?->toISOString(),
            'ended_at' => $d->ended_at?->toISOString(),
            'end_reason' => $d->end_reason,
            'created_at' => $d->created_at?->toISOString(),
            'can' => [
                'accept' => $mineIn && $d->status === Delegation::PENDING,
                'reject' => $mineIn && $d->status === Delegation::PENDING,
                'reclaim' => ($mineOut || $manager) && $d->status === Delegation::ACTIVE && $d->isTemporary(),
                'cancel' => ($mineOut || $manager) && $d->status === Delegation::PENDING,
            ],
            'open' => $open,
            'members_active' => count(DelegatedAccess::activeMembers($organizationId, [(int) $d->from_user_id, (int) $d->to_user_id])) === 2,
        ];
    }
}
