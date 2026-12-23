<?php

namespace App\Modules\SecureFiles\Scanners;

/** Builds the configured scanner (config secure_files.scanner), read again on every call so tests can switch it */
final class ScannerFactory
{
    /** The driver in force: none, clamd or fake. "fake" works only in tests and on local machines. */
    public static function driver(): string
    {
        $driver = strtolower(trim((string) config('secure_files.scanner', 'none')));
        if ($driver === 'fake' && ! app()->environment(['testing', 'local'])) {
            return 'none';
        }

        return in_array($driver, ['clamd', 'fake'], true) ? $driver : 'none';
    }

    public static function make(): Scanner
    {
        return match (self::driver()) {
            'clamd' => new ClamdScanner((array) config('secure_files.clamd', [])),
            'fake' => new FakeScanner(),
            default => new NoScanner(),
        };
    }
}
