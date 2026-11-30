<?php

namespace App\Modules\Commercial\Billing;

use App\Modules\Commercial\Models\NumberSequence;
use Illuminate\Support\Facades\DB;

/**
 * Sequential numbers without gaps per series (e.g. INV-2026, PRP-2026, LEAD-2026). A number is taken inside the
 * caller's transaction under a row lock, so a rolled-back issue gives its number back and two issues never share one.
 * Drafts have no number.
 */
class InvoiceNumbering
{
    public static function next(string $prefix, int $pad = 6, ?int $year = null): string
    {
        $series = $prefix.'-'.($year ?? (int) now()->format('Y'));

        return DB::transaction(function () use ($series, $pad) {
            NumberSequence::query()->insertOrIgnore(['series' => $series, 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $seq = NumberSequence::where('series', $series)->lockForUpdate()->first();
            $n = (int) $seq->last_number + 1;
            $seq->update(['last_number' => $n]);

            return $series.'-'.str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
        });
    }
}
