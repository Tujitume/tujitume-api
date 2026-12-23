<?php

namespace App\Modules\Library\Models;

use Illuminate\Database\Eloquent\Model;

/** A view or a download (analytics; kept 24 months, Q-06). Downloads are also in the audit log. */
class LibraryEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];
}
