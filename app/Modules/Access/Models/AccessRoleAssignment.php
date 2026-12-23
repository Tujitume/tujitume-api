<?php

namespace App\Modules\Access\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An extra role a member holds (Q-11), for the whole organization or only for some programs or cohorts. */
class AccessRoleAssignment extends Model
{
    public const SCOPE_TYPES = ['organization', 'programs', 'cohorts'];

    protected $table = 'access_role_assignments';

    protected $guarded = ['id'];

    public function role(): BelongsTo
    {
        return $this->belongsTo(AccessRole::class, 'access_role_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(AccessAssignmentTarget::class, 'assignment_id');
    }

    /** @return list<int> the program or cohort ids of a "programs" or "cohorts" assignment */
    public function targetIds(): array
    {
        $type = $this->scope_type === 'cohorts' ? 'cohort' : 'program';

        return $this->targets->where('target_type', $type)->pluck('target_id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
