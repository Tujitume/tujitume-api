<?php

namespace App\Modules\Commercial\Models;

use LogicException;

/** Ledgers are append-only (Principle 7): rows can be inserted, never updated or deleted through the model. */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new LogicException(static::class.' is append-only.'));
        static::deleting(fn () => throw new LogicException(static::class.' is append-only.'));
    }
}
