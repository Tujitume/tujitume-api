<?php

namespace App\Modules\Approvals\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person who may decide an active step, and why (a role, by name, escalation, reassignment, a delegate). */
class ApprovalStepAssignee extends Model
{
    public const SOURCES = ['role', 'person', 'escalation', 'fallback', 'reassigned', 'delegate'];

    protected $table = 'approval_step_assignees';

    protected $guarded = ['id'];

    protected $casts = [
        'approval_request_step_id' => 'integer', 'approval_request_id' => 'integer', 'user_id' => 'integer',
        'via_role_id' => 'integer', 'on_behalf_of_user_id' => 'integer', 'reassigned_from_user_id' => 'integer', 'active' => 'boolean',
    ];

    public function step(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequestStep::class, 'approval_request_step_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** The approver whose place this is (a delegate decides for their principal) */
    public function principalId(): int
    {
        return (int) ($this->on_behalf_of_user_id ?: $this->user_id);
    }
}
