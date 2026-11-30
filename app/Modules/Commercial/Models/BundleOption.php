<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class BundleOption extends Model
{
    protected $table = 'commercial_bundle_options';

    protected $guarded = [];

    protected $casts = ['credits' => 'decimal:4', 'factor' => 'decimal:4', 'active' => 'boolean', 'price_minor' => 'integer'];
}
