<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class OrgFlag extends Model
{
    protected $table = 'commercial_org_flags';

    protected $guarded = [];

    protected $casts = ['is_internal' => 'boolean'];
}
