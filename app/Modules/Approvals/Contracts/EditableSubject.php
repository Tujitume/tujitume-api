<?php

namespace App\Modules\Approvals\Contracts;

use App\Modules\Approvals\Models\ApprovalRequest;

/**
 * Optional, for handlers whose submitted records approvers may edit. editableFields() lists the payload fields a
 * template step may let its approvers change; applyEdits() is called after each decision that changed some.
 */
interface EditableSubject
{
    /** @return list<string> */
    public function editableFields(): array;

    /** @param array<string, array{old:mixed, new:mixed}> $edits */
    public function applyEdits(ApprovalRequest $request, array $edits): void;
}
