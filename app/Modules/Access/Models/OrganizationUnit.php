<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A part of the organization a member belongs to: a department, a division or team, or an office or location. */
class OrganizationUnit extends Model
{
    use SoftDeletes;

    public const KINDS = ['department', 'division', 'office'];

    /** The member profile column for each kind */
    public const PROFILE_COLUMN = ['department' => 'department_id', 'division' => 'division_id', 'office' => 'office_id'];

    protected $table = 'organization_units';

    protected $guarded = ['id'];
}
