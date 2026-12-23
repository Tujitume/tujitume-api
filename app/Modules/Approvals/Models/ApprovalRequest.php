<?php

namespace App\Modules\Approvals\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One thing waiting for approval (a funding release, a library item...): the subject, its context (amount, currency),
 * the payload the action needs, the snapshot of its material fields, the steps of each round and every decision.
 */
class ApprovalRequest extends Model
{
    public const PENDING = 'pending';
    public const RETURNED = 'returned';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    public const VOIDED = 'voided';

    /** Still open: waiting for approvers, or for the submitter's changes */
    public const OPEN = [self::PENDING, self::RETURNED];

    public const ACTION_RUNNING = 'running';
    public const ACTION_DONE = 'done';
    public const ACTION_FAILED = 'failed';

    protected $table = 'approval_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'organization_id' => 'integer', 'program_id' => 'integer', 'subject_id' => 'integer', 'submitted_by' => 'integer',
        'approval_template_id' => 'integer', 'approval_template_version_id' => 'integer', 'round' => 'integer',
        'context' => 'array', 'payload' => 'array', 'snapshot' => 'array', 'bypassed' => 'boolean', 'action_attempts' => 'integer',
        'submitted_at' => 'datetime', 'decided_at' => 'datetime', 'action_started_at' => 'datetime', 'action_ran_at' => 'datetime',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(ApprovalTemplate::class, 'approval_template_id')->withTrashed();
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(ApprovalTemplateVersion::class, 'approval_template_version_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalRequestStep::class, 'approval_request_id')->orderBy('round')->orderBy('position');
    }

    /** The steps of the current round */
    public function currentSteps(): HasMany
    {
        return $this->hasMany(ApprovalRequestStep::class, 'approval_request_id')->where('round', $this->round)->orderBy('position');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(ApprovalDecision::class, 'approval_request_id')->orderBy('id');
    }

    public function assignees(): HasMany
    {
        return $this->hasMany(ApprovalStepAssignee::class, 'approval_request_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The subject record (the funding adapter's milestone, a library item...), or null when it no longer exists */
    public function subject(): ?Model
    {
        $class = \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($this->subject_type) ?? $this->subject_type;
        if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return $class::query()->find($this->subject_id);
    }
}
