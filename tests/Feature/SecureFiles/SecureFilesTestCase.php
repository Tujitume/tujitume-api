<?php

namespace Tests\Feature\SecureFiles;

use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\Scanners\FakeScanner;
use App\Modules\SecureFiles\SecureFiles;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Access\AccessTestCase;

/**
 * Secure files on the access fixture: the private disk faked, the fake scanner on (EICAR = infected), and a test
 * upload route that calls SecureFiles::store as a module would, so refusals are seen as the browser sees them.
 */
abstract class SecureFilesTestCase extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        config(['secure_files.scanner' => 'fake', 'secure_files.disk' => 's3']);

        Route::middleware(['api', 'auth:sanctum'])->post('api/v1/secure-files-test/upload', function (Request $request) {
            $file = SecureFiles::store($request->file('file'), (int) $this->organization->id, 'library', $request->user(), array_filter([
                'types' => $request->input('types'),
                'max_kb' => $request->input('max_kb') ? (int) $request->input('max_kb') : null,
            ]));

            return response()->json(['data' => $file->toPublicArray()], 201);
        });
    }

    protected function upload(UploadedFile $file, array $data = [])
    {
        return $this->as($this->orgUser)->post('api/v1/secure-files-test/upload', ['file' => $file] + $data, ['Accept' => 'application/json']);
    }

    protected function store(UploadedFile $file, array $rules = []): StoredFile
    {
        return SecureFiles::store($file, (int) $this->organization->id, 'library', $this->orgUser, $rules);
    }

    protected function pdfBytes(string $text = 'Budget'): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n"
            ."% {$text}\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    protected function pdf(string $name = 'budget.pdf', string $text = 'Budget'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->pdfBytes($text));
    }

    /** A text file holding the EICAR test string after a line of text (so the machine's own anti-virus leaves it be) */
    protected function eicarFile(string $name = 'notes.txt'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "Meeting notes\n".FakeScanner::eicar()."\n");
    }

    /** A Windows program: "MZ" header pointing at a "PE" header */
    protected function exeBytes(): string
    {
        return 'MZ'.str_repeat("\x90", 58).pack('V', 64).'PE'."\0\0".pack('v', 0x14C).str_repeat("\0", 400);
    }

    /** A zip with stored (uncompressed) entries, built by hand: the server has no zip extension */
    protected function zipBytes(array $entries): string
    {
        $local = '';
        $central = '';
        foreach ($entries as $name => $data) {
            $crc = crc32($data);
            $size = strlen($data);
            $offset = strlen($local);
            $local .= pack('VvvvvvVVVvv', 0x04034B50, 10, 0, 0, 0x6000, 0x5D97, $crc, $size, $size, strlen($name), 0).$name.$data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 0x031E, 10, 0, 0, 0x6000, 0x5D97, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset).$name;
        }

        return $local.$central.pack('VvvvvVVv', 0x06054B50, 0, 0, count($entries), count($entries), strlen($central), strlen($local), 0);
    }

    protected function docxBytes(array $extra = []): string
    {
        return $this->zipBytes([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>',
        ] + $extra);
    }
}
