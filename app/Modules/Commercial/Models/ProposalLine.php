<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class ProposalLine extends Model
{
    protected $table = 'commercial_proposal_lines';

    protected $guarded = [];

    protected $casts = ['quantity' => 'decimal:4', 'metadata' => 'array', 'is_recurring' => 'boolean', 'normal_price_minor' => 'integer', 'pilot_price_minor' => 'integer', 'pilot_price_expires_at' => 'date'];
}
