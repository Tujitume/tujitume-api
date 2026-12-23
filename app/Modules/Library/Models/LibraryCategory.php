<?php

namespace App\Modules\Library\Models;

use Illuminate\Database\Eloquent\Model;

/** One of the organization's library categories (Policies, Finance, Onboarding...). */
class LibraryCategory extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['organization_id' => 'integer'];
}
