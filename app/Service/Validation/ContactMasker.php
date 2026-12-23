<?php

namespace App\Service\Validation;

/**
 * Hides contact details written in a message: email addresses and phone numbers (a run of eight or more digits,
 * spaces, dots, dashes or brackets) become "***". One rule for every place people message each other, so nobody
 * collects others' phone numbers or emails: one-to-one messages and group messages use it.
 */
final class ContactMasker
{
    public const PATTERN = '/(\+?\d[\d().\s-]{7,}\d|[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/';

    public static function mask(string $text): string
    {
        return (string) preg_replace(self::PATTERN, '***', $text);
    }
}
