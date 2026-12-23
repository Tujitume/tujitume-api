<?php

namespace App\Modules\SecureFiles\Events;

use App\Modules\SecureFiles\Models\StoredFile;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A file's virus scan finished: $file->status is clean, infected or failed. Modules listen to it to show the file,
 * or to tell the uploader it was blocked.
 */
class FileScanned
{
    use Dispatchable, SerializesModels;

    public function __construct(public StoredFile $file)
    {
    }
}
