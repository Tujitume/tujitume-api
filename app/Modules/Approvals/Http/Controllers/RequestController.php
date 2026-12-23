<?php

namespace App\Modules\Approvals\Http\Controllers;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Catalog;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Models\ApprovalDecision;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalRequestStep;
use App\Modules\Approvals\Models\ApprovalStepAssignee;
use App\Modules\Approvals\Services\Engine;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Approval requests: my pending decisions, the list and the detail with its timeline (approvals.view sees every request
 * of the organization; everyone else their own and the ones they were asked to decide), deciding, resubmitting,
 * withdrawing and retrying a failed action.
 */
class RequestController extends AccessController
{
    public function __construct(private Engine $engine)
    {
    }

    /** GET approvals/inbox: the decisions waiting for me */
    public function inbox(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $items = ApprovalGate::pendingTasksOf((int) $request->user()->id, $organizationId)->values()->all();

        return $this->ok('Your pending decisions.', ['items' => $items, 'count' => count($items)]);
    }

    /** GET approvals/requests?status=&scope=all|mine|assigned&permission=&subject_type=&subject_id=&page=&per_page= */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $filters = $request->validate([
            'status' => ['nullable', 'in:pending,returned,approved,rejected,cancelled,voided,open'],
            'scope' => ['nullable', 'in:all,mine,assigned'],
            'permission' => ['nullable', 'string', 'max:60'],
            'subject_type' => ['nullable', 'string', 'max:60'],
            'subject_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();
        $seesAll = AccessEngine::can($user, 'approvals.view');
        $scope = $filters['scope'] ?? ($seesAll ? 'all' : null);
        if ($scope === 'all' && ! $seesAll) {
            $scope = null;
        }
        $assignedIds = ApprovalStepAssignee::where('user_id', $user->id)->select('approval_request_id');

        $query = ApprovalRequest::where('organization_id', $organizationId)
            ->when($scope === 'mine', fn ($q) => $q->where('submitted_by', $user->id))
            ->when($scope === 'assigned', fn ($q) => $q->whereIn('id', $assignedIds))
            ->when($scope === null, fn ($q) => $q->where(fn ($w) => $w->where('submitted_by', $user->id)->orWhereIn('id', $assignedIds)))
            ->when(($filters['status'] ?? null) === 'open', fn ($q) => $q->whereIn('status', ApprovalRequest::OPEN))
            ->when(($filters['status'] ?? null) && $filters['status'] !== 'open', fn ($q) => $q->where('status', $filters['status']))
            ->when($filters['permission'] ?? null, fn ($q, $v) => $q->where('permission', $v))
            ->when(isset($filters['subject_type'], $filters['subject_id']), fn ($q) => $q->where('subject_id', (int) $filters['subject_id'])
                ->where('subject_type', $this->subjectClass((string) $filters['subject_type'])))
            ->orderByDesc('id');

        $perPage = (int) ($filters['per_page'] ?? 25);
        $page = $query->paginate($perPage, ['*'], 'page', (int) ($filters['page'] ?? 1));
        $requests = collect($page->items());
        $names = $this->names($requests->pluck('submitted_by')->all());
        $steps = ApprovalRequestStep::whereIn('approval_request_id', $requests->pluck('id'))->where('status', ApprovalRequestStep::ACTIVE)
            ->orderBy('position')->get()->groupBy('approval_request_id');

        return $this->ok('Approval requests.', [
            'items' => $requests->map(fn (ApprovalRequest $r) => $this->summary($r, $names, $steps[$r->id] ?? collect()))->values()->all(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(), 'scope' => $scope ?? 'mine_and_assigned'],
        ]);
    }

    /** GET approvals/requests/{approvalRequest}: the request, its steps per round, who decides, every decision */
    public function show(Request $request, $approvalRequest)
    {
        $organizationId = $this->organizationId($request);
        $approval = $this->visible($request, $organizationId, $approvalRequest);

        return $this->ok('Approval request.', $this->detail($request->user(), $approval));
    }

    /** GET approvals/requests/{approvalRequest}/history: its audit entries, oldest first */
    public function history(Request $request, $approvalRequest)
    {
        $organizationId = $this->organizationId($request);
        $approval = $this->visible($request, $organizationId, $approvalRequest);
        $entries = OrganizationAuditLog::where('organization_id', $organizationId)->where('subject_type', 'approval_request')
            ->where('subject_id', $approval->id)->orderBy('id')->limit(500)->get();

        return $this->ok('Approval history.', ['items' => $entries->map(fn ($e) => [
            'id' => (int) $e->id,
            'action' => $e->action,
            'actor' => $e->actor_user_id ? ['id' => (int) $e->actor_user_id, 'name' => $e->actor_name] : ['id' => null, 'name' => $e->actor_name ?: 'Tujitume'],
            'changes' => $e->changes,
            'created_at' => $e->created_at ? \Illuminate\Support\Carbon::parse($e->created_at)->toISOString() : null,
        ])->values()->all()]);
    }

    /** POST approvals/requests/{approvalRequest}/decide {decision, comment, signature_name, edits, step_id} */
    public function decide(Request $request, $approvalRequest)
    {
        $organizationId = $this->organizationId($request);
        $approval = $this->find($organizationId, $approvalRequest);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject,return'],
            'comment' => ['nullable', 'string', 'max:5000'],
            'signature_name' => ['nullable', 'string', 'max:150'],
            'edits' => ['nullable', 'array', 'max:20'],
            'step_id' => ['nullable', 'integer'],
        ]);
        $approval = $this->engine->decide($request->user(), $approval, $data['decision'], $data['comment'] ?? null, $data['signature_name'] ?? null,
            (array) ($data['edits'] ?? []), isset($data['step_id']) ? (int) $data['step_id'] : null);
        $message = ['approve' => 'Approved.', 'reject' => 'Rejected.', 'return' => 'Sent back for changes.'][$data['decision']];

