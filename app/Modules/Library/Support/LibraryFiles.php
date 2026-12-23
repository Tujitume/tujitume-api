<?php

namespace App\Modules\Library\Support;

use App\Models\Auth\User;
use App\Modules\Access\AccessRefused;
use App\Modules\SecureFiles\Models\StoredFile;
use Illuminate\Http\UploadedFile;

/**
 * The library's only door to files: Secure Files (type and size checks, virus scan, quarantine, signed links). The
 * library never touches a disk itself. Without Secure Files (or without a scanner, Q-17) uploads are refused.
 */
final class LibraryFiles
{
    private const FACADE = 'App\\Modules\\SecureFiles\\SecureFiles';

    public static function available(): bool
    {
        return class_exists(self::FACADE);
    }

    public static function uploadsOn(): bool
    {
        return self::available() && (bool) call_user_func([self::FACADE, 'uploadsOn']);
    }

    /** The type and size rules of a content type (config/library_module.php) */
    public static function rulesFor(string $type): ?array
    {
        $group = config('library_module.type_files.'.$type);

        return $group ? (array) config('library_module.files.'.$group) : null;
    }

    /** Stores the upload for the organization (status pending_scan until its scan ends). Throws AccessRefused 422. */
    public static function store(UploadedFile $file, int $organizationId, User $uploader, string $type): StoredFile
    {
        $rules = self::rulesFor($type);
        if ($rules === null) {
            throw new AccessRefused('This type of resource takes no file.', 'file_type', 422, ['errors' => ['file' => ['This type of resource takes no file.']]]);
        }
        if (! self::uploadsOn()) {
            throw new AccessRefused('File uploads are not available yet.', 'uploads_off', 422, ['errors' => ['file' => ['File uploads are not available yet.']]]);
        }

        return call_user_func([self::FACADE, 'store'], $file, $organizationId, 'library', $uploader, $rules);
    }

    public static function find(?int $id): ?StoredFile
    {
        return $id && class_exists(StoredFile::class) ? StoredFile::find($id) : null;
    }

    /** A short-lived signed link to a clean file (inline: shown in the browser, not saved) */
    public static function signedUrl(StoredFile $file, bool $inline): string
    {
        return (string) call_user_func([self::FACADE, 'signedUrl'], $file, (int) config('library_module.link_minutes', 5), $inline);
    }
}
