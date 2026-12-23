<?php

namespace App\Modules\Approvals\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A step of one round of a request, copied from the template version when the round started. */
class ApprovalRequestStep extends Model
{
    public const WAITING = 'waiting';
    public const ACTIVE = 'active';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const RETURNED = 'returned';
    public const SKIPPED = 'skipped';
    public const CANCELLED = 'cancelled';

    protected $table = 'approval_request_steps';

    protected $guarded = ['id'];

    protected $casts = [
        'approval_request_id' => 'integer', 'round' => 'integer', 'position' => 'integer', 'stage' => 'integer', 'quorum' => 'integer',
        'checkpoint' => 'boolean', 'requires_signature' => 'boolean', 'comment_required' => 'boolean', 'can_edit' => 'boolean',
        'definition' => 'array', 'reminders_sent' => 'integer',
        'activated_at' => 'datetime', 'due_at' => 'datetime', 'completed_at' => 'datetime', 'last_reminded_at' => 'datetime',
        'overdue_notified_at' => 'datetime', 'escalated_at' => 'datetime',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }

    public function assignees(): HasMany
    {
        return $this->hasMany(ApprovalStepAssignee::class, 'approval_request_step_id');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(ApprovalDecision::class, 'approval_request_step_id')->orderBy('id');
    }

    /** @return list<string> the fields an approver of this step may edit */
    public function editableFields(): array
    {
        return $this->can_edit ? array_values((array) ($this->definition['editable_fields'] ?? [])) : [];
    }
}
