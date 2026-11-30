<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $table = 'commercial_payments';

    protected $guarded = [];

    protected $casts = ['meta' => 'array', 'received_at' => 'datetime', 'amount_minor' => 'integer', 'amount_kes' => 'integer'];

    public function invoice(): BelongsTo { return $this->belongsTo(Invoice::class, 'invoice_id'); }
}
