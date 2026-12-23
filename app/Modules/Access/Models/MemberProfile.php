<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

/** A team member's biography in their organization (Phase 10A); their expertise tags are rows in member_profile_values. */
class MemberProfile extends Model
{
    protected $table = 'member_profiles';

    protected $guarded = ['id'];
}
