<?php

namespace App\Modules\Calendar\Support;

use App\Models\Programs\Program;
use App\Models\Programs\Rounds\ProgramRound;
use App\Modules\Access\Modules;

/**
 * The round's activity type is shown only while the calendar module is on for the round's organization: with it off,
 * every existing round response stays exactly as before (the column is hidden on every round read).
 */
final class RoundActivity
{
    /** @var array<int,?int> program id => organization id (per request) */
    private static array $organizations = [];

    public static function hideUnlessOn(ProgramRound $round): void
    {
        if (! array_key_exists('activity_type', $round->getAttributes())) {
            return;
        }
        if (! self::visible($round)) {
            $round->makeHidden('activity_type');
        }
    }

    public static function visible(ProgramRound $round): bool
    {
        if (! Modules::platformOn('calendar') || ! $round->program_id) {
            return false;
        }
        $programId = (int) $round->program_id;
        if (! array_key_exists($programId, self::$organizations)) {
            self::$organizations[$programId] = Program::find($programId)?->organizationId();
        }

        return Modules::on('calendar', self::$organizations[$programId]);
    }

    public static function typeOf(ProgramRound $round): string
    {
        return ActivityTypes::forRound($round->getAttributes()['activity_type'] ?? null);
    }

    public static function forget(): void
    {
        self::$organizations = [];
    }
}
