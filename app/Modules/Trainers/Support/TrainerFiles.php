<?php

namespace App\Modules\Trainers\Support;

use App\Models\Auth\User;
use App\Modules\Access\AccessRefused;
use Illuminate\Http\UploadedFile;

/**
 * Files of training materials, deliverables and contracts, through App\Modules\SecureFiles (typed from their bytes,
 * virus scanned, opened only by an authorized controller). While that module is missing or no scanner is configured
 * (Q-17), uploads are refused with `uploads_off`; links keep working.
 */
class TrainerFiles
{
    public const SECURE_FILES = 'App\\Modules\\SecureFiles\\SecureFiles';

    public const STORED_FILE = 'App\\Modules\\SecureFiles\\Models\\StoredFile';

    /** The type groups (config/secure_files.php) each use accepts */
    public const GROUPS = [
        'material' => ['document', 'presentation', 'spreadsheet', 'image', 'video', 'audio'],
        'deliverable' => ['document', 'presentation', 'spreadsheet', 'image', 'archive'],
        'contract' => ['document', 'image'],
    ];

    public function uploadsOn(): bool
    {
        return class_exists(self::SECURE_FILES) && (bool) call_user_func([self::SECURE_FILES, 'uploadsOn']);
    }

    /** @return object the stored file (id, original_name) */
    public function store(UploadedFile $file, int $organizationId, User $by, string $use): object
    {
        if (! $this->uploadsOn()) {
            throw new AccessRefused('File uploads are not available yet. Add a link instead.', 'uploads_off', 422, ['errors' => ['file' => ['File uploads are not available yet. Add a link instead.']]]);
        }

        return call_user_func([self::SECURE_FILES, 'store'], $file, $organizationId, 'trainers', $by, [
            'types' => self::GROUPS[$use] ?? self::GROUPS['material'],
            'max_kb' => (int) config('trainers_module.max_file_kb', 20480),
            'field' => 'file',
        ]);
    }

    /** The organization's stored file, or 404 */
    public function find(int $organizationId, ?int $storedFileId): object
    {
        $file = ($storedFileId && class_exists(self::STORED_FILE))
            ? call_user_func([self::STORED_FILE, 'query'])->where('organization_id', $organizationId)->find($storedFileId)
            : null;
        if (! $file) {
            throw new AccessRefused('Not found.', 'not_found', 404);
        }

        return $file;
    }

    public function download(int $organizationId, ?int $storedFileId, ?string $name)
    {
        $file = $this->find($organizationId, $storedFileId);

        // Only clean files (SecureFiles answers 409 file_not_ready while scanning, 423 file_blocked when infected)
        return call_user_func([self::SECURE_FILES, 'download'], $file, $name, false);
    }
}
