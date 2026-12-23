<?php

namespace App\Modules\Approvals\Services;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Anchors;
use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Approvals\ActionFailed;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Contracts\EditableSubject;
use App\Modules\Approvals\Contracts\ProvidesContext;
use App\Modules\Approvals\Models\ApprovalDecision;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalRequestStep;
use App\Modules\Approvals\Models\ApprovalStepAssignee;
use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Support\Definition;
use App\Modules\Approvals\Support\Snapshot;
use App\Service\Misc\ErrorLogService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The approval engine: submit, decide (approve, reject, return), resubmit, cancel, run the approved action once,
 * void on a material change, reassign, and the sweep (reminders, deadlines, escalation, delegates). Every change is in a
 * transaction with the request row locked; notices and the subject module's callbacks run after it commits.
 */
final class Engine
{
    public const MAX_REMINDERS = 3;
    public const STALE_ACTION_MINUTES = 30;

    // ── Matching ──────────────────────────────────────────────────────────────────────────────────────────

    /** The active template for this action: the program's own first, else the organization's */
    public function templateFor(int $organizationId, string $permission, ?int $programId): ?ApprovalTemplate
    {
        $query = ApprovalTemplate::where('organization_id', $organizationId)->where('permission', $permission)->where('status', ApprovalTemplate::ACTIVE);
        if ($programId) {
            $own = (clone $query)->where('program_id', $programId)->orderByDesc('id')->first();
            if ($own) {
                return $own;
            }
        }

        return (clone $query)->whereNull('program_id')->orderByDesc('id')->first();
    }

    public function requires(int $organizationId, string $permission, ?int $programId, array $context): bool
    {
        if (! Modules::on('approvals', $organizationId)) {
            return false;
        }
        $version = $this->templateFor($organizationId, $permission, $programId)?->currentVersion();

        return $version !== null && Definition::stages((array) $version->definition, $context) !== [];
    }

    public function openFor(Model $subject): ?ApprovalRequest
    {
        return ApprovalRequest::where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->whereIn('status', ApprovalRequest::OPEN)->orderByDesc('id')->first();
    }

    // ── Submit ────────────────────────────────────────────────────────────────────────────────────────────

    public function submit(User $submitter, string $permission, Model $subject, array $context, array $payload): ApprovalRequest
    {
        $organizationId = Anchors::organizationOf($subject) ?: Features::organizationOf($submitter);
        if (! $organizationId || Features::organizationOf($submitter) !== (int) $organizationId) {
            throw new AccessRefused('Not found.', 'not_found', 404);
        }
        $organizationId = (int) $organizationId;
        $programId = isset($context['program_id']) ? (int) $context['program_id'] : Anchors::programIdOf($subject);
        if (! $this->requires($organizationId, $permission, $programId, $context)) {
            throw new AccessRefused('This action does not need an approval.', 'not_required', 422);
        }
        if ($open = $this->openFor($subject)) {
            throw new AccessRefused('This is already waiting for approval.', 'already_open', 409, ['approval_request_id' => (int) $open->id]);
        }

        $template = $this->templateFor($organizationId, $permission, $programId);
        $version = $template->currentVersion();
        $definition = (array) $version->definition;
        $handler = ApprovalGate::handlerFor($permission);
        $snapshot = $handler ? $handler->snapshot($subject) : [];
        $label = $handler ? $handler->label($subject) : class_basename($subject).' #'.$subject->getKey();
        $bypassed = $this->bypasses($submitter, $organizationId, $definition);

        $request = new ApprovalRequest([
            'organization_id' => $organizationId,
            'approval_template_id' => $template->id,
            'approval_template_version_id' => $version->id,
            'permission' => $permission,
            'program_id' => $programId,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'label' => Str::limit($label, 250, ''),
            'context' => $context,
            'payload' => $payload,
            'snapshot' => $snapshot,
            'snapshot_hash' => Snapshot::hash($snapshot),
            'status' => ApprovalRequest::PENDING,
            'round' => 1,
            'submitted_by' => $submitter->id,
            'submitted_at' => now(),
            'bypassed' => $bypassed,
        ]);
        $stages = Definition::stages($definition, $context);
        if (! $bypassed) {
            $this->assertApprovers($request, $definition, $stages, $subject);
        }

        $notices = DB::transaction(function () use ($request, $definition, $stages, $subject, $bypassed, $submitter, $version) {
            $request->save();
            $this->createRound($request, $definition, $bypassed ? [] : $stages);
            $notices = [];
            if ($bypassed) {
                $request->update(['status' => ApprovalRequest::APPROVED, 'decided_at' => now()]);
            } else {
                $notices = $this->advance($request, $subject);
            }
            AccessAudit::log($request->organization_id, $submitter, $bypassed ? 'approval_bypassed' : 'approval_submitted', 'approval_request', $request->id, $request->label, [
                'status' => ['old' => null, 'new' => $request->status],
                'permission' => ['old' => null, 'new' => $request->permission],
                'template_version' => ['old' => null, 'new' => (int) $version->version],
                'steps' => ['old' => null, 'new' => count($stages)],
            ] + $this->contextChanges($request->context));

            return $notices;
        });

        $this->sendNotices($request, $notices);
        if ($request->fresh()->status === ApprovalRequest::APPROVED) {
            $this->runAction($request->fresh(), $submitter);
        }

        return $request->fresh();
    }

