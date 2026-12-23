<?php

namespace App\Modules\Approvals\Contracts;

use App\Modules\Approvals\Models\ApprovalRequest;
use Illuminate\Database\Eloquent\Model;

/**
 * What a module tells the approval engine about one kind of action (registered with ApprovalGate::handler() in the
 * module's service provider). approved() does the action; it runs once, after the last approval, and may throw to say
 * the action failed (the request keeps its approvals and the submitter can retry).
 */
interface ApprovalHandler
{
    /** Do the action (it was approved) */
    public function approved(ApprovalRequest $request): void;

    public function rejected(ApprovalRequest $request): void;

    /** Sent back to the submitter for changes */
    public function returned(ApprovalRequest $request): void;

    /** A short name of the subject for lists and notices ("Milestone 2 of Duka Hub: KES 750,000") */
    public function label(Model $subject): string;

    /** The material fields: when they change, the approval is void and must be submitted again */
    public function snapshot(Model $subject): array;
}
