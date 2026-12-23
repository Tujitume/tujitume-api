<?php

namespace App\Modules\SecureFiles\Scanners;

/**
 * Tests and local machines only (ScannerFactory refuses it elsewhere): a file containing the EICAR anti-virus test
 * string is infected, anything else is clean.
 */
final class FakeScanner implements Scanner
{
    /** Built in two parts so this source file itself is never taken for the test virus */
    public static function eicar(): string
    {
        return 'X5O!P%@AP[4\PZX54(P^)7CC)7}$'.'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
    }

    public function name(): string
    {
        return 'fake';
    }

    public function ready(): bool
    {
        return true;
    }

    public function maxBytes(): ?int
    {
        return null;
    }

    public function scan($stream, int $size): ScanResult
    {
        if (! is_resource($stream)) {
            return ScanResult::error('The file could not be read');
        }
        $needle = self::eicar();
        $tail = '';
        while (! feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                return ScanResult::error('The file could not be read');
            }
            // Keep the end of the last chunk, so a string split across two chunks is still found
            if (str_contains($tail.$chunk, $needle)) {
                return ScanResult::infected('Eicar-Test-Signature');
            }
            $tail = substr($tail.$chunk, -strlen($needle));
        }

        return ScanResult::clean();
    }
}
