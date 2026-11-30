<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** A recorded, time-limited, approved exception to standard pricing. Immutable once approved. */
class Concession extends Model
{
    protected $table = 'commercial_concessions';

    protected $guarded = [];

    protected $casts = ['commitment' => 'array', 'approved_at' => 'datetime', 'expires_at' => 'date'];

    protected static function booted(): void
    {
        static::updating(function (Concession $c) {
            if ($c->getOriginal('status') === 'approved' && array_diff(array_keys($c->getDirty()), ['status', 'updated_at'])) {
                throw new LogicException('An approved concession is immutable.');
            }
            if ($c->getOriginal('status') === 'approved' && $c->status !== 'expired') {
                throw new LogicException('An approved concession can only expire.');
            }
        });
        static::deleting(function (Concession $c) {
            if ($c->status === 'approved') throw new LogicException('An approved concession cannot be deleted.');
        });
    }
}
