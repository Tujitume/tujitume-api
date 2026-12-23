<?php

namespace App\Modules\SecureFiles;

use App\Models\Auth\User;
use App\Modules\Access\AccessRefused;
use App\Modules\SecureFiles\Jobs\ScanStoredFile;
use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\Scanners\Scanner;
use App\Modules\SecureFiles\Support\FileInspector;
use App\Service\Misc\ErrorLogService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Secure files, shared by the program expansion modules (Library, Group messaging). A module authorizes the person,
 * then calls:
 *   SecureFiles::uploadsOn()                       a virus scanner is configured (Q-17: otherwise uploads are refused)
 *   SecureFiles::store($upload, $orgId, 'library', $user, ['types' => ['document'], 'max_kb' => 10240])
 *   SecureFiles::download($file) / ::signedUrl($file, 5, true) / ::delete($file)
 * Uploads are typed from their bytes, wait in quarantine until ScanStoredFile passes them, and are opened only when
 * clean, with safe headers. Refusals throw AccessRefused (code uploads_off, file_type, file_too_large...).
 */
final class SecureFiles
{
    public const TYPES = ['document', 'image', 'video', 'audio', 'spreadsheet', 'presentation', 'archive'];

    /** Shown in the browser when asked (inline), everything else is a download */
    private const INLINE_FAMILIES = ['image/', 'video/', 'audio/'];

    public static function scanner(): Scanner
    {
        return app(Scanner::class);
    }

    /** A virus scanner is configured ('clamd', or 'fake' in tests): uploads may be taken */
    public static function uploadsOn(): bool
    {
        return self::scanner()->ready();
    }

    public static function diskName(): string
    {
        return (string) config('secure_files.disk', 's3') ?: 's3';
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /**
     * Takes an upload for a module of an organization. The caller has already checked the person may upload there.
     *
     * @param array{types?: list<string>, max_kb?: int, field?: string} $rules types: the allowed groups (default all);
     *        max_kb: the size limit (default config secure_files.max_kb); field: the form field errors go under (file)
     *
     * @throws AccessRefused 422 uploads_off | file_type | file_too_large | file_invalid; 503 file_not_saved
     */
    public static function store(UploadedFile $file, int $organizationId, string $module, ?User $uploader, array $rules = []): StoredFile
    {
        $field = (string) ($rules['field'] ?? 'file') ?: 'file';
        if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $module)) {
            throw new \InvalidArgumentException('SecureFiles: module must be a short snake_case key');
        }
        $types = array_values((array) ($rules['types'] ?? self::TYPES));
        if ($types === [] || array_diff($types, self::TYPES)) {
            throw new \InvalidArgumentException('SecureFiles: unknown type group in '.implode(',', $types));
        }

