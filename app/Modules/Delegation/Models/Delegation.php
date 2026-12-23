<?php

namespace App\Modules\Delegation\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A delegation: the delegator (from) passes some of their roles, for the organization or some programs or cohorts, and
 * their approval tasks to a colleague (to). Temporary ones work between starts_at and ends_at; permanent ones move
 * the roles and tasks for good when accepted. See docs/program-expansion/PHASE9_DESIGN.md.
 */
class Delegation extends Model
{
    public const TEMPORARY = 'temporary';
    public const PERMANENT = 'permanent';
    public const KINDS = [self::TEMPORARY, self::PERMANENT];

    public const PENDING = 'pending';
    public const ACTIVE = 'active';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';
    public const RECLAIMED = 'reclaimed';
    public const COMPLETED = 'completed';
    public const ENDED = 'ended';
    public const STATUSES = [self::PENDING, self::ACTIVE, self::REJECTED, self::CANCELLED, self::EXPIRED, self::RECLAIMED, self::COMPLETED, self::ENDED];

    /** Still open: waiting for an answer, or accepted and not ended */
    public const OPEN = [self::PENDING, self::ACTIVE];

    public const SCOPE_TYPES = ['organization', 'programs', 'cohorts'];

    protected $table = 'delegations';

    protected $guarded = ['id'];

    protected $casts = [
        'include_approvals' => 'boolean',
        'move_programs' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'decided_at' => 'datetime',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function from(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function roles(): HasMany
    {
        return $this->hasMany(DelegationRole::class, 'delegation_id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(DelegationTarget::class, 'delegation_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(DelegationTask::class, 'delegation_id');
    }

    public function isTemporary(): bool
    {
        return $this->kind === self::TEMPORARY;
    }

    /** @return list<int> the program or cohort ids it covers (by its scope type) */
    public function targetIds(): array
    {
        $type = $this->scope_type === 'cohorts' ? 'cohort' : 'program';

        return $this->targets->where('target_type', $type)->pluck('target_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Working right now: an accepted temporary delegation between its start and its end */
    public function isEffective(): bool
    {
        $now = now();

        return $this->kind === self::TEMPORARY && $this->status === self::ACTIVE
            && $this->starts_at && $this->starts_at->lte($now) && $this->ends_at && $this->ends_at->gt($now);
    }

    /** Accepted temporary delegations working right now */
    public function scopeEffective(Builder $query): Builder
    {
        $now = now();

        return $query->where('kind', self::TEMPORARY)->where('status', self::ACTIVE)
            ->where('starts_at', '<=', $now)->where('ends_at', '>', $now);
    }
}
