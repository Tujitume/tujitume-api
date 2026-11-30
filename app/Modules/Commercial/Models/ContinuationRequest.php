<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class ContinuationRequest extends Model
{
    protected $table = 'commercial_continuation_requests';

    protected $guarded = [];

    protected $casts = ['requested_at' => 'datetime', 'decided_at' => 'datetime', 'expires_at' => 'datetime', 'approved_up_to_minor' => 'integer', 'payg_used_credits' => 'decimal:4'];
}
