<?php

namespace Tests\Feature\SecureFiles;

use App\Modules\Access\AccessRefused;
use App\Modules\SecureFiles\Jobs\ScanStoredFile;
use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\Scanners\ClamdScanner;
use App\Modules\SecureFiles\Scanners\NoScanner;
use App\Modules\SecureFiles\Scanners\Scanner;
use App\Modules\SecureFiles\Scanners\ScannerFactory;
use App\Modules\SecureFiles\Scanners\ScanResult;
use App\Modules\SecureFiles\SecureFiles;
use App\Modules\SecureFiles\Support\FileInspector;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Taking an upload: refused while no scanner is configured (Q-17); typed from the real bytes (a renamed program,
 * an SVG with a script, a hidden double extension are refused); size limits; quarantine, then the clean area;
 * clean file names.
 */
class UploadTest extends SecureFilesTestCase
{
    public function test_uploads_are_refused_while_no_scanner_is_configured(): void
    {
        config(['secure_files.scanner' => 'none']);
        $this->assertFalse(SecureFiles::uploadsOn());

        $this->upload($this->pdf())->assertStatus(422)
            ->assertJsonPath('errors.code', 'uploads_off')
            ->assertJsonPath('errors.file.0', 'File uploads are switched off until virus scanning is set up.');
        $this->assertSame(0, StoredFile::query()->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_the_fake_scanner_works_only_in_tests_and_locally_and_clamd_turns_uploads_on(): void
    {
        $this->assertTrue(SecureFiles::uploadsOn());
        $this->assertSame('fake', ScannerFactory::driver());

        $this->app['env'] = 'production';
        $this->assertSame('none', ScannerFactory::driver());
        $this->assertInstanceOf(NoScanner::class, app(Scanner::class));
        $this->assertFalse(SecureFiles::uploadsOn());

        config(['secure_files.scanner' => 'clamd']);
        $this->assertInstanceOf(ClamdScanner::class, app(Scanner::class));
        $this->assertTrue(SecureFiles::uploadsOn());

        config(['secure_files.scanner' => 'something-else']);
        $this->assertSame('none', ScannerFactory::driver());
        $this->app['env'] = 'testing';
    }

    public function test_a_pdf_is_accepted_scanned_and_moved_out_of_quarantine(): void
    {
        $response = $this->upload($this->pdf('Budget 2026.pdf'))->assertCreated();
        $file = StoredFile::query()->firstOrFail();

        $response->assertJsonPath('data.uuid', $file->uuid)
            ->assertJsonPath('data.name', 'Budget 2026.pdf')
            ->assertJsonPath('data.mime', 'application/pdf')
            ->assertJsonPath('data.status', 'clean');
        $this->assertSame(['id', 'uuid', 'name', 'mime', 'size', 'status', 'scanned_at'], array_keys($response->json('data')));
        $this->assertArrayNotHasKey('path', $file->toArray());
        $this->assertArrayNotHasKey('disk', $file->toArray());

        $this->assertSame('library', $file->module);
        $this->assertSame((int) $this->organization->id, $file->organization_id);
        $this->assertSame((int) $this->orgUser->id, $file->uploaded_by);
        $this->assertSame('pdf', $file->extension);
        $this->assertSame(strlen($this->pdfBytes()), $file->size);
        $this->assertSame(hash('sha256', $this->pdfBytes()), $file->sha256);
        $this->assertSame('OK', $file->scan_result);
        $this->assertNotNull($file->scanned_at);
        $this->assertSame("secure-files/clean/{$this->organization->id}/library/{$file->uuid}", $file->path);
        Storage::disk('s3')->assertExists($file->path);
        Storage::disk('s3')->assertMissing("secure-files/quarantine/{$this->organization->id}/{$file->uuid}");
    }

    public function test_a_file_waits_in_quarantine_until_the_queued_scan_runs(): void
    {
        Queue::fake();
        $file = $this->store($this->pdf());

        $this->assertSame(StoredFile::PENDING, $file->status);
        $this->assertSame("secure-files/quarantine/{$this->organization->id}/{$file->uuid}", $file->path);
        Storage::disk('s3')->assertExists($file->path);
        Queue::assertPushed(ScanStoredFile::class, fn (ScanStoredFile $job) => $job->storedFileId === $file->id);

        (new ScanStoredFile($file->id))->handle();
        $this->assertSame(StoredFile::CLEAN, $file->fresh()->status);
        // Run again: nothing changes (idempotent)
        (new ScanStoredFile($file->id))->handle();
        $this->assertSame(StoredFile::CLEAN, $file->fresh()->status);
    }

    public function test_with_no_scanner_at_scan_time_the_file_keeps_waiting(): void
    {
        Queue::fake();
        $file = $this->store($this->pdf());
        config(['secure_files.scanner' => 'none']);

        (new ScanStoredFile($file->id))->handle();
        $this->assertSame(StoredFile::PENDING, $file->fresh()->status);
    }

    public function test_a_program_renamed_to_pdf_is_refused(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('report.pdf', $this->exeBytes()))->assertStatus(422)
            ->assertJsonPath('errors.code', 'file_type')
            ->assertJsonPath('errors.file.0', 'Programs and scripts cannot be uploaded.');
        $this->upload(UploadedFile::fake()->createWithContent('setup.exe', $this->exeBytes()))->assertStatus(422)
            ->assertJsonPath('errors.code', 'file_type');
        $this->assertSame(0, StoredFile::query()->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_scripts_and_html_are_refused_whatever_their_name(): void
    {
        foreach ([
            'notes.txt' => "<?php system(\$_GET['c']);",
            'page.txt' => '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>',
            'run.txt' => "#!/bin/sh\nrm -rf /\n",
            'index.html' => '<html><body>Hello</body></html>',
        ] as $name => $content) {
            $this->upload(UploadedFile::fake()->createWithContent($name, $content))->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
        }
        $this->assertSame(0, StoredFile::query()->count());
    }

    public function test_an_svg_with_a_script_or_event_handler_is_refused_and_a_plain_svg_accepted(): void
    {
        $unsafe = [
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><rect width="5" height="5" onload="alert(1)"/></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="java&#x09;script:alert(1)"><text>x</text></a></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><body xmlns="http://www.w3.org/1999/xhtml">x</body></foreignObject></svg>',
            '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>',
        ];
        foreach ($unsafe as $svg) {
            $this->upload(UploadedFile::fake()->createWithContent('logo.svg', $svg))->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
        }

        $this->upload(UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="#0a7"/></svg>'), ['types' => ['image']])
            ->assertCreated()->assertJsonPath('data.mime', 'image/svg+xml');
    }

    public function test_hidden_double_extensions_are_refused(): void
    {
        foreach (['cv.php.pdf', 'invoice.exe.pdf', 'photo.html.pdf', 'report.pdf.exe', 'report . php . pdf'] as $name) {
            $this->upload($this->pdf($name))->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
        }
        // An ordinary dotted name is fine
        $this->upload($this->pdf('report.v2.final.pdf'))->assertCreated()->assertJsonPath('data.name', 'report.v2.final.pdf');
    }

    public function test_the_extension_and_the_real_type_must_agree_inside_an_allowed_group(): void
    {
        $png = UploadedFile::fake()->image('photo.png', 4, 4);
        // A photo renamed to .pdf
        $this->upload(UploadedFile::fake()->createWithContent('scan.pdf', file_get_contents($png->getRealPath())))
            ->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
        // A real PDF where only images are allowed
        $this->upload($this->pdf(), ['types' => ['image']])->assertStatus(422)->assertJsonPath('errors.code', 'file_type')
            ->assertJsonPath('errors.file.0', fn ($message) => str_contains($message, 'Allowed: .jpg'));
        // No extension at all
        $this->upload($this->pdf('budget'))->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
        // An empty file
        $this->upload(UploadedFile::fake()->createWithContent('empty.txt', ''))->assertStatus(422)->assertJsonPath('errors.code', 'file_type');

        $this->upload(UploadedFile::fake()->image('photo.png', 4, 4), ['types' => ['image']])->assertCreated()->assertJsonPath('data.mime', 'image/png');
        $this->upload(UploadedFile::fake()->createWithContent('list.csv', "name,amount\nAmina,100\n"), ['types' => ['spreadsheet']])->assertCreated();
        $this->upload(UploadedFile::fake()->createWithContent('notes.txt', "Meeting notes\n"), ['types' => ['document']])->assertCreated()
            ->assertJsonPath('data.mime', 'text/plain');
    }

    public function test_office_files_are_checked_as_containers_and_refused_with_macros(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('plan.docx', $this->docxBytes()), ['types' => ['document']])->assertCreated()
            ->assertJsonPath('data.mime', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->upload(UploadedFile::fake()->createWithContent('plan.docx', $this->docxBytes(['word/vbaProject.bin' => 'macro'])), ['types' => ['document']])
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Office files with macros cannot be uploaded.');
        // A zip archive is an archive, not a document
        $zip = $this->zipBytes(['a.txt' => 'hello']);
        $this->upload(UploadedFile::fake()->createWithContent('plan.docx', $zip), ['types' => ['document']])->assertStatus(422);
        $this->upload(UploadedFile::fake()->createWithContent('files.zip', $zip), ['types' => ['archive']])->assertCreated()
            ->assertJsonPath('data.mime', 'application/zip');
    }

    public function test_the_size_limit_is_the_modules_or_the_default_and_never_above_the_scanners(): void
    {
        $big = UploadedFile::fake()->createWithContent('big.pdf', $this->pdfBytes(str_repeat('x', 3000)));
        $this->upload($big, ['max_kb' => 2])->assertStatus(422)
            ->assertJsonPath('errors.code', 'file_too_large')
            ->assertJsonPath('errors.max_kb', 2)
            ->assertJsonPath('errors.file.0', 'The file is larger than 2 KB.');

        config(['secure_files.max_kb' => 1]);
        $this->upload($this->pdf('default.pdf', str_repeat('y', 2000)))->assertStatus(422)->assertJsonPath('errors.code', 'file_too_large');

        // clamd cannot scan past its StreamMaxLength: the module's limit is lowered to it
        config(['secure_files.scanner' => 'clamd', 'secure_files.clamd.max_bytes' => 1024]);
        $this->upload($this->pdf('scanner.pdf', str_repeat('z', 2000)), ['max_kb' => 10240])->assertStatus(422)
            ->assertJsonPath('errors.code', 'file_too_large')->assertJsonPath('errors.max_kb', 1);
        $this->assertSame(0, StoredFile::query()->count());
    }

    public function test_a_broken_upload_is_refused(): void
    {
        $partial = new UploadedFile($this->pdf()->getRealPath(), 'budget.pdf', 'application/pdf', UPLOAD_ERR_PARTIAL, true);
        $tooBig = new UploadedFile($this->pdf()->getRealPath(), 'budget.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);

        try {
            $this->store($partial);
            $this->fail('A partial upload was taken');
        } catch (AccessRefused $e) {
            $this->assertSame(['file_invalid', 422], [$e->reason, $e->status]);
        }
        try {
            $this->store($tooBig);
            $this->fail('An upload over PHP\'s limit was taken');
        } catch (AccessRefused $e) {
            $this->assertSame('file_too_large', $e->reason);
        }
    }

    public function test_a_module_must_name_itself_and_known_type_groups(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store($this->pdf(), ['types' => ['executables']]);
    }

    public function test_file_names_are_cleaned(): void
    {
        $cases = [
            '../../etc/passwd.pdf' => 'passwd.pdf',
            'C:\\Users\\Amina\\report.pdf' => 'report.pdf',
            "  .hidden.pdf" => 'hidden.pdf',
            'a<b>c:"d|e?.pdf' => 'a_b_c_d_e_.pdf',
            'report.pdf. . ' => 'report.pdf',
            "mpango\u{202E}fdp.exe" => 'mpangofdp.exe',
            "line\nbreak\t.pdf" => 'linebreak.pdf',
            'Ripoti ya Mwaka 2026 – Kenya.pdf' => 'Ripoti ya Mwaka 2026 – Kenya.pdf',
            '' => 'file',
        ];
        foreach ($cases as $raw => $clean) {
            $this->assertSame($clean, FileInspector::cleanName((string) $raw), 'Cleaning '.json_encode($raw));
        }
        $long = FileInspector::cleanName(str_repeat('a', 300).'.pdf');
        $this->assertSame(150, strlen($long));
        $this->assertStringEndsWith('.pdf', $long);
        $this->assertSame('budget.pdf', FileInspector::downloadName('budget', 'pdf'));
        $this->assertSame('budget.html.pdf', FileInspector::downloadName('budget.html', 'pdf'));

        $this->upload($this->pdf('../secret/Budget 2026.pdf'))->assertCreated()->assertJsonPath('data.name', 'Budget 2026.pdf');
    }

    public function test_a_scanner_failure_marks_the_file_failed_never_clean(): void
    {
        $this->app->instance(Scanner::class, new class implements Scanner {
            public function name(): string { return 'broken'; }
            public function ready(): bool { return true; }
            public function maxBytes(): ?int { return null; }
            public function scan($stream, int $size): ScanResult { return ScanResult::error('clamd: connection reset'); }
        });

        $file = $this->store($this->pdf());
        $this->assertSame(StoredFile::FAILED, $file->status);
        $this->assertSame('clamd: connection reset', $file->scan_result);
        // The quarantined copy is kept for secure-files:rescan --failed
        Storage::disk('s3')->assertExists("secure-files/quarantine/{$this->organization->id}/{$file->uuid}");
    }
}
