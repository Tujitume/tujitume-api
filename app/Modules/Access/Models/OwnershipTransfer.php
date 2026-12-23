<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

/** Moving an organization to a new owner (Q-13): code confirmed by the owner, then accepted by the new owner. */
class OwnershipTransfer extends Model
{
    public const AWAITING_CODE = 'awaiting_code';
    public const AWAITING_ACCEPTANCE = 'awaiting_acceptance';
    public const ACCEPTED = 'accepted';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';

    public const OPEN = [self::AWAITING_CODE, self::AWAITING_ACCEPTANCE];

    protected $table = 'organization_ownership_transfers';

    protected $guarded = ['id'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'code_expires_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'expires_at' => 'datetime',
        'decided_at' => 'datetime',
        'moved' => 'array',
    ];

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true) && ! ($this->expires_at && $this->expires_at->isPast());
    }
}
