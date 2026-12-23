<?php

namespace App\Modules\SecureFiles\Scanners;

use Illuminate\Support\Str;

/** A scanner's verdict: clean, infected (with the signature's name) or error (with a short reason) */
final class ScanResult
{
    public const CLEAN = 'clean';
    public const INFECTED = 'infected';
    public const ERROR = 'error';

    private function __construct(public string $verdict, public string $detail)
    {
    }

    public static function clean(string $detail = 'OK'): self
    {
        return new self(self::CLEAN, self::short($detail));
    }

    public static function infected(string $signature): self
    {
        return new self(self::INFECTED, self::short($signature !== '' ? $signature : 'Unknown signature'));
    }

    public static function error(string $reason): self
    {
        return new self(self::ERROR, self::short($reason !== '' ? $reason : 'Scan failed'));
    }

    public function isClean(): bool
    {
        return $this->verdict === self::CLEAN;
    }

    public function isInfected(): bool
    {
        return $this->verdict === self::INFECTED;
    }

    public function isError(): bool
    {
        return $this->verdict === self::ERROR;
    }

    /** One printable line, short enough for scan_result (never file content: only scanner words reach here) */
    private static function short(string $text): string
    {
        $text = trim((string) preg_replace('/[^\x20-\x7E]+/', ' ', $text));

        return Str::limit($text, 180, '');
    }
}
