<?php

namespace App\Modules\Surveys\Support;

/** The languages a survey can be written in (English is the base; the app's languages). */
final class SurveyLanguages
{
    public const BASE = 'en';

    /** @return list<string> */
    public static function all(): array
    {
        return ['en', 'sw'];
    }

    public static function pick(?string $wanted, array $offered): string
    {
        $wanted = strtolower(substr(trim((string) $wanted), 0, 5));

        return in_array($wanted, $offered, true) ? $wanted : self::BASE;
    }
}
