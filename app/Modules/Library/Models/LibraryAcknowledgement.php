<?php

namespace App\Modules\Library\Models;

use Illuminate\Database\Eloquent\Model;

class LibraryAcknowledgement extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['acknowledged_at' => 'datetime', 'version' => 'integer'];
}
