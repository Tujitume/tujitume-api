<?php

namespace App\Modules\Library\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A folder of the organization's library (a tree by parent_id), optionally inside a program (Anchors place it). */
class LibraryFolder extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = ['organization_id' => 'integer', 'program_id' => 'integer', 'parent_id' => 'integer'];
}
