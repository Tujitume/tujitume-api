<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $table = 'commercial_audit_logs';

    protected $guarded = [];

    protected $casts = ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
}
