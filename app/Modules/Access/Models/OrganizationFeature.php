<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

/** A module switched on for one organization (Q-19). */
class OrganizationFeature extends Model
{
    protected $table = 'organization_features';

    protected $guarded = ['id'];
}
