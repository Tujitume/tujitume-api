<?php

namespace App\Modules\Approvals\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A decision on a step: approve, reject or return, with its comment, signature and field edits. */
class ApprovalDecision extends Model
{
    public const UPDATED_AT = null;

    public const APPROVE = 'approve';
    public const REJECT = 'reject';
    public const RETURN = 'return';

    public const ALL = [self::APPROVE, self::REJECT, self::RETURN];

    protected $table = 'approval_decisions';

    protected $guarded = ['id'];

    protected $casts = [
        'approval_request_id' => 'integer', 'approval_request_step_id' => 'integer', 'round' => 'integer', 'user_id' => 'integer',
        'on_behalf_of_user_id' => 'integer', 'edits' => 'array', 'signed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function principalId(): int
    {
        return (int) ($this->on_behalf_of_user_id ?: $this->user_id);
    }
}
