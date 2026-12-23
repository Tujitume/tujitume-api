<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An extra profile field a role defines (Phase 10A): "Expertise topics" (a list) for Trainers. A custom role's fields
 * belong to its organization; a system role's fields are set by each organization for itself (organization_id).
 */
class AccessRoleProfileField extends Model
{
    public const TYPES = ['text', 'long_text', 'list', 'select'];

    protected $table = 'access_role_profile_fields';

    protected $guarded = ['id'];

    protected $casts = ['required' => 'boolean', 'sort' => 'integer', 'options' => 'array'];
}
