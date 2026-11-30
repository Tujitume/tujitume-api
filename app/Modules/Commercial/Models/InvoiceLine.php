<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceLine extends Model
{
    protected $table = 'commercial_invoice_lines';

    protected $guarded = [];

    protected $casts = ['quantity' => 'decimal:4', 'usage_summary' => 'array', 'unit_price_minor' => 'integer', 'amount_minor' => 'integer'];
}
