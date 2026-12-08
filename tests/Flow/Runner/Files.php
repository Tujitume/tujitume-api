<?php

namespace Tests\Flow\Runner;

use Illuminate\Http\UploadedFile;
use Tests\Flow\Support\FixtureFiles;

/** Fixture files (tests/Fixtures/ProgramFlow/files) handed to requests as fresh uploaded-file copies. */
final class Files
{
    public function dir(): string
    {
        return base_path('tests/Fixtures/ProgramFlow/files');
    }

    public function path(string $name): string
    {
        $dir = $this->dir();
        if (! is_dir($dir) || ! glob($dir.'/*')) {
            FixtureFiles::generate($dir);
        }
        foreach ([$name, ...glob($dir.'/'.$name.'.*') ?: []] as $candidate) {
            $path = str_contains($candidate, '/') || str_contains($candidate, '\\') ? $candidate : $dir.'/'.$candidate;
            if (is_file($path)) {
                return $path;
            }
        }
        // Generated lazily: a name the generator knows (e.g. pitch_deck_APP-007)
        $made = FixtureFiles::make($dir, $name);
        if ($made && is_file($made)) {
            return $made;
        }
        throw new MissingValue("fixture file '{$name}' not found in tests/Fixtures/ProgramFlow/files");
    }

    public function upload(string $name): UploadedFile
    {
        $source = $this->path($name);
        // A copy per request: the app may move the upload, the fixture must stay
        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'flow-upload-'.bin2hex(random_bytes(4)).'-'.basename($source);
        copy($source, $tmp);
        $mime = match (strtolower(pathinfo($source, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'txt' => 'text/plain',
            'csv' => 'text/csv',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/octet-stream',
        };

        return new UploadedFile($tmp, basename($source), $mime, null, true);
    }
}
