<?php

namespace App\Modules\SecureFiles\Jobs;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\SecureFiles\Events\FileScanned;
use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\Scanners\ScanResult;
use App\Modules\SecureFiles\SecureFiles;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Scans one quarantined file. Clean: moved to its final path. Infected: the quarantined copy is deleted, the row
 * stays (status infected) and the organization's audit gets file_infected. Any scanner problem: retried on a real
 * queue, then status failed (the quarantined copy is kept for secure-files:rescan --failed); never clean.
 * Idempotent: a file no longer waiting for its scan is left alone.
 */
class ScanStoredFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public int $storedFileId)
    {
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        $file = StoredFile::query()->find($this->storedFileId);
        if (! $file || $file->status !== StoredFile::PENDING) {
            return;
        }
        $scanner = SecureFiles::scanner();
        if (! $scanner->ready()) {
            return; // no scanner (yet): it stays waiting, secure-files:rescan queues it again later
        }

        $disk = Storage::disk($file->disk);
        $stream = null;
        try {
            $stream = $disk->readStream($file->path);
            $result = is_resource($stream) ? $scanner->scan($stream, (int) $file->size) : ScanResult::error('The file could not be read');
        } catch (\Throwable) {
            $result = ScanResult::error('The file could not be read');
        } finally {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }

        if ($result->isError() && $this->mayRetry()) {
            $this->release($this->backoff()[$this->attempts() - 1] ?? 300);

            return;
        }

        if ($result->isClean()) {
            $this->clean($file, $result);
        } elseif ($result->isInfected()) {
            $this->infected($file, $result);
        } else {
            $this->markFailed($file, $result->detail);
        }
    }

    private function clean(StoredFile $file, ScanResult $result): void
    {
        $disk = Storage::disk($file->disk);
        $final = SecureFiles::finalPath($file);
        try {
            if (! $disk->move($file->path, $final)) {
                throw new \RuntimeException('move failed');
            }
        } catch (\Throwable) {
            $this->markFailed($file, 'The file could not be moved out of quarantine');

            return;
        }
        $this->finish($file, StoredFile::CLEAN, $result->detail, $final);
    }

    private function infected(StoredFile $file, ScanResult $result): void
    {
        try {
            Storage::disk($file->disk)->delete($file->path);
        } catch (\Throwable) {
            // The row still says infected, so the copy is never served; the rescan sweep does not touch it
        }
        if (! $this->finish($file, StoredFile::INFECTED, 'FOUND '.$result->detail, $file->path)) {
            return;
        }
        $uploader = $file->uploaded_by ? User::query()->find($file->uploaded_by) : null;
        AccessAudit::log((int) $file->organization_id, $uploader, 'file_infected', 'stored_file', (int) $file->id, $file->original_name, [
            'status' => ['old' => StoredFile::PENDING, 'new' => StoredFile::INFECTED],
            'signature' => ['old' => null, 'new' => $result->detail],
            'module' => ['old' => null, 'new' => $file->module],
        ]);
        Log::warning('secure_files: infected upload blocked', ['stored_file' => $file->id, 'organization' => $file->organization_id, 'signature' => $result->detail]);
    }

    private function markFailed(StoredFile $file, string $reason): void
    {
        if ($this->finish($file, StoredFile::FAILED, $reason, $file->path)) {
            Log::warning('secure_files: scan failed', ['stored_file' => $file->id, 'reason' => $reason]);
        }
    }

    /** Records the verdict once (only while the file still waits) and tells the modules */
    private function finish(StoredFile $file, string $status, string $detail, string $path): bool
    {
        $updated = StoredFile::query()->whereKey($file->id)->where('status', StoredFile::PENDING)->update([
            'status' => $status,
            'scan_result' => substr($detail, 0, 190),
            'scanned_at' => now(),
            'path' => $path,
            'updated_at' => now(),
        ]);
        if (! $updated) {
            return false;
        }
        event(new FileScanned($file->fresh()));

        return true;
    }

    /** The queue gave up (timeout, crash): the file is blocked, never clean */
    public function failed(?\Throwable $exception = null): void
    {
        $file = StoredFile::query()->find($this->storedFileId);
        if ($file) {
            $this->markFailed($file, 'The scan did not finish');
        }
    }

    /** A real queue retries scanner problems (clamd restarting); the sync queue answers at once */
    private function mayRetry(): bool
    {
        return $this->job !== null && ! $this->job instanceof SyncJob && $this->attempts() < $this->tries;
    }
}
