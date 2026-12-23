<?php

namespace App\Modules\SecureFiles\Console;

use App\Modules\SecureFiles\Jobs\ScanStoredFile;
use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\SecureFiles;
use Illuminate\Console\Command;

/**
 * Queues the scan again for files still waiting (the queue lost the job, or the scanner was not set up yet), and
 * with --failed for files whose scan failed (clamd was down). Scheduled every 15 minutes; safe to run any time.
 */
class RescanCommand extends Command
{
    protected $signature = 'secure-files:rescan {--failed : also files whose scan failed} {--limit=500}';

    protected $description = 'Queue the virus scan again for secure files still waiting (and, with --failed, failed ones)';

    public function handle(): int
    {
        if (! SecureFiles::uploadsOn()) {
            $this->info('No virus scanner is configured: nothing to do.');

            return self::SUCCESS;
        }

        if ($this->option('failed')) {
            // Only failed files whose quarantined copy is still there can be scanned again
            StoredFile::query()->where('status', StoredFile::FAILED)
                ->where('path', 'like', trim((string) config('secure_files.quarantine_prefix'), '/').'/%')
                ->update(['status' => StoredFile::PENDING, 'scan_result' => null, 'updated_at' => now()]);
        }

        $before = now()->subMinutes((int) config('secure_files.rescan_after_minutes', 15));
        $query = StoredFile::query()->where('status', StoredFile::PENDING);
        if (! $this->option('failed')) {
            $query->where('updated_at', '<', $before);
        }
        $count = 0;
        $query->orderBy('id')->limit(max(1, (int) $this->option('limit')))->pluck('id')->each(function ($id) use (&$count) {
            ScanStoredFile::dispatch((int) $id);
            $count++;
        });
        $this->info("Queued {$count} file(s) for scanning.");

        return self::SUCCESS;
    }
}
