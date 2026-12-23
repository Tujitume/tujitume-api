<?php

namespace Tests\Feature\Approvals;

use App\Models\Programs\ProgramApplication;
use App\Modules\Approvals\Contracts\ApprovalHandler;
use App\Modules\Approvals\Contracts\EditableSubject;
use App\Modules\Approvals\Models\ApprovalRequest;
use Illuminate\Database\Eloquent\Model;

/** Records the engine's calls; the snapshot is the application's status and requested amount */
class TestApprovalHandler implements ApprovalHandler, EditableSubject
{
    public static array $calls = [];

    public static bool $fail = false;

    public function approved(ApprovalRequest $request): void
    {
        if (self::$fail) {
            throw new \App\Modules\Approvals\ActionFailed('The test action failed.');
        }
        self::$calls[] = ['approved', $request->id, $request->payload];
    }

    public function rejected(ApprovalRequest $request): void
    {
        self::$calls[] = ['rejected', $request->id];
    }

    public function returned(ApprovalRequest $request): void
    {
        self::$calls[] = ['returned', $request->id];
    }

    public function label(Model $subject): string
    {
        return 'Selection of '.($subject->startup_name ?: 'application '.$subject->id);
    }

    public function snapshot(Model $subject): array
    {
        /** @var ProgramApplication $subject */
        return ['status' => $subject->status, 'requested' => (float) $subject->total_amount_requested];
    }

    public function editableFields(): array
    {
        return ['note', 'score'];
    }

    public function applyEdits(ApprovalRequest $request, array $edits): void
    {
        self::$calls[] = ['edits', $request->id, $edits];
    }
}
