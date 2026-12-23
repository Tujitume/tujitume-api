<?php

namespace App\Modules\SecureFiles\Scanners;

/** No scanner configured (Q-17): uploads are refused, and nothing already stored is ever called clean */
final class NoScanner implements Scanner
{
    public function name(): string
    {
        return 'none';
    }

    public function ready(): bool
    {
        return false;
    }

    public function maxBytes(): ?int
    {
        return null;
    }

    public function scan($stream, int $size): ScanResult
    {
        return ScanResult::error('No virus scanner is configured');
    }
}
