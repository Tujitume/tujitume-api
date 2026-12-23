<?php

namespace App\Modules\Delegation\Models;

use App\Modules\Access\Models\AccessRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One of the delegator's extra roles that goes with a delegation (its name kept as it was at the time). */
class DelegationRole extends Model
{
    protected $table = 'delegation_roles';

    protected $guarded = ['id'];

    public function role(): BelongsTo
    {
        return $this->belongsTo(AccessRole::class, 'access_role_id')->withTrashed();
    }
}