        if (! self::uploadsOn()) {
            self::refuse('File uploads are switched off until virus scanning is set up.', 'uploads_off', 422, $field);
        }
        if (! $file->isValid()) {
            if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                self::refuse('The file is too large.', 'file_too_large', 422, $field);
            }
            self::refuse('The file did not arrive completely. Please try again.', 'file_invalid', 422, $field);
        }

        $maxBytes = max(1, (int) ($rules['max_kb'] ?? config('secure_files.max_kb', 20480))) * 1024;
        $scannerMax = self::scanner()->maxBytes();
        if ($scannerMax !== null) {
            $maxBytes = min($maxBytes, $scannerMax);
        }
        if ((int) $file->getSize() > $maxBytes) {
            $limit = self::readableSize($maxBytes);
            self::refuse("The file is larger than {$limit}.", 'file_too_large', 422, $field, ['max_kb' => intdiv($maxBytes, 1024)]);
        }

        $inspected = FileInspector::inspect($file, $types, $field);

        $uuid = (string) Str::uuid();
        $disk = self::disk();
        $folder = trim((string) config('secure_files.quarantine_prefix', 'secure-files/quarantine'), '/').'/'.$organizationId;
        try {
            $path = $disk->putFileAs($folder, $file, $uuid, ['visibility' => 'private']);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['secure_files' => 'store', 'module' => $module]);
            $path = false;
        }
        if (! is_string($path) || $path === '') {
            self::refuse('The file could not be saved. Please try again.', 'file_not_saved', 503, $field);
        }

        $stored = StoredFile::query()->create([
            'uuid' => $uuid,
            'organization_id' => $organizationId,
            'module' => $module,
            'original_name' => $inspected['name'],
            'mime' => $inspected['mime'],
            'extension' => $inspected['extension'],
            'size' => (int) $file->getSize(),
            'sha256' => (string) hash_file('sha256', (string) $file->getRealPath()),
            'status' => StoredFile::PENDING,
            'uploaded_by' => $uploader?->id,
            'disk' => self::diskName(),
            'path' => $path,
        ]);

        ScanStoredFile::dispatch((int) $stored->id)->afterCommit();

        return $stored->fresh();
    }

    /**
     * The file's bytes, for a person the module already authorized. Only clean files: still waiting 409
     * file_not_ready, infected or failed 423 file_blocked. Attachment unless $inline and an image, video, audio or
     * PDF. Supports single byte ranges (video seeking).
     *
     * @throws AccessRefused 404 not_found | 409 file_not_ready | 423 file_blocked
     */
    public static function download(StoredFile $file, ?string $downloadName = null, bool $inline = false): Response
    {
        if ($file->trashed()) {
            throw new AccessRefused('File not found.', 'not_found', 404);
        }
        if ($file->status === StoredFile::PENDING) {
            throw new AccessRefused('This file is still being checked for viruses. Try again in a moment.', 'file_not_ready', 409);
        }
        if ($file->status !== StoredFile::CLEAN) {
            throw new AccessRefused('This file was blocked by the virus check and cannot be opened.', 'file_blocked', 423);
        }
        $disk = Storage::disk($file->disk);
        try {
            $exists = $disk->exists($file->path);
        } catch (\Throwable) {
            $exists = false;
        }
        if (! $exists) {
            throw new AccessRefused('File not found.', 'not_found', 404);
        }

        $name = FileInspector::downloadName($downloadName ?? $file->original_name, $file->extension);
        $inline = $inline && self::showsInline($file->mime);
        $size = (int) $file->size;
        $headers = [
            'Content-Type' => $file->mime,
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $name, FileInspector::asciiName($name)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'Accept-Ranges' => 'bytes',
        ];
        // Browsers refuse to show a PDF inside a sandboxed document, so an inline PDF (bytes checked to be a PDF) has none
        if (! ($inline && $file->mime === 'application/pdf')) {
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox";
        }

        [$start, $end, $status] = self::range($size);
        if ($status === 416) {
            return new Response('', 416, ['Content-Range' => "bytes */{$size}"] + $headers);
        }
        $length = $end - $start + 1;
        $headers['Content-Length'] = (string) $length;
        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        $path = $file->path;

        return new StreamedResponse(function () use ($disk, $path, $start, $length) {
            $stream = self::openAt($disk, $path, $start, $length);
            if (! is_resource($stream)) {
                return;
            }
            $left = $length;
            while ($left > 0 && ! feof($stream)) {
                $chunk = fread($stream, min(65536, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $left -= strlen($chunk);
            }
            fclose($stream);
        }, $status, $headers);
    }

    /**
     * A temporary signed link to GET /api/v1/secure-files/{uuid} (no sign-in needed: for <img>, <video> and
     * downloads). Call it only after authorizing the person. $minutes is kept between 1 and
     * config secure_files.signed_url_max_minutes.
     */
    public static function signedUrl(StoredFile $file, int $minutes = 5, bool $inline = false): string
    {
        $minutes = max(1, min($minutes, (int) config('secure_files.signed_url_max_minutes', 120)));
        $parameters = ['file' => $file->uuid];
        if ($inline) {
            $parameters['inline'] = 1;
        }

        return URL::temporarySignedRoute('secure-files.show', now()->addMinutes($minutes), $parameters);
    }

    /** Deletes the bytes at once and soft-deletes the row (kept for the audit trail) */
    public static function delete(StoredFile $file): void
    {
        try {
            $disk = Storage::disk($file->disk);
            if ($disk->exists($file->path)) {
                $disk->delete($file->path);
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['secure_files' => 'delete', 'stored_file' => $file->id]);
        }
        $file->delete();
    }

    /** Where a clean file lives: {prefix}/{organization}/{module}/{uuid} */
    public static function finalPath(StoredFile $file): string
    {
        return trim((string) config('secure_files.prefix', 'secure-files/clean'), '/').'/'.$file->organization_id.'/'.$file->module.'/'.$file->uuid;
    }

    public static function showsInline(string $mime): bool
    {
        if ($mime === 'application/pdf') {
            return true;
        }
        foreach (self::INLINE_FAMILIES as $family) {
            if (str_starts_with($mime, $family)) {
                return true;
            }
        }

        return false;
    }

    /** [start, end, status]: 200 the whole file, 206 one asked range, 416 a range outside the file */
    private static function range(int $size): array
    {
        $header = app()->bound('request') ? (string) request()->headers->get('Range', '') : '';
        if ($header === '' || $size <= 0 || ! preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return [0, max(0, $size - 1), 200]; // none, or several ranges: the whole file
        }
        if ($m[1] === '') {
            $suffix = (int) $m[2];
            if ($suffix <= 0) {
                return [0, 0, 416];
            }

            return [max(0, $size - $suffix), $size - 1, 206];
        }
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($start >= $size || $start > $end) {
            return [0, 0, 416];
        }

        return [$start, $end, 206];
    }

    /** @return resource|null a stream positioned at $start (S3: a ranged GET; elsewhere a seek, or skipping bytes) */
    private static function openAt(Filesystem $disk, string $path, int $start, int $length)
    {
        if ($start > 0 && $disk instanceof AwsS3V3Adapter) {
            try {
                $result = $disk->getClient()->getObject([
                    'Bucket' => $disk->getConfig()['bucket'] ?? null,
                    'Key' => $disk->path($path),
                    'Range' => 'bytes='.$start.'-'.($start + $length - 1),
                    '@http' => ['stream' => true],
                ]);
                $body = $result['Body'] ?? null;
                $stream = $body instanceof \Psr\Http\Message\StreamInterface ? $body->detach() : null;
                if (is_resource($stream)) {
                    return $stream;
                }
            } catch (\Throwable) {
                // falls back to reading from the start
            }
        }
        $stream = $disk->readStream($path);
        if (! is_resource($stream) || $start === 0) {
            return is_resource($stream) ? $stream : null;
        }
        $meta = stream_get_meta_data($stream);
        if (! empty($meta['seekable']) && fseek($stream, $start) === 0) {
            return $stream;
        }
        $skip = $start;
        while ($skip > 0 && ! feof($stream)) {
            $piece = fread($stream, min(1048576, $skip));
            if ($piece === false || $piece === '') {
                break;
            }
            $skip -= strlen($piece);
        }

        return $stream;
    }

    private static function readableSize(int $bytes): string
    {
        return $bytes >= 1048576 ? rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.').' MB' : (int) ceil($bytes / 1024).' KB';
    }

    private static function refuse(string $message, string $code, int $status, string $field, array $details = []): never
    {
        throw new AccessRefused($message, $code, $status, ['errors' => [$field => [$message]]] + $details);
    }
}
