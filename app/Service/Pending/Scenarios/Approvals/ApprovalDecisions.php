<?php

namespace App\Service\Pending\Scenarios\Approvals;

use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Service\Pending\Scenario;

/**
 * Approval decisions waiting for this person (program expansion, Phase 2: App\Modules\Approvals). Only while the
 * approvals module is on for their organization; the items come from ApprovalGate::pendingTasksOf.
 */
class ApprovalDecisions extends Scenario
{
    public function key(): string
    {
        return 'approvals.decisions';
    }

    public function userTypes(): ?array
    {
        return [4];
    }

    public function collect(): array
    {
        $organizationId = Features::organizationOf($this->user);
        if (! $organizationId || ! class_exists(\App\Modules\Approvals\ApprovalGate::class) || ! Modules::on('approvals', $organizationId)) {
            return [];
        }
        $tasks = \App\Modules\Approvals\ApprovalGate::pendingTasksOf((int) $this->user->id, $organizationId);
        $items = $tasks->take(self::MAX_ITEMS)->map(fn (array $task) => $this->item(
            'approvals.decision',
            'Approval waiting for you',
            $task['label'].' · '.$task['step']['name'],
            'dashboard.programOrg.approvalRequest::id='.$task['request_id'],
            $task['request_id'].'-'.$task['step_id'],
            $task['due_at'] ? substr($task['due_at'], 0, 10) : null,
            null,
            $task['waiting_since'],
            $task['submitted_by'],
        ))->values()->all();

        return [['group' => 'manage', 'count' => $tasks->count(), 'items' => $items]];
    }
}
