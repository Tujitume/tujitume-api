<?php

namespace App\Modules\SecureFiles\Support;

use App\Modules\Access\AccessRefused;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Decides what an upload really is from its bytes (finfo), never from the browser's type or the file name alone:
 * the extension and the sniffed type must agree inside one allowed group (config secure_files.types). Refuses
 * programs and scripts, blocked extensions anywhere in the name ("cv.php.pdf"), office files with macros, and SVG
 * images with scripts, event handlers or embedded documents. Also cleans file names.
 */
final class FileInspector
{
    private const EXECUTABLE_MIMES = '#^(application/(x-(dosexec|msdownload|executable|mach-binary|sharedlib|elf|msdos-program|pie-executable|msi|bat|sh|shellscript|httpd-php|php|perl|python|ruby|java-archive)|vnd\.microsoft\.portable-executable|java-archive|javascript|x-javascript|ecmascript)|text/(x-(php|shellscript|perl|python|ruby|script\.python|msdos-batch)|javascript|ecmascript|html|x-html))$#';

    /** The largest SVG read whole for its checks */
    private const SVG_MAX_BYTES = 5242880;

    /**
     * @param list<string> $groups the module's allowed groups (document, image, video, audio, spreadsheet, presentation, archive)
     * @return array{group: string, mime: string, extension: string, name: string}
     */
    public static function inspect(UploadedFile $file, array $groups, string $field = 'file'): array
    {
        $name = self::cleanName((string) $file->getClientOriginalName());
        $segments = explode('.', strtolower($name));
        $extension = count($segments) > 1 ? (string) array_pop($segments) : '';
        array_shift($segments); // the name itself; what is left are the inner extensions ("cv.php.pdf": php)
        $blocked = array_map('strtolower', (array) config('secure_files.blocked_extensions', []));

        if ($extension === '' || in_array($extension, $blocked, true)) {
            self::refuse($extension === '' ? 'The file needs an extension (for example .pdf).' : 'Programs and scripts cannot be uploaded.', $field);
        }
        foreach ($segments as $inner) {
            if (in_array(trim($inner), $blocked, true)) {
                self::refuse('The file name hides another type of file (".'.trim($inner).'"). Rename it and try again.', $field);
            }
        }

        $path = (string) $file->getRealPath();
        if ($path === '' || ! is_file($path)) {
            self::refuse('The file could not be read. Please try again.', $field);
        }
        if ((int) $file->getSize() <= 0 || filesize($path) === 0) {
            self::refuse('The file is empty.', $field);
        }

        $mime = self::sniff($path);
        if ($mime === '' || preg_match(self::EXECUTABLE_MIMES, $mime) || self::looksExecutable($path)) {
            self::refuse($mime === '' ? 'The type of this file could not be recognized.' : 'Programs and scripts cannot be uploaded.', $field);
        }

        $types = (array) config('secure_files.types', []);
        $group = null;
        foreach ($groups as $candidate) {
            if (isset($types[$candidate][$extension])) {
                $group = $candidate;
                break;
            }
        }
        if ($group === null) {
            $allowed = [];
            foreach ($groups as $candidate) {
                $allowed = array_merge($allowed, array_keys((array) ($types[$candidate] ?? [])));
            }
            self::refuse('Files of type .'.$extension.' are not allowed here. Allowed: '.implode(', ', array_map(fn ($e) => '.'.$e, array_unique($allowed))).'.', $field);
        }

        $mimes = array_map('strtolower', (array) $types[$group][$extension]);
        if (! in_array($mime, $mimes, true)) {
            $container = config('secure_files.containers.'.$extension);
            if ($container && in_array($mime, ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'], true) && self::isContainer($path, (string) $container)) {
                $mime = $mimes[0];
            } else {
                self::refuse('"'.$name.'" was refused: its content is not a .'.$extension.' file.', $field);
            }
        }

        if (config('secure_files.containers.'.$extension) === 'ooxml' && self::zipHasEntry($path, 'vbaProject.bin')) {
            self::refuse('Office files with macros cannot be uploaded.', $field);
        }
        if ($extension === 'svg' && ($problem = self::svgProblem($path))) {
            self::refuse($problem, $field);
        }

        return ['group' => $group, 'mime' => $mime, 'extension' => $extension, 'name' => $name];
    }

    /** The type finfo reads from the bytes, lowercase ('' when unknown) */
    public static function sniff(string $path): string
    {
        try {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        } catch (\Throwable) {
            $mime = false;
        }

        return is_string($mime) ? strtolower(trim($mime)) : '';
    }

    /**
     * A safe display name: no folders, control or direction-changing characters, characters Windows or HTTP
     * headers reject, leading dots or trailing dots and spaces; at most 150 characters with its extension kept.
     */
    public static function cleanName(string $name): string
    {
        $name = str_replace(["\0", '\\'], ['', '/'], $name);
        $name = substr((string) strrchr('/'.$name, '/'), 1);
        if (! preg_match('//u', $name)) {
            $name = (string) preg_replace('/[\x80-\xFF]/', '_', $name); // not UTF-8: keep the ASCII part
        }
        $name = (string) preg_replace('/[\x00-\x1F\x7F]|[\x{0080}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $name);
        $name = (string) preg_replace('/[<>:"\/|?*%;`$]+/', '_', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = (string) preg_replace('/\s*\.\s*/u', '.', $name);
        $name = trim($name, " .-_\t");

        if (Str::length($name) > 150) {
            $dot = strrpos($name, '.');
            $extension = $dot !== false && strlen($name) - $dot <= 11 ? substr($name, $dot) : '';
            $name = rtrim(Str::substr($extension !== '' ? substr($name, 0, $dot) : $name, 0, 150 - strlen($extension)), ' .').$extension;
        }

        return $name !== '' ? $name : 'file';
    }

    /** The name a download is saved as: cleaned, and always ending with the file's real extension */
    public static function downloadName(string $name, string $extension): string
    {
        $name = self::cleanName($name);
        $extension = strtolower($extension);
        if ($extension !== '' && ! str_ends_with(strtolower($name), '.'.$extension)) {
            $name .= '.'.$extension;
        }

        return $name;
    }

    /** An ASCII copy of the name for old browsers (Content-Disposition filename=) */
    public static function asciiName(string $name): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]+/', '_', Str::ascii($name));
        $ascii = trim(str_replace(['"', '\\', '/', '%'], '_', $ascii));

        return $ascii !== '' ? $ascii : 'file';
    }

    /** Executable headers finfo might call something else (PE "MZ" with its PE header, ELF, Mach-O, shebang scripts) */
    private static function looksExecutable(string $path): bool
    {
        $head = (string) @file_get_contents($path, false, null, 0, 1024);
        if (str_starts_with($head, "\x7FELF") || str_starts_with($head, '#!')) {
            return true;
        }
        foreach (["\xFE\xED\xFA\xCE", "\xFE\xED\xFA\xCF", "\xCE\xFA\xED\xFE", "\xCF\xFA\xED\xFE"] as $machO) {
            if (str_starts_with($head, $machO)) {
                return true;
            }
        }
        if (str_starts_with($head, 'MZ') && strlen($head) >= 64) {
            $offset = unpack('V', substr($head, 60, 4))[1] ?? 0;
            $signature = $offset > 0 && $offset < 4096 ? (string) @file_get_contents($path, false, null, $offset, 4) : '';

            return $signature === "PE\0\0";
        }

        return false;
    }

    /** OOXML holds [Content_Types].xml; OpenDocument starts with its uncompressed "mimetype" entry */
    private static function isContainer(string $path, string $kind): bool
    {
        $head = (string) @file_get_contents($path, false, null, 0, 120);
        if (! str_starts_with($head, "PK\x03\x04")) {
            return false;
        }
        if ($kind === 'odf') {
            return substr($head, 30, 8) === 'mimetype' && str_contains(substr($head, 38, 60), 'application/vnd.oasis.opendocument');
        }

        return self::zipHasEntry($path, '[Content_Types].xml');
    }

    /** A zip's entry names are plain text in its local headers and central directory: read the start and the end */
    private static function zipHasEntry(string $path, string $entry): bool
    {
        $size = (int) @filesize($path);
        $head = (string) @file_get_contents($path, false, null, 0, 65536);
        if (str_contains($head, $entry)) {
            return true;
        }
        $tail = $size > 65536 ? (string) @file_get_contents($path, false, null, max(0, $size - 262144)) : '';

        return str_contains($tail, $entry);
    }

    /** Why an SVG is refused, or null: scripts, event handlers, javascript: links, embedded documents, entities */
    private static function svgProblem(string $path): ?string
    {
        if ((int) @filesize($path) > self::SVG_MAX_BYTES) {
            return 'SVG images larger than 5 MB cannot be checked. Save it as PNG instead.';
        }
        $raw = (string) @file_get_contents($path);
        $decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $squashed = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $decoded));
        $lower = strtolower($decoded);

        if (! str_contains($lower, '<svg')) {
            return 'This is not an SVG image.';
        }
        $unsafe = preg_match('/<\s*(script|foreignobject|iframe|embed|object|handler|listener|meta|link|base)\b/i', $decoded)
            || preg_match('/<[^>]*\son[a-z]+\s*=/i', $decoded)
            || preg_match('/<!entity/i', $decoded)
            || preg_match('/<\?xml-stylesheet/i', $decoded)
            || str_contains($squashed, 'javascript:')
            || str_contains($squashed, 'vbscript:')
            || str_contains($squashed, 'data:text/html')
            || str_contains($squashed, 'data:application/')
            || str_contains($squashed, 'data:image/svg');

        return $unsafe ? 'SVG images with scripts or embedded content cannot be uploaded. Save it as PNG instead.' : null;
    }

    private static function refuse(string $message, string $field): never
    {
        throw new AccessRefused($message, 'file_type', 422, ['errors' => [$field => [$message]]]);
    }
}