    // ── Decide ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * approve | reject | return, with the comment, the typed-name signature and the allowed field edits.
     *
     * @param  array<string,mixed>  $edits
     */
    public function decide(User $user, ApprovalRequest $request, string $decision, ?string $comment, ?string $signature, array $edits = [], ?int $stepId = null): ApprovalRequest
    {
        if (! in_array($decision, ApprovalDecision::ALL, true)) {
            throw new AccessRefused('Choose approve, reject or return.', 'invalid', 422, ['errors' => ['decision' => ['Choose approve, reject or return.']]]);
        }
        $comment = $comment !== null ? trim($comment) : null;

        $result = DB::transaction(function () use ($user, $request, $decision, $comment, $signature, $edits, $stepId) {
            /** @var ApprovalRequest $request */
            $request = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== ApprovalRequest::PENDING) {
                throw new AccessRefused('This request is not waiting for decisions.', 'not_pending', 422);
            }
            $subject = $request->subject();
            if ($reason = $this->changed($request, $subject)) {
                $this->voidLocked($request, $reason, $user);

                return ['voided' => $request];
            }

            [$step, $seat, $lost] = $this->seatFor($user, $request, $subject, $stepId);
            if ($lost) {
                $seat->update(['active' => false, 'removed_reason' => 'not_eligible']);

                return ['lost' => true];
            }

            // The rules of the step
            if ($decision !== ApprovalDecision::APPROVE || $step->comment_required) {
                if ($comment === null || $comment === '') {
                    $message = $decision === ApprovalDecision::APPROVE ? 'This step needs a comment.' : 'Say why, so the submitter knows what to do.';
                    throw new AccessRefused($message, 'comment_required', 422, ['errors' => ['comment' => [$message]]]);
                }
            }
            if ($comment !== null && strlen($comment) > 5000) {
                throw new AccessRefused('A comment has at most 5000 characters.', 'invalid', 422, ['errors' => ['comment' => ['A comment has at most 5000 characters.']]]);
            }
            if ($decision === ApprovalDecision::REJECT && $step->checkpoint) {
                throw new AccessRefused('A checkpoint cannot reject: return it for changes instead.', 'checkpoint_no_reject', 422);
            }
            $signed = null;
            if ($decision === ApprovalDecision::APPROVE && $step->requires_signature) {
                $signed = $this->checkSignature($user, $signature);
            }
            $editDiff = $decision === ApprovalDecision::APPROVE ? $this->checkEdits($request, $step, $edits) : [];
            if ($decision !== ApprovalDecision::APPROVE && $edits) {
                throw new AccessRefused('Fields can be edited only when approving.', 'invalid', 422, ['errors' => ['edits' => ['Fields can be edited only when approving.']]]);
            }

            ApprovalDecision::create([
                'approval_request_id' => $request->id,
                'approval_request_step_id' => $step->id,
                'round' => $request->round,
                'user_id' => $user->id,
                'on_behalf_of_user_id' => $seat->on_behalf_of_user_id,
                'decision' => $decision,
                'comment' => $comment !== '' ? $comment : null,
                'signature_name' => $signed,
                'signed_at' => $signed !== null ? now() : null,
                'signature_ip' => $signed !== null && app()->bound('request') ? request()->ip() : null,
                'edits' => $editDiff ?: null,
                'created_at' => now(),
            ]);
            if ($editDiff) {
                $payload = (array) $request->payload;
                foreach ($editDiff as $field => $change) {
                    data_set($payload, $field, $change['new']);
                }
                $request->payload = $payload;
            }

            $oldStatus = $request->status;
            $outcome = $decision === ApprovalDecision::RETURN ? 'returned' : $this->evaluate($step);
            $notices = [];
            if ($outcome === 'approved') {
                $step->update(['status' => ApprovalRequestStep::APPROVED, 'completed_at' => now()]);
                $request->save();
                $notices = $this->advance($request, $subject);
            } elseif ($outcome === 'rejected' || $outcome === 'returned') {
                $step->update(['status' => $outcome === 'rejected' ? ApprovalRequestStep::REJECTED : ApprovalRequestStep::RETURNED, 'completed_at' => now()]);
                $this->cancelActiveSteps($request);
                $request->status = $outcome === 'rejected' ? ApprovalRequest::REJECTED : ApprovalRequest::RETURNED;
                $request->decided_at = $outcome === 'rejected' ? now() : null;
                $request->save();
            } else {
                $request->save();
            }

            $changes = [
                'decision' => ['old' => null, 'new' => $decision],
                'step' => ['old' => null, 'new' => $step->position.'. '.$step->name],
                'step_status' => ['old' => ApprovalRequestStep::ACTIVE, 'new' => $step->fresh()->status],
                'status' => ['old' => $oldStatus, 'new' => $request->status],
            ];
            if ($comment) {
                $changes['comment'] = ['old' => null, 'new' => Str::limit($comment, 500)];
            }
            if ($seat->on_behalf_of_user_id) {
                $changes['on_behalf_of'] = ['old' => null, 'new' => Notifier::name(User::find($seat->on_behalf_of_user_id))];
            }
            if ($signed !== null) {
                $changes['signed_as'] = ['old' => null, 'new' => $signed];
            }
            foreach ($editDiff as $field => $change) {
                $changes['edit.'.$field] = $change;
            }
            // A delegate deciding for someone: the audit row records that person (on_behalf_of_user_id, Phase 9)
            AccessAudit::onBehalfOf($seat->on_behalf_of_user_id ? (int) $seat->on_behalf_of_user_id : null, fn () => AccessAudit::log(
                $request->organization_id, $user, $decision === ApprovalDecision::RETURN ? 'approval_returned' : 'approval_decided',
                'approval_request', $request->id, $request->label, $changes));

            return ['request' => $request, 'notices' => $notices, 'edits' => $editDiff];
        });

        if (isset($result['voided'])) {
            Notifier::outcome($result['voided'], 'voided', null, null, $this->waitingOn($result['voided']));
            throw new AccessRefused('The record changed after it was submitted, so this approval is void. It must be submitted again.', 'subject_changed', 409);
        }
        if (isset($result['lost'])) {
            throw new AccessRefused('You no longer hold the role or access this step needs.', 'not_an_approver', 403);
        }

        /** @var ApprovalRequest $request */
        $request = $result['request']->fresh();
        $handler = ApprovalGate::handlerFor($request->permission);
        if ($result['edits'] && $handler instanceof EditableSubject) {
            $this->safely(fn () => $handler->applyEdits($request, $result['edits']), 'applyEdits');
        }
        $this->sendNotices($request, $result['notices']);
        if ($request->status === ApprovalRequest::REJECTED) {
            Notifier::outcome($request, 'rejected', $user, $comment);
            $this->safely(fn () => $handler?->rejected($request), 'rejected');
        } elseif ($request->status === ApprovalRequest::RETURNED) {
            Notifier::outcome($request, 'returned', $user, $comment);
            $this->safely(fn () => $handler?->returned($request), 'returned');
        } elseif ($request->status === ApprovalRequest::APPROVED) {
            $this->runAction($request, $user);
        }

