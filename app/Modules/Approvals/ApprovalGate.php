<?php

namespace App\Modules\Approvals;

use App\Models\Auth\User;
use App\Modules\Approvals\Contracts\ApprovalHandler;
use App\Modules\Approvals\Contracts\EditableSubject;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Services\Engine;
use App\Modules\Approvals\Support\Snapshot;
use App\Service\Misc\ErrorLogService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The approval engine as other modules use it (Library publish approval, Phase 9 delegation, the funding release).
 *
 *   if (ApprovalGate::requires($organizationId, 'library.publish', $programId, ['type' => 'video'])) {
 *       $request = ApprovalGate::submit($user, 'library.publish', $item, ['type' => 'video'], ['note' => '...']);
 *       return 202; // the handler's approved() publishes it after the last approval
 *   }
 *
 * With the module off for the organization, or no active template whose steps apply, requires() is false and the
 * caller does exactly what it did before.
 */
final class ApprovalGate
{
    /** @var array<string, string> permission => handler class */
    private static array $handlers = [];

    /** @var array<string, ApprovalHandler> */
    private static array $instances = [];

    /** @var callable|null fn (int $approverId, int $organizationId, string $permission, ?int $programId): ?int */
    private static $delegateResolver = null;

    public static function requires(int $organizationId, string $permission, ?int $programId = null, array $context = []): bool
    {
        return app(Engine::class)->requires($organizationId, $permission, $programId, $context);
    }

    public static function submit(User $submitter, string $permission, Model $subject, array $context = [], array $payload = []): ApprovalRequest
    {
        return app(Engine::class)->submit($submitter, $permission, $subject, $context, $payload);
    }

    /** Called in the subject module's service provider: who does the action of this permission once approved */
    public static function handler(string $permission, string $handlerClass): void
    {
        if (! is_subclass_of($handlerClass, ApprovalHandler::class)) {
            throw new \InvalidArgumentException($handlerClass.' must implement '.ApprovalHandler::class);
        }
        self::$handlers[$permission] = $handlerClass;
        unset(self::$instances[$permission]);
    }

    public static function handlerFor(string $permission): ?ApprovalHandler
    {
        $class = self::$handlers[$permission] ?? null;

        return $class ? (self::$instances[$permission] ??= app($class)) : null;
    }

    /** @return array<string,string> permission => handler class */
    public static function handlers(): array
    {
        return self::$handlers;
    }

    /** @return list<string>|null the fields approvers of this action may edit (null: no handler says, any field name) */
    public static function editableFieldsFor(string $permission): ?array
    {
        $class = self::$handlers[$permission] ?? null;
        if (! $class) {
            return null;
        }
        $handler = self::handlerFor($permission);

        return $handler instanceof EditableSubject ? array_values($handler->editableFields()) : [];
    }

    /** The open request (pending, or returned for changes) of this record */
    public static function openFor(Model $subject): ?ApprovalRequest
    {
        return app(Engine::class)->openFor($subject);
    }

    /** The decisions waiting for this person in this organization (the Pending drawer, the Approvals inbox) */
    public static function pendingTasksOf(int $userId, int $organizationId): Collection
    {
        return app(Engine::class)->pendingTasksOf($userId, $organizationId);
    }

    /** Moves a person's open decisions to another person (all of them, or only these requests); returns how many moved */
    public static function reassign(int $organizationId, int $fromUserId, int $toUserId, ?array $requestIds = null, ?User $by = null): int
    {
        return app(Engine::class)->reassign($organizationId, $fromUserId, $toUserId, $requestIds, $by);
    }

    /**
     * Phase 9 (delegation) names who decides for an approver who is away:
     * fn (int $approverId, int $organizationId, string $permission, ?int $programId): ?int
     * The delegate may decide; the decision is recorded "on behalf of" the approver.
     */
    public static function resolveDelegatesWith(callable $resolver): void
    {
        self::$delegateResolver = $resolver;
    }

    public static function hasDelegateResolver(): bool
    {
        return self::$delegateResolver !== null;
    }

    public static function delegateOf(int $approverId, int $organizationId, string $permission, ?int $programId): ?int
    {
        if (! self::$delegateResolver) {
            return null;
        }
        try {
            $id = (self::$delegateResolver)($approverId, $organizationId, $permission, $programId);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['approvals_delegate_resolver' => $permission]);

            return null;
        }

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * A module edited a record: an open approval whose material fields changed is void at once (the sweep would find
     * it within 15 minutes otherwise). Returns how many were voided.
     */
    public static function subjectChanged(Model $subject): int
    {
        $count = 0;
        $requests = ApprovalRequest::where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->where(fn ($q) => $q->whereIn('status', ApprovalRequest::OPEN)
                ->orWhere(fn ($a) => $a->where('status', ApprovalRequest::APPROVED)->where(fn ($s) => $s->whereNull('action_status')->orWhere('action_status', ApprovalRequest::ACTION_FAILED))))
            ->get();
        foreach ($requests as $request) {
            $handler = self::handlerFor($request->permission);
            if ($handler && Snapshot::hash($handler->snapshot($subject)) !== $request->snapshot_hash
                && app(Engine::class)->void($request, 'subject_changed')) {
                $count++;
            }
        }

        return $count;
    }

    /** Tests and long-running workers start clean */
    public static function forgetDelegateResolver(): void
    {
        self::$delegateResolver = null;
    }
}
