<?php

namespace App\Modules\SecureFiles\Scanners;

/** A virus scanner driver (config secure_files.scanner): none, clamd or fake */
interface Scanner
{
    /** The driver's name, as in the config */
    public function name(): string;

    /** Uploads may be taken: the driver can really scan */
    public function ready(): bool;

    /** The largest file the driver can scan, in bytes (null: no limit of its own) */
    public function maxBytes(): ?int;

    /**
     * Scans a stream of $size bytes. Never throws: any problem is ScanResult::error (the file is then never clean).
     *
     * @param resource $stream
     */
    public function scan($stream, int $size): ScanResult;
}
