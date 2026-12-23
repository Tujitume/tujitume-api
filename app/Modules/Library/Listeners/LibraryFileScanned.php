<?php

namespace App\Modules\Library\Listeners;

use App\Modules\Library\Services\LibraryService;
use App\Service\Misc\ErrorLogService;

/** Secure Files finished a scan: a library version waiting for it becomes current, or is blocked. */
class LibraryFileScanned
{
    public function handle($event): void
    {
        $file = $event->file ?? null;
        if (! $file || ($file->module ?? null) !== 'library') {
            return;
        }
        try {
            app(LibraryService::class)->fileScanned($file);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['library_scan' => $file->id ?? null]);
        }
    }
}
