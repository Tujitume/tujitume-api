<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One answer on a member's profile (Phase 10A): an expertise tag (access_role_id null, field_key "expertise") or the
 * value of a role's field. A list field has one row per item, in `sort` order (no JSON queries, D-007).
 */
class MemberProfileValue extends Model
{
    protected $table = 'member_profile_values';

    protected $guarded = ['id'];

    protected $casts = ['sort' => 'integer'];
}