        return $this->ok($message, $this->detail($request->user(), $approval));
    }

    /** POST approvals/requests/{approvalRequest}/resubmit {payload, comment} */
    public function resubmit(Request $request, $approvalRequest)
    {
        $organizationId = $this->organizationId($request);
        $approval = $this->find($organizationId, $approvalRequest);
        $data = $request->validate(['payload' => ['nullable', 'array', 'max:20'], 'comment' => ['nullable', 'string', 'max:2000']]);
        $approval = $this->engine->resubmit($request->user(), $approval, (array) ($data['payload'] ?? []), $data['comment'] ?? null);

        return $this->ok('Sent for approval again.', $this->detail($request->user(), $approval));
    }

    /** POST approvals/requests/{approvalRequest}/cancel {reason} */
    public function cancel(Request $request, $approvalRequest)
    {
        $organizationId = $this->organizationId($request);
        $approval = $this->find($organizationId, $approvalRequest);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        $approval = $this->engine->cancel($request->user(), $approval, $data['reason'] ?? null);

        return $this->ok('Request withdrawn.', $this->detail($request->user(), $approval));
    }

    /** POST approvals/requests/{approvalRequest}/retry: run a failed action again */
    public function retry(Request $request, $approvalRequest)
    {
        $organizationId = $this->organizationId($request);
        $approval = $this->engine->retry($request->user(), $this->find($organizationId, $approvalRequest));
        $done = $approval->action_status === ApprovalRequest::ACTION_DONE;

        return $this->ok($done ? 'Done.' : 'It could not be completed: '.$approval->action_error, $this->detail($request->user(), $approval));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────────────────

    private function find(int $organizationId, $id): ApprovalRequest
    {
        $approval = is_numeric($id) ? ApprovalRequest::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $approval) {
            throw new AccessRefused('Approval request not found.', 'not_found', 404);
        }

        return $approval;
    }

    /** A request the person may read: approvals.view, the submitter, or someone ever asked to decide it */
    private function visible(Request $request, int $organizationId, $id): ApprovalRequest
    {
        $approval = $this->find($organizationId, $id);
        $user = $request->user();
        $concerned = (int) $approval->submitted_by === (int) $user->id
            || ApprovalStepAssignee::where('approval_request_id', $approval->id)->where('user_id', $user->id)->exists();
        if (! $concerned && ! AccessEngine::can($user, 'approvals.view')) {
            throw new AccessRefused('Approval request not found.', 'not_found', 404);
        }

        return $approval;
    }

    private function summary(ApprovalRequest $r, array $names, $activeSteps): array
    {
        $current = $activeSteps->first();

        return [
            'id' => (int) $r->id,
            'label' => $r->label,
            'permission' => $r->permission,
            'module' => Catalog::moduleOf($r->permission),
            'action' => Catalog::actionOf($r->permission),
            'status' => $r->status,
            'round' => (int) $r->round,
            'program_id' => $r->program_id,
            'subject' => ['type' => Str::snake(class_basename($r->subject_type)), 'id' => (int) $r->subject_id],
            'context' => $r->context ?: (object) [],
            'submitted_by' => $r->submitted_by ? ['id' => (int) $r->submitted_by, 'name' => $names[$r->submitted_by] ?? null] : null,
            'submitted_at' => $r->submitted_at?->toISOString(),
            'decided_at' => $r->decided_at?->toISOString(),
            'bypassed' => (bool) $r->bypassed,
            'action_status' => $r->action_status,
            'action_error' => $r->action_error,
            'voided_reason' => $r->voided_reason,
            'current_steps' => $activeSteps->map(fn ($s) => ['id' => (int) $s->id, 'position' => (int) $s->position, 'name' => $s->name, 'due_at' => $s->due_at?->toISOString()])->values()->all(),
            'due_at' => $current?->due_at?->toISOString(),
            'created_at' => $r->created_at?->toISOString(),
            'updated_at' => $r->updated_at?->toISOString(),
        ];
    }

    private function detail(User $user, ApprovalRequest $approval): array
    {
        $approval = $approval->fresh(['template', 'version']);
        $steps = $approval->steps()->with(['assignees', 'decisions'])->get();
        $ids = array_merge([$approval->submitted_by], $steps->flatMap(fn ($s) => $s->assignees->pluck('user_id')->merge($s->assignees->pluck('on_behalf_of_user_id'))
            ->merge($s->assignees->pluck('reassigned_from_user_id'))->merge($s->decisions->pluck('user_id'))->merge($s->decisions->pluck('on_behalf_of_user_id')))->all());
        $names = $this->names($ids);
        $active = $steps->where('round', $approval->round)->where('status', ApprovalRequestStep::ACTIVE);

        // My seat on the step waiting for me (the engine checks it again when I decide)
        $mine = ApprovalGate::pendingTasksOf((int) $user->id, (int) $approval->organization_id)->firstWhere('request_id', (int) $approval->id);
        $myStep = $mine ? $steps->firstWhere('id', $mine['step_id']) : null;
        $submitter = (int) $approval->submitted_by === (int) $user->id;

        return $this->summary($approval, $names, $active->values()) + [
            'payload' => $approval->payload ?: (object) [],
            'template' => $approval->template ? ['id' => (int) $approval->template->id, 'name' => $approval->template->name,
                'version' => (int) ($approval->version?->version ?? 0), 'current_version' => (int) $approval->template->current_version,
                'prevent_self_approval' => $this->engine->preventSelf($approval)] : null,
            'steps' => $steps->map(fn (ApprovalRequestStep $s) => [
                'id' => (int) $s->id,
                'round' => (int) $s->round,
                'position' => (int) $s->position,
                'stage' => (int) $s->stage,
                'name' => $s->name,
                'status' => $s->status,
                'rule' => $s->rule,
                'quorum' => $s->quorum,
                'checkpoint' => (bool) $s->checkpoint,
                'requires_signature' => (bool) $s->requires_signature,
                'comment_required' => (bool) $s->comment_required,
                'editable_fields' => $s->editableFields(),
                'activated_at' => $s->activated_at?->toISOString(),
                'due_at' => $s->due_at?->toISOString(),
                'completed_at' => $s->completed_at?->toISOString(),
                'escalated_at' => $s->escalated_at?->toISOString(),
                'approvers' => $s->assignees->map(fn (ApprovalStepAssignee $a) => [
                    'user_id' => (int) $a->user_id,
                    'name' => $names[$a->user_id] ?? null,
                    'source' => $a->source,
                    'active' => (bool) $a->active,
                    'removed_reason' => $a->removed_reason,
                    'on_behalf_of' => $a->on_behalf_of_user_id ? ['id' => (int) $a->on_behalf_of_user_id, 'name' => $names[$a->on_behalf_of_user_id] ?? null] : null,
                    'reassigned_from' => $a->reassigned_from_user_id ? ['id' => (int) $a->reassigned_from_user_id, 'name' => $names[$a->reassigned_from_user_id] ?? null] : null,
                ])->values()->all(),
                'decisions' => $s->decisions->map(fn (ApprovalDecision $d) => [
                    'id' => (int) $d->id,
                    'user' => ['id' => (int) $d->user_id, 'name' => $names[$d->user_id] ?? null],
                    'on_behalf_of' => $d->on_behalf_of_user_id ? ['id' => (int) $d->on_behalf_of_user_id, 'name' => $names[$d->on_behalf_of_user_id] ?? null] : null,
                    'decision' => $d->decision,
                    'comment' => $d->comment,
                    'signature' => $d->signature_name ? ['name' => $d->signature_name, 'signed_at' => $d->signed_at?->toISOString()] : null,
                    'edits' => $d->edits ?: null,
                    'created_at' => $d->created_at?->toISOString(),
                ])->values()->all(),
            ])->values()->all(),
            'my_decision' => $myStep ? [
                'step_id' => (int) $myStep->id,
                'step' => $myStep->name,
                'checkpoint' => (bool) $myStep->checkpoint,
                'requires_signature' => (bool) $myStep->requires_signature,
                'comment_required' => (bool) $myStep->comment_required,
                'editable_fields' => $myStep->editableFields(),
                'on_behalf_of' => $mine['on_behalf_of'],
            ] : null,
            'can' => [
                'decide' => $myStep !== null,
                'resubmit' => $submitter && $approval->status === ApprovalRequest::RETURNED,
                'cancel' => $submitter && $approval->isOpen(),
                'retry' => $submitter && $approval->status === ApprovalRequest::APPROVED && $approval->action_status === ApprovalRequest::ACTION_FAILED,
            ],
        ];
    }

    /** "program_milestone" → the stored class name, so the app can ask for a record's requests */
    private function subjectClass(string $type): string
    {
        $known = ['program_milestone' => \App\Models\Programs\ProgramMilestone::class];
        if (isset($known[$type])) {
            return (new $known[$type]())->getMorphClass();
        }

        return (string) ApprovalRequest::query()->select('subject_type')->distinct()->pluck('subject_type')
            ->first(fn ($class) => Str::snake(class_basename($class)) === $type, $type);
    }

    /** @return array<int,string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids ? User::whereIn('id', $ids)->get()->mapWithKeys(fn (User $u) => [(int) $u->id => self::personName($u)])->all() : [];
    }
}
