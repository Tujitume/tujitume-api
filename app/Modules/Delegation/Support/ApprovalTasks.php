<?php

namespace App\Modules\Delegation\Support;

use App\Models\Auth\User;
use App\Service\Misc\ErrorLogService;
use Illuminate\Support\Collection;

/**
 * The Approvals module's public seam (App\Modules\Approvals\ApprovalGate), used only when it exists: the delegator's
 * pending approval tasks, moving them on a permanent transfer, and the resolver that lets an active delegate decide
 * them "on behalf of" the delegator.
 */
final class ApprovalTasks
{
    private const GATE = 'App\\Modules\\Approvals\\ApprovalGate';

    public static function available(string $method = 'pendingTasksOf'): bool
    {
        return class_exists(self::GATE) && method_exists(self::GATE, $method);
    }

    /**
     * @return list<array{id:int, title:string, program_id:?int, module:?string, since:?string}> the person's pending tasks,
     *   plain fields only (never the request's payload)
     */
    public static function pendingOf(int $userId, int $organizationId): array
    {
        if (! self::available()) {
            return [];
        }
        try {
            /** @var Collection $tasks */
            $tasks = call_user_func([self::GATE, 'pendingTasksOf'], $userId, $organizationId);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['delegation_approval_tasks' => $userId]);

            return [];
        }

        return collect($tasks)->map(function ($task) {
            $row = $task instanceof \Illuminate\Database\Eloquent\Model ? $task->attributesToArray() : (array) $task;
            $id = (int) ($row['approval_request_id'] ?? $row['request_id'] ?? $row['id'] ?? 0);
            $since = $row['submitted_at'] ?? $row['created_at'] ?? null;

            return [
                'id' => $id,
                'title' => (string) ($row['title'] ?? $row['subject_label'] ?? $row['label'] ?? $row['summary'] ?? ('#'.$id)),
                'program_id' => isset($row['program_id']) && $row['program_id'] !== null ? (int) $row['program_id'] : null,
                'module' => isset($row['module']) ? (string) $row['module'] : (isset($row['permission']) ? explode('.', (string) $row['permission'])[0] : null),
                'since' => $since ? \Illuminate\Support\Carbon::parse($since)->toISOString() : null,
            ];
        })->filter(fn ($t) => $t['id'] > 0)->unique('id')->values()->all();
    }

    /** Move the delegator's tasks (these ids, or all of them) to the recipient; how many moved */
    public static function reassign(int $organizationId, int $fromUserId, int $toUserId, ?array $requestIds, ?User $by): int
    {
        if (! self::available('reassign') || $requestIds === []) {
            return 0;
        }

        return (int) call_user_func([self::GATE, 'reassign'], $organizationId, $fromUserId, $toUserId, $requestIds, $by);
    }

    /** Register who may decide for an approver: fn (int $approverId, int $organizationId, string $permission, ?int $programId): ?int */
    public static function registerResolver(callable $resolver): bool
    {
        if (! self::available('resolveDelegatesWith')) {
            return false;
        }
        call_user_func([self::GATE, 'resolveDelegatesWith'], $resolver);

        return true;
    }
}
