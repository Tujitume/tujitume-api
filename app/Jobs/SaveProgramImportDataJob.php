<?php

namespace App\Jobs;

use App\Models\Programs\ProgramImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Assembles parsed workbook JSON from bounded requests and stores it without one oversized POST. */
class SaveProgramImportDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const MAX_BYTES = 64_000_000;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(public int $importId, public string $uploadId, public int $total) {}

    public function handle(): void
    {
        $import = ProgramImport::find($this->importId);
        if (! $import || ! $import->editable()) {
            return;
        }
        $disk = Storage::disk('local');
        $dir = "program-imports/{$import->organization_id}/{$import->id}/data-uploads/{$this->uploadId}";
        $this->status($dir, ['status' => 'processing']);

        $json = '';
        for ($index = 0; $index < $this->total; $index++) {
            $path = $dir.'/'.sprintf('%04d.part', $index);
            if (! $disk->exists($path)) {
                throw new \RuntimeException('One or more import data chunks are missing.');
            }
            $json .= $disk->get($path);
            if (strlen($json) > self::MAX_BYTES) {
                throw new \RuntimeException('This import is too large to save. Split it into smaller files.');
            }
        }
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new \RuntimeException('The import data is invalid.');
        }
        $latest = "program-imports/{$import->organization_id}/{$import->id}/latest-data-upload";
        // Debounced edits can overlap. An older job must never overwrite a newer save that reached the server.
        if ($disk->exists($latest) && trim($disk->get($latest)) !== $this->uploadId) {
            $this->status($dir, ['status' => 'completed', 'superseded' => true]);

            return;
        }
        $import->forceFill(['data' => $data])->save();
        foreach (range(0, $this->total - 1) as $index) {
            $disk->delete($dir.'/'.sprintf('%04d.part', $index));
        }
        $this->status($dir, ['status' => 'completed']);
    }

    public function failed(Throwable $e): void
    {
        $import = ProgramImport::find($this->importId);
        if (! $import) {
            return;
        }
        $dir = "program-imports/{$import->organization_id}/{$import->id}/data-uploads/{$this->uploadId}";
        $this->status($dir, ['status' => 'failed', 'message' => $e instanceof \RuntimeException ? $e->getMessage() : 'The import data could not be saved. Try again.']);
    }

    private function status(string $dir, array $status): void
    {
        Storage::disk('local')->put("{$dir}/status.json", json_encode($status));
    }
}
