<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class Scope extends Model
{
    protected $table = 'commercial_scopes';

    protected $guarded = [];

    protected $casts = ['inclusions' => 'array', 'exclusions' => 'array', 'third_party_dependencies' => 'array', 'volumes' => 'array', 'custom_development_items' => 'array', 'integrations' => 'array'];
}
