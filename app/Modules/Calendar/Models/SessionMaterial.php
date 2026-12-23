<?php

namespace App\Modules\Calendar\Models;

use Illuminate\Database\Eloquent\Model;

/** Pre-reading (before) or a recording / post-session material (after): a link, or a Library item reference. */
class SessionMaterial extends Model
{
    public const PHASES = ['before', 'after'];
    public const KINDS = ['link', 'recording', 'library_item'];

    protected $table = 'calendar_session_materials';

    protected $guarded = ['id'];
}
