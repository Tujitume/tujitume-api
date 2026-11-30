<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerEntry extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $table = 'commercial_credit_ledger';

    protected $guarded = [];

    protected $casts = ['credits' => 'decimal:4', 'balance_after' => 'decimal:4', 'meta' => 'array', 'created_at' => 'datetime'];
}