        return $request->fresh();
    }

    // ── Resubmit, cancel, retry ───────────────────────────────────────────────────────────────────────────

    public function resubmit(User $user, ApprovalRequest $request, array $payload = [], ?string $comment = null): ApprovalRequest
    {
        if ((int) $request->submitted_by !== (int) $user->id) {
            throw new AccessRefused('Only the person who submitted it can resubmit it.', 'not_submitter', 403);
        }
        if ($request->status !== ApprovalRequest::RETURNED) {
            throw new AccessRefused('Only a request sent back for changes can be resubmitted.', 'not_returned', 422);
        }
        $subject = $request->subject();
        if (! $subject) {
            throw new AccessRefused('The record of this request no longer exists.', 'subject_deleted', 422);
        }
        $handler = ApprovalGate::handlerFor($request->permission);
        $context = (array) $request->context;
        if ($handler instanceof ProvidesContext) {
            $context = array_merge($context, $handler->context($subject));
        }
        $newPayload = (array) $request->payload;
        foreach ($payload as $field => $value) {
            if (array_key_exists($field, $newPayload) && (is_scalar($value) || $value === null) && strlen((string) $value) <= 2000) {
                $newPayload[$field] = $value;
            }
        }
        $definition = (array) $request->version->definition;
        $stages = Definition::stages($definition, $context);
        $snapshot = $handler ? $handler->snapshot($subject) : [];
        $probe = $request->replicate();
        $this->assertApprovers($probe, $definition, $stages, $subject);

        $notices = DB::transaction(function () use ($request, $user, $context, $newPayload, $snapshot, $definition, $stages, $subject, $comment, $handler) {
            $request = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== ApprovalRequest::RETURNED) {
                throw new AccessRefused('Only a request sent back for changes can be resubmitted.', 'not_returned', 422);
            }
            $oldRound = $request->round;
            $request->fill([
                'round' => $oldRound + 1, 'status' => ApprovalRequest::PENDING, 'context' => $context, 'payload' => $newPayload,
                'snapshot' => $snapshot, 'snapshot_hash' => Snapshot::hash($snapshot), 'decided_at' => null, 'submitted_at' => now(),
                'label' => $handler ? Str::limit($handler->label($subject), 250, '') : $request->label,
            ])->save();
            $this->createRound($request, $definition, $stages);
            $notices = $this->advance($request, $subject);
            $changes = ['status' => ['old' => ApprovalRequest::RETURNED, 'new' => $request->status], 'round' => ['old' => $oldRound, 'new' => $request->round]];
            if ($comment) {
                $changes['comment'] = ['old' => null, 'new' => Str::limit(trim($comment), 500)];
            }
            AccessAudit::log($request->organization_id, $user, 'approval_resubmitted', 'approval_request', $request->id, $request->label, $changes + $this->contextChanges($context));

            return $notices;
        });

        $request = $request->fresh();
        $this->sendNotices($request, $notices);
        if ($request->status === ApprovalRequest::APPROVED) {
            $this->runAction($request, $user);
        }

        return $request->fresh();
    }

    public function cancel(User $user, ApprovalRequest $request, ?string $reason = null): ApprovalRequest
    {
        if ((int) $request->submitted_by !== (int) $user->id) {
            throw new AccessRefused('Only the person who submitted it can withdraw it.', 'not_submitter', 403);
        }
        $waiting = $this->waitingOn($request);
        DB::transaction(function () use ($request, $user, $reason) {
            $locked = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isOpen()) {
                throw new AccessRefused('Only an open request can be withdrawn.', 'not_open', 422);
            }
            $old = $locked->status;
            $this->cancelActiveSteps($locked);
            $locked->update(['status' => ApprovalRequest::CANCELLED, 'decided_at' => now()]);
            $changes = ['status' => ['old' => $old, 'new' => ApprovalRequest::CANCELLED]];
            if ($reason) {
                $changes['reason'] = ['old' => null, 'new' => Str::limit(trim($reason), 500)];
            }
            AccessAudit::log($locked->organization_id, $user, 'approval_cancelled', 'approval_request', $locked->id, $locked->label, $changes);
        });
        Notifier::outcome($request->fresh(), 'cancelled', $user, null, $waiting);

        return $request->fresh();
    }

    /** Run a failed action again (the submitter; every check runs again) */
    public function retry(User $user, ApprovalRequest $request): ApprovalRequest
    {
        if ((int) $request->submitted_by !== (int) $user->id) {
            throw new AccessRefused('Only the person who submitted it can retry it.', 'not_submitter', 403);
        }
        if ($request->status !== ApprovalRequest::APPROVED || $request->action_status !== ApprovalRequest::ACTION_FAILED) {
            throw new AccessRefused('Only an approved request whose action failed can be retried.', 'not_failed', 422);
        }

        return $this->runAction($request, $user);
    }

    // ── The approved action ───────────────────────────────────────────────────────────────────────────────

    /** Runs the handler's approved() once: claimed under a row lock, the snapshot checked first, the result stored */
    public function runAction(ApprovalRequest $request, ?User $actor = null): ApprovalRequest
    {
        $claim = DB::transaction(function () use ($request, $actor) {
            $locked = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ApprovalRequest::APPROVED || in_array($locked->action_status, [ApprovalRequest::ACTION_RUNNING, ApprovalRequest::ACTION_DONE], true)) {
                return null;
            }
            if ($reason = $this->changed($locked, $locked->subject())) {
                $this->voidLocked($locked, $reason, $actor);

                return ['voided' => $locked];
            }
            $locked->update([
                'action_status' => ApprovalRequest::ACTION_RUNNING, 'action_attempts' => $locked->action_attempts + 1,
                'action_started_at' => now(), 'action_error' => null,
            ]);

            return ['run' => $locked];
        });
        if ($claim === null) {
            return $request->fresh();
        }
        if (isset($claim['voided'])) {
            Notifier::outcome($claim['voided'], 'voided');

            return $request->fresh();
        }

        /** @var ApprovalRequest $locked */
        $locked = $claim['run'];
        $handler = ApprovalGate::handlerFor($locked->permission);
        try {
            $handler?->approved($locked);
            $locked->refresh()->update(['action_status' => ApprovalRequest::ACTION_DONE, 'action_ran_at' => now()]);
            AccessAudit::log($locked->organization_id, $actor, 'approval_completed', 'approval_request', $locked->id, $locked->label, [
                'action_status' => ['old' => ApprovalRequest::ACTION_RUNNING, 'new' => ApprovalRequest::ACTION_DONE],
                'acted_as' => ['old' => null, 'new' => Notifier::name($locked->submitter)],
            ]);
            Notifier::outcome($locked->fresh(), 'completed', $actor);
        } catch (\Throwable $e) {
            if (! $e instanceof ActionFailed && ! $e instanceof AccessRefused) {
                ErrorLogService::report($e, ['approval_request' => $locked->id]);
            }
            $message = ($e instanceof ActionFailed || $e instanceof AccessRefused) ? $e->getMessage() : 'The action could not be completed. Please try again later.';
            $locked->refresh()->update(['action_status' => ApprovalRequest::ACTION_FAILED, 'action_error' => Str::limit($message, 480)]);
            AccessAudit::log($locked->organization_id, $actor, 'approval_action_failed', 'approval_request', $locked->id, $locked->label, [
                'action_status' => ['old' => ApprovalRequest::ACTION_RUNNING, 'new' => ApprovalRequest::ACTION_FAILED],
                'error' => ['old' => null, 'new' => Str::limit($message, 480)],
            ]);
            Notifier::outcome($locked->fresh(), 'action_failed', $actor);
        }

        return $locked->fresh();
    }

    // ── Void, reassign ────────────────────────────────────────────────────────────────────────────────────

    /** The subject changed (or is gone): the open or not yet acted approval is void and must be submitted again */
    public function void(ApprovalRequest $request, string $reason, ?User $actor = null): bool
    {
        $waiting = $this->waitingOn($request);
        $done = DB::transaction(function () use ($request, $reason, $actor) {
            $locked = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $canVoid = $locked->isOpen() || ($locked->status === ApprovalRequest::APPROVED && $locked->action_status !== ApprovalRequest::ACTION_DONE && $locked->action_status !== ApprovalRequest::ACTION_RUNNING);
            if (! $canVoid) {
                return false;
            }
            $this->voidLocked($locked, $reason, $actor);

            return true;
        });
        if ($done) {
            Notifier::outcome($request->fresh(), 'voided', null, null, $waiting);
        }

        return $done;
    }

    private function voidLocked(ApprovalRequest $request, string $reason, ?User $actor): void
    {
        $old = $request->status;
        $this->cancelActiveSteps($request);
        $request->update(['status' => ApprovalRequest::VOIDED, 'voided_reason' => $reason, 'decided_at' => now(), 'action_status' => null]);
        AccessAudit::log($request->organization_id, $actor, 'approval_voided', 'approval_request', $request->id, $request->label, [
            'status' => ['old' => $old, 'new' => ApprovalRequest::VOIDED],
            'reason' => ['old' => null, 'new' => $reason],
        ]);
    }

    /**
     * Moves a person's open decisions to someone else (offboarding, delegation, an admin fixing a stuck request).
     * Requests where the new person cannot decide (not eligible, or the submitter) are left as they are.
     *
     * @param  list<int>|null  $requestIds
     */
    public function reassign(int $organizationId, int $fromUserId, int $toUserId, ?array $requestIds = null, ?User $by = null): int
    {
        $to = User::find($toUserId);
        if (! $to || $fromUserId === $toUserId) {
            return 0;
        }
        $rows = ApprovalStepAssignee::query()->where('user_id', $fromUserId)->where('active', true)
            ->whereIn('approval_request_step_id', ApprovalRequestStep::where('status', ApprovalRequestStep::ACTIVE)->select('id'))
            ->whereIn('approval_request_id', ApprovalRequest::where('organization_id', $organizationId)->where('status', ApprovalRequest::PENDING)->select('id'))
            ->when($requestIds !== null, fn ($q) => $q->whereIn('approval_request_id', array_map('intval', $requestIds)))
            ->get()->groupBy('approval_request_id');

        $moved = 0;
        foreach ($rows as $requestId => $seats) {
            $request = ApprovalRequest::find($requestId);
            $subject = $request?->subject();
            if (! $request || ($this->preventSelf($request) && $toUserId === (int) $request->submitted_by) || ! Approvers::eligible($to, $request, $subject)) {
                continue;
            }
            $count = DB::transaction(function () use ($seats, $toUserId, $fromUserId) {
                $count = 0;
                foreach ($seats as $seat) {
                    $step = $seat->step;
                    if ($this->hasDecided($step, $seat->principalId())) {
                        continue;
                    }
                    $seat->update(['active' => false, 'removed_reason' => 'reassigned']);
                    $exists = ApprovalStepAssignee::where('approval_request_step_id', $step->id)->where('user_id', $toUserId)->where('active', true)->exists();
                    if (! $exists) {
                        ApprovalStepAssignee::create([
                            'approval_request_step_id' => $step->id, 'approval_request_id' => $step->approval_request_id, 'user_id' => $toUserId,
                            'source' => 'reassigned', 'on_behalf_of_user_id' => $seat->on_behalf_of_user_id, 'reassigned_from_user_id' => $fromUserId, 'active' => true,
                        ]);
                    }
                    $count++;
                }

                return $count;
            });
            if ($count > 0) {
                $moved += $count;
                AccessAudit::log($organizationId, $by, 'approval_reassigned', 'approval_request', $request->id, $request->label, [
                    'approver' => ['old' => Notifier::name(User::find($fromUserId)), 'new' => Notifier::name($to)],
                ]);
                foreach ($request->currentSteps()->where('status', ApprovalRequestStep::ACTIVE)->get() as $step) {
                    Notifier::asked($request, $step, [$toUserId], 'reassigned');
                }
            }
        }

        return $moved;
    }

    // ── The inbox ─────────────────────────────────────────────────────────────────────────────────────────

    /** The decisions waiting for this person in this organization (their own seats and the ones they hold for others) */
    public function pendingTasksOf(int $userId, int $organizationId): Collection
    {
        if (! Modules::on('approvals', $organizationId)) {
            return collect();
        }
        return DB::table('approval_step_assignees as a')
            ->join('approval_request_steps as s', 's.id', '=', 'a.approval_request_step_id')
            ->join('approval_requests as r', 'r.id', '=', 'a.approval_request_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.submitted_by')
            ->leftJoin('users as b', 'b.id', '=', 'a.on_behalf_of_user_id')
            ->where('a.user_id', $userId)->where('a.active', true)
            ->where('s.status', ApprovalRequestStep::ACTIVE)->whereColumn('s.round', 'r.round')
            ->where('r.status', ApprovalRequest::PENDING)->where('r.organization_id', $organizationId)
            ->whereNotExists(fn ($q) => $q->from('approval_decisions as d')->whereColumn('d.approval_request_step_id', 's.id')->whereColumn('d.round', 's.round')
                ->whereRaw('coalesce(d.on_behalf_of_user_id, d.user_id) = coalesce(a.on_behalf_of_user_id, a.user_id)'))
            ->orderBy('s.activated_at')->orderBy('r.id')
            ->get([
                'r.id as request_id', 'r.label', 'r.permission', 'r.program_id', 'r.submitted_at', 'r.round', 's.id as step_id', 's.name as step_name',
                's.position', 's.activated_at', 's.due_at', 's.requires_signature', 's.comment_required', 's.checkpoint', 'a.source', 'a.on_behalf_of_user_id',
                'u.first_name as by_first', 'u.last_name as by_last', 'u.display_name as by_display', 'u.email as by_email',
                'b.first_name as for_first', 'b.last_name as for_last', 'b.display_name as for_display',
            ])
            ->unique(fn ($row) => $row->request_id.':'.$row->step_id)->values()
            ->map(function ($row) {
                $by = trim(($row->by_first ?? '').' '.($row->by_last ?? '')) ?: ($row->by_display ?: $row->by_email);
                $for = $row->on_behalf_of_user_id ? (trim(($row->for_first ?? '').' '.($row->for_last ?? '')) ?: $row->for_display) : null;

                return [
                    'request_id' => (int) $row->request_id,
                    'step_id' => (int) $row->step_id,
                    'label' => $row->label,
                    'permission' => $row->permission,
                    'program_id' => $row->program_id ? (int) $row->program_id : null,
                    'step' => ['position' => (int) $row->position, 'name' => $row->step_name, 'checkpoint' => (bool) $row->checkpoint,
                        'requires_signature' => (bool) $row->requires_signature, 'comment_required' => (bool) $row->comment_required],
                    'round' => (int) $row->round,
                    'submitted_by' => $by,
                    'submitted_at' => $row->submitted_at ? \Illuminate\Support\Carbon::parse($row->submitted_at)->toISOString() : null,
                    'waiting_since' => $row->activated_at ? \Illuminate\Support\Carbon::parse($row->activated_at)->toISOString() : null,
                    'due_at' => $row->due_at ? \Illuminate\Support\Carbon::parse($row->due_at)->toISOString() : null,
                    'overdue' => $row->due_at !== null && \Illuminate\Support\Carbon::parse($row->due_at)->isPast(),
                    'source' => $row->source,
                    'on_behalf_of' => $for,
                ];
            });
    }

    // ── The sweep ─────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string,int> what it did */
    public function sweep(): array
    {
        $done = ['reminded' => 0, 'overdue' => 0, 'escalated' => 0, 'removed' => 0, 'delegates' => 0, 'completed' => 0, 'voided' => 0, 'interrupted' => 0];
        $stepIds = ApprovalRequestStep::where('status', ApprovalRequestStep::ACTIVE)
            ->whereIn('approval_request_id', ApprovalRequest::where('status', ApprovalRequest::PENDING)->select('id'))->pluck('id');

        foreach ($stepIds as $stepId) {
            try {
                $this->sweepStep((int) $stepId, $done);
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['approvals_sweep_step' => $stepId]);
            }
        }

        // An action that started and never finished (the process stopped): failed, so the submitter can retry
        $stale = ApprovalRequest::where('action_status', ApprovalRequest::ACTION_RUNNING)->where('action_started_at', '<', now()->subMinutes(self::STALE_ACTION_MINUTES))->get();
        foreach ($stale as $request) {
            $request->update(['action_status' => ApprovalRequest::ACTION_FAILED, 'action_error' => 'The action was interrupted. Check the record, then retry if it was not done.']);
            AccessAudit::log($request->organization_id, null, 'approval_action_failed', 'approval_request', $request->id, $request->label, [
                'action_status' => ['old' => ApprovalRequest::ACTION_RUNNING, 'new' => ApprovalRequest::ACTION_FAILED],
                'error' => ['old' => null, 'new' => 'interrupted'],
            ]);
            Notifier::outcome($request->fresh(), 'action_failed');
            $done['interrupted']++;
        }

        return $done;
    }

    private function sweepStep(int $stepId, array &$done): void
    {
        $step = ApprovalRequestStep::find($stepId);
        $request = $step?->request;
        if (! $step || ! $request || $request->status !== ApprovalRequest::PENDING || $step->round !== $request->round
            || ! Modules::on('approvals', (int) $request->organization_id)) {
            return;
        }
        $subject = $request->subject();
        if ($reason = $this->changed($request, $subject)) {
            if ($this->void($request, $reason)) {
                $done['voided']++;
            }

            return;
        }
        $definition = (array) $step->definition;
        $preventSelf = $this->preventSelf($request);

        // People who lost their access or role leave the step
        foreach ($step->assignees()->where('active', true)->get() as $seat) {
            $user = User::find($seat->user_id);
            $ok = Approvers::eligible($user, $request, $subject)
                && ! ($seat->source === 'role' && $seat->via_role_id && ! Approvers::holdsRole($user, (int) $request->organization_id, (int) $seat->via_role_id));
            if (! $ok) {
                $seat->update(['active' => false, 'removed_reason' => 'not_eligible']);
                $done['removed']++;
            }
        }

        // Nobody left on the step: its escalation target, then the owner, take it
        if (! $step->assignees()->where('active', true)->exists()) {
            $fill = $this->peopleFor($request, array_merge($definition, ['approver_role_ids' => [], 'approver_user_ids' => []]), $subject, $preventSelf);
            foreach ($fill as $userId => $why) {
                ApprovalStepAssignee::create(['approval_request_step_id' => $step->id, 'approval_request_id' => $step->approval_request_id,
                    'user_id' => $userId, 'source' => 'fallback', 'active' => true]);
            }
            if ($fill) {
                Notifier::asked($request, $step, array_keys($fill));
            }
        }

        // Delegates named since the step started (Phase 9)
        $done['delegates'] += count($this->addDelegates($request, $step, $subject, $preventSelf));

        // A step that is complete now (everyone left approved), e.g. after someone lost their seat
        if ($this->evaluate($step) === 'approved') {
            $notices = DB::transaction(function () use ($request, $step, $subject) {
                $locked = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
                $fresh = $step->fresh();
                if ($locked->status !== ApprovalRequest::PENDING || $fresh->status !== ApprovalRequestStep::ACTIVE) {
                    return null;
                }
                $fresh->update(['status' => ApprovalRequestStep::APPROVED, 'completed_at' => now()]);

                return $this->advance($locked, $subject);
            });
            if ($notices !== null) {
                $done['completed']++;
                $request = $request->fresh();
                $this->sendNotices($request, $notices);
                if ($request->status === ApprovalRequest::APPROVED) {
                    $this->runAction($request);
                }
            }

            return;
        }

        $now = now();
        $undecided = fn () => $step->assignees()->where('active', true)->get()->filter(fn ($s) => ! $this->hasDecided($step, $s->principalId()))->pluck('user_id')->unique()->values()->all();

        // Reminders: every reminder_hours, at most MAX_REMINDERS times
        $every = (int) ($definition['reminder_hours'] ?? 0);
        if ($every > 0 && $step->reminders_sent < self::MAX_REMINDERS && $step->activated_at
            && ($step->last_reminded_at ?? $step->activated_at)->copy()->addHours($every)->lte($now)) {
            $people = $undecided();
            $step->update(['reminders_sent' => $step->reminders_sent + 1, 'last_reminded_at' => $now]);
            if ($people) {
                Notifier::asked($request, $step, $people, 'reminder');
                $done['reminded']++;
            }
        }

        // The deadline passed: once
        if ($step->due_at && $step->due_at->lte($now) && ! $step->overdue_notified_at) {
            $step->update(['overdue_notified_at' => $now]);
            Notifier::asked($request, $step, $undecided(), 'overdue');
            $done['overdue']++;
        }

        // Escalation: once, after escalate_after_hours
        $after = (int) ($definition['escalate_after_hours'] ?? 0);
        if ($after > 0 && ! $step->escalated_at && $step->activated_at && $step->activated_at->copy()->addHours($after)->lte($now)) {
            $targets = Approvers::escalationTargets($request, $definition, $subject, $preventSelf);
            $added = [];
            DB::transaction(function () use ($step, $targets, &$added, $now) {
                $step->update(['escalated_at' => $now]);
                foreach ($targets as $userId => $why) {
                    if (! $step->assignees()->where('user_id', $userId)->where('active', true)->exists()) {
                        ApprovalStepAssignee::create(['approval_request_step_id' => $step->id, 'approval_request_id' => $step->approval_request_id,
                            'user_id' => $userId, 'source' => 'escalation', 'active' => true]);
                        $added[] = (int) $userId;
                    }
                }
            });
            AccessAudit::log($request->organization_id, null, 'approval_escalated', 'approval_request', $request->id, $request->label, [
                'step' => ['old' => null, 'new' => $step->position.'. '.$step->name],
                'escalated_to' => ['old' => null, 'new' => implode(', ', array_map(fn ($id) => Notifier::name(User::find($id)), $added)) ?: 'nobody available'],
            ]);
            if ($added) {
                Notifier::asked($request, $step, $added, 'escalated');
            }
            $done['escalated']++;
        }
    }

    // ── Internals ─────────────────────────────────────────────────────────────────────────────────────────

    /** null, or why the request can no longer stand: the subject is gone or its material fields changed */
    private function changed(ApprovalRequest $request, ?Model $subject): ?string
    {
        if (! $subject) {
            return 'subject_deleted';
        }
        $handler = ApprovalGate::handlerFor($request->permission);
        if ($handler && Snapshot::hash($handler->snapshot($subject)) !== $request->snapshot_hash) {
            return 'subject_changed';
        }

        return null;
    }

    public function preventSelf(ApprovalRequest $request): bool
    {
        $definition = (array) ($request->version?->definition ?? []);

        return array_key_exists('prevent_self_approval', $definition) ? (bool) $definition['prevent_self_approval'] : true;
    }

    private function bypasses(User $submitter, int $organizationId, array $definition): bool
    {
        foreach ((array) ($definition['bypass_role_ids'] ?? []) as $roleId) {
            if (Approvers::holdsRole($submitter, $organizationId, (int) $roleId)) {
                return true;
            }
        }

        return false;
    }

    /** Copy the version's steps for this round: the ones that apply wait for their stage, the others are skipped */
    private function createRound(ApprovalRequest $request, array $definition, array $stages): void
    {
        foreach (array_values((array) ($definition['steps'] ?? [])) as $i => $step) {
            ApprovalRequestStep::create([
                'approval_request_id' => $request->id,
                'round' => $request->round,
                'position' => $i + 1,
                'stage' => $stages[$i] ?? 0,
                'name' => (string) ($step['name'] ?? 'Step '.($i + 1)),
                'status' => isset($stages[$i]) ? ApprovalRequestStep::WAITING : ApprovalRequestStep::SKIPPED,
                'rule' => (string) ($step['rule'] ?? 'one'),
                'quorum' => $step['quorum'] ?? null,
                'checkpoint' => (bool) ($step['checkpoint'] ?? false),
                'requires_signature' => (bool) ($step['requires_signature'] ?? false),
                'comment_required' => (bool) ($step['comment_required'] ?? false),
                'can_edit' => (bool) ($step['can_edit'] ?? false),
                'definition' => $step,
            ]);
        }
    }

    /**
     * Start the next stage when nothing is active; with nothing left, the request is approved.
     *
     * @return list<array{0:ApprovalRequestStep, 1:list<int>}> who to tell, per step
     */
    private function advance(ApprovalRequest $request, ?Model $subject): array
    {
        $steps = ApprovalRequestStep::where('approval_request_id', $request->id)->where('round', $request->round)->orderBy('position')->get();
        if ($steps->contains(fn ($s) => $s->status === ApprovalRequestStep::ACTIVE)) {
            return [];
        }
        $waiting = $steps->where('status', ApprovalRequestStep::WAITING);
        if ($waiting->isEmpty()) {
            $request->update(['status' => ApprovalRequest::APPROVED, 'decided_at' => now()]);

            return [];
        }
        $stage = (int) $waiting->min('stage');
        $notices = [];
        $preventSelf = $this->preventSelf($request);
        foreach ($waiting->where('stage', $stage) as $step) {
            $notices[] = [$step, $this->activateStep($request, $step, $subject, $preventSelf)];
        }

        return $notices;
    }

    /** @return list<int> everyone who may now decide the step */
    private function activateStep(ApprovalRequest $request, ApprovalRequestStep $step, ?Model $subject, bool $preventSelf): array
    {
        $people = $this->peopleFor($request, (array) $step->definition, $subject, $preventSelf);
        $hours = (int) ($step->definition['due_hours'] ?? 0);
        $step->update(['status' => ApprovalRequestStep::ACTIVE, 'activated_at' => now(), 'due_at' => $hours > 0 ? now()->addHours($hours) : null]);
        foreach ($people as $userId => $why) {
            ApprovalStepAssignee::create([
                'approval_request_step_id' => $step->id, 'approval_request_id' => $request->id, 'user_id' => $userId,
                'source' => $why['source'], 'via_role_id' => $why['via_role_id'] ?? null, 'active' => true,
            ]);
        }
        $delegates = $this->addDelegates($request, $step, $subject, $preventSelf);

        return array_values(array_unique(array_merge(array_keys($people), $delegates)));
    }

    /** The step's approvers; when too few, its escalation target, then the owner, fill in (source "fallback") */
    private function peopleFor(ApprovalRequest $request, array $definition, ?Model $subject, bool $preventSelf): array
    {
        $needed = $this->needed($definition);
        $people = Approvers::forStep($request, $definition, $subject, $preventSelf);
        if (count($people) < $needed) {
            foreach (Approvers::escalationTargets($request, $definition, $subject, $preventSelf) as $userId => $why) {
                $people[$userId] ??= ['source' => 'fallback', 'via_role_id' => null];
            }
        }
        if (count($people) < $needed) {
            $owner = Approvers::ownerOf((int) $request->organization_id);
            if ($owner && ! ($preventSelf && $owner === (int) $request->submitted_by) && Approvers::eligible(User::find($owner), $request, $subject)) {
                $people[$owner] ??= ['source' => 'fallback', 'via_role_id' => null];
            }
        }
        ksort($people);

        return $people;
    }

    private function needed(array $definition): int
    {
        return ($definition['rule'] ?? 'one') === 'quorum' ? max(1, (int) ($definition['quorum'] ?? 1)) : 1;
    }

    /** Fail closed at submit: every step that applies must have enough people who can decide it now */
    private function assertApprovers(ApprovalRequest $request, array $definition, array $stages, ?Model $subject): void
    {
        $preventSelf = array_key_exists('prevent_self_approval', $definition) ? (bool) $definition['prevent_self_approval'] : true;
        foreach ($stages as $i => $stage) {
            $step = (array) $definition['steps'][$i];
            if (count($this->peopleFor($request, $step, $subject, $preventSelf)) < $this->needed($step)) {
                $name = (string) ($step['name'] ?? 'Step '.($i + 1));
                throw new AccessRefused("Nobody can approve the step “{$name}” right now, so this cannot be sent for approval. Ask an admin to check the approval template.",
                    'no_approvers', 422, ['step' => $i + 1]);
            }
        }
    }

    /** @return list<int> the delegates added */
    private function addDelegates(ApprovalRequest $request, ApprovalRequestStep $step, ?Model $subject, bool $preventSelf): array
    {
        if (! ApprovalGate::hasDelegateResolver()) {
            return [];
        }
        $added = [];
        foreach ($step->assignees()->where('active', true)->whereNull('on_behalf_of_user_id')->get() as $seat) {
            $delegate = ApprovalGate::delegateOf((int) $seat->user_id, (int) $request->organization_id, (string) $request->permission, $request->program_id);
            if (! $delegate || $delegate === (int) $seat->user_id || ($preventSelf && $delegate === (int) $request->submitted_by)) {
                continue;
            }
            if ($step->assignees()->where('user_id', $delegate)->where('active', true)->exists()) {
                continue;
            }
            if (! Approvers::eligible(User::find($delegate), $request, $subject)) {
                continue;
            }
            ApprovalStepAssignee::create([
                'approval_request_step_id' => $step->id, 'approval_request_id' => $request->id, 'user_id' => $delegate,
                'source' => 'delegate', 'on_behalf_of_user_id' => $seat->user_id, 'active' => true,
            ]);
            $added[] = $delegate;
        }

        return $added;
    }

    /**
     * The step this person decides now and their seat on it, and whether they lost it (no longer eligible). A delegate
     * named after the step started is seated "on behalf of" their principal.
     *
     * @return array{0:ApprovalRequestStep, 1:ApprovalStepAssignee, 2:bool}
     */
    private function seatFor(User $user, ApprovalRequest $request, ?Model $subject, ?int $stepId): array
    {
        $preventSelf = $this->preventSelf($request);
        if ($preventSelf && (int) $user->id === (int) $request->submitted_by) {
            throw new AccessRefused('You cannot decide on your own request.', 'self_approval', 403);
        }
        $steps = ApprovalRequestStep::where('approval_request_id', $request->id)->where('round', $request->round)
            ->where('status', ApprovalRequestStep::ACTIVE)->when($stepId, fn ($q) => $q->whereKey($stepId))->orderBy('position')->get();

        foreach ($steps as $step) {
            $seats = $step->assignees()->where('active', true)->where('user_id', $user->id)->get();
            if ($seats->isEmpty() && ApprovalGate::hasDelegateResolver()) {
                foreach ($step->assignees()->where('active', true)->whereNull('on_behalf_of_user_id')->get() as $principalSeat) {
                    if (ApprovalGate::delegateOf((int) $principalSeat->user_id, (int) $request->organization_id, (string) $request->permission, $request->program_id) === (int) $user->id
                        && ! ($preventSelf && (int) $principalSeat->user_id === (int) $request->submitted_by)) {
                        $seats = collect([ApprovalStepAssignee::create([
                            'approval_request_step_id' => $step->id, 'approval_request_id' => $request->id, 'user_id' => $user->id,
                            'source' => 'delegate', 'on_behalf_of_user_id' => $principalSeat->user_id, 'active' => true,
                        ])]);
                        break;
                    }
                }
            }
            foreach ($seats as $seat) {
                if ($this->hasDecided($step, $seat->principalId())) {
                    continue;
                }
                $ok = Approvers::eligible($user, $request, $subject);
                if ($ok && $seat->source === 'role' && $seat->via_role_id) {
                    $ok = Approvers::holdsRole($user, (int) $request->organization_id, (int) $seat->via_role_id);
                }

                return [$step, $seat, ! $ok];
            }
        }

        throw new AccessRefused('You are not an approver of this request right now.', 'not_an_approver', 403);
    }

    private function hasDecided(ApprovalRequestStep $step, int $principalId): bool
    {
        return ApprovalDecision::where('approval_request_step_id', $step->id)->where('round', $step->round)
            ->where(fn ($q) => $q->where(fn ($own) => $own->whereNull('on_behalf_of_user_id')->where('user_id', $principalId))->orWhere('on_behalf_of_user_id', $principalId))
            ->exists();
    }

    /** approved | rejected | null (still open) */
    private function evaluate(ApprovalRequestStep $step): ?string
    {
        $principals = $step->assignees()->where('active', true)->get()->map(fn ($s) => $s->principalId())->unique()->values()->all();
        $byPrincipal = [];
        foreach ($step->decisions()->where('round', $step->round)->get() as $decision) {
            $byPrincipal[$decision->principalId()] = $decision->decision;
        }
        $approved = array_keys(array_filter($byPrincipal, fn ($d) => $d === ApprovalDecision::APPROVE));
        $rejects = count(array_filter($byPrincipal, fn ($d) => $d === ApprovalDecision::REJECT));

        switch ($step->rule) {
            case 'all':
                if ($rejects > 0) {
                    return 'rejected';
                }

                return $approved && array_diff($principals, $approved) === [] ? 'approved' : null;
            case 'quorum':
                $quorum = max(1, (int) $step->quorum);
                if (count($approved) >= $quorum) {
                    return 'approved';
                }
                $undecided = count(array_diff($principals, array_keys($byPrincipal)));

                return $rejects > 0 && count($approved) + $undecided < $quorum ? 'rejected' : null;
            default: // one: the first decision decides
                if ($approved) {
                    return 'approved';
                }

                return $rejects > 0 ? 'rejected' : null;
        }
    }

    private function cancelActiveSteps(ApprovalRequest $request): void
    {
        ApprovalRequestStep::where('approval_request_id', $request->id)->whereIn('status', [ApprovalRequestStep::ACTIVE, ApprovalRequestStep::WAITING])
            ->update(['status' => ApprovalRequestStep::CANCELLED, 'updated_at' => now()]);
    }

    /** @return list<int> the people still asked to decide (to tell them when it is withdrawn or void) */
    private function waitingOn(ApprovalRequest $request): array
    {
        return ApprovalStepAssignee::where('approval_request_id', $request->id)->where('active', true)
            ->whereIn('approval_request_step_id', ApprovalRequestStep::where('approval_request_id', $request->id)->where('status', ApprovalRequestStep::ACTIVE)->select('id'))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function checkSignature(User $user, ?string $signature): string
    {
        $typed = preg_replace('/\s+/', ' ', strtolower(trim((string) $signature)));
        $names = array_filter([
            trim(($user->first_name ?? '').' '.($user->last_name ?? '')),
            (string) ($user->display_name ?? ''),
        ]);
        foreach ($names as $name) {
            if ($typed !== '' && $typed === preg_replace('/\s+/', ' ', strtolower(trim($name)))) {
                return Str::limit(trim((string) $signature), 150, '');
            }
        }
        $message = 'Type your full name as it is on your account to sign.';
        throw new AccessRefused($message, 'signature_mismatch', 422, ['errors' => ['signature_name' => [$message]]]);
    }

    /** @return array<string, array{old:mixed, new:mixed}> */
    private function checkEdits(ApprovalRequest $request, ApprovalRequestStep $step, array $edits): array
    {
        if ($edits === []) {
            return [];
        }
        $allowed = $step->editableFields();
        $handlerFields = ApprovalGate::editableFieldsFor((string) $request->permission);
        $diff = [];
        $errors = [];
        foreach ($edits as $field => $value) {
            $field = (string) $field;
            if (! in_array($field, $allowed, true) || ($handlerFields !== null && ! in_array($field, $handlerFields, true))) {
                $errors["edits.{$field}"][] = 'This step does not let you edit this field.';
                continue;
            }
            if (! (is_scalar($value) || $value === null) || strlen((string) $value) > 2000) {
                $errors["edits.{$field}"][] = 'Give a plain value (up to 2000 characters).';
                continue;
            }
            $old = data_get((array) $request->payload, $field);
            if ($old !== $value) {
                $diff[$field] = ['old' => $old, 'new' => $value];
            }
        }
        if ($errors) {
            throw new AccessRefused(reset($errors)[0], 'edit_not_allowed', 422, ['errors' => $errors]);
        }

        return $diff;
    }

    /** @param list<array{0:ApprovalRequestStep, 1:list<int>}> $notices */
    private function sendNotices(ApprovalRequest $request, array $notices): void
    {
        foreach ($notices as [$step, $userIds]) {
            if ($userIds) {
                Notifier::asked($request, $step, $userIds);
            }
        }
    }

    /** The context's plain values for the audit entry (amount, currency...) */
    private function contextChanges(?array $context): array
    {
        $out = [];
        foreach ((array) $context as $key => $value) {
            if (is_scalar($value) && count($out) < 6) {
                $out['context.'.$key] = ['old' => null, 'new' => is_string($value) ? Str::limit($value, 100) : $value];
            }
        }

        return $out;
    }

    private function safely(callable $callback, string $what): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['approvals_handler' => $what]);
        }
    }
}
