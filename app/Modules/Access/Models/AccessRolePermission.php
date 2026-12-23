<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

class AccessRolePermission extends Model
{
    protected $table = 'access_role_permissions';

    protected $guarded = ['id'];
}
