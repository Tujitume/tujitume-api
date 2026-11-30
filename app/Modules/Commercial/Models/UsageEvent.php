<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

/** One metered AI / OCR action with its cost, classification and charge. Append-only. INTERNAL (never serialized to customers). */
class UsageEvent extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $table = 'commercial_usage_events';

    protected $guarded = [];

    protected $casts = [
        'units' => 'decimal:4', 'credits_charged' => 'decimal:4', 'payg_credits' => 'decimal:4', 'cost_components' => 'array', 'meta' => 'array', 'occurred_at' => 'datetime', 'created_at' => 'datetime',
        'cost_estimated' => 'boolean', 'free_tier' => 'boolean', 'shadow' => 'boolean',
        'direct_cost_micros' => 'integer', 'loaded_cost_micros' => 'integer', 'payg_amount_minor' => 'integer',
    ];
}
