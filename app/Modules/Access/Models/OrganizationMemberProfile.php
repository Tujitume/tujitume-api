<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's place in the organization: department, division or team, office, job title, staff number and manager;
 * and their offboarding. (Their last sign-in is read from the audit log, which records every sign-in.)
 */
class OrganizationMemberProfile extends Model
{
    protected $table = 'organization_member_profiles';

    protected $guarded = ['id'];

    protected $casts = ['offboarded_at' => 'datetime'];

    public function department(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnit::class, 'department_id')->withTrashed();
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnit::class, 'division_id')->withTrashed();
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnit::class, 'office_id')->withTrashed();
    }
}
