<?php

namespace Tests\Feature\SecureFiles;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\SecureFiles\Events\FileScanned;
use App\Modules\SecureFiles\Jobs\ScanStoredFile;
use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\SecureFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Opening a file: only clean files (waiting 409, infected or failed 423), with safe headers; an infected upload is
 * deleted from quarantine and audited; signed links work without a session and stop working when changed or
 * expired; deleting removes the bytes.
 */
class DownloadTest extends SecureFilesTestCase
{
    public function test_a_clean_file_downloads_as_an_attachment_with_safe_headers(): void
    {
        $file = $this->store($this->pdf('Ripoti ya Mwaka – 2026.pdf'));
        $response = $this->get(SecureFiles::signedUrl($file));

        $response->assertOk();
        $this->assertSame($this->pdfBytes(), $response->streamedContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame((string) strlen($this->pdfBytes()), $response->headers->get('Content-Length'));
        $this->assertStringStartsWith('attachment; filename=', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString("filename*=utf-8''Ripoti%20ya%20Mwaka%20%E2%80%93%202026.pdf", $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_inline_is_only_for_images_video_audio_and_pdf(): void
    {
        $image = $this->store(UploadedFile::fake()->image('photo.png', 4, 4));
        $response = $this->get(SecureFiles::signedUrl($image, 5, true))->assertOk();
        $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));

        $text = $this->store(UploadedFile::fake()->createWithContent('notes.txt', "Notes\n"));
        $response = $this->get(SecureFiles::signedUrl($text, 5, true))->assertOk();
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));

        // Browsers do not show a PDF in a sandboxed document: inline PDFs (checked to be PDFs) have no sandbox
        $pdf = $this->store($this->pdf());
        $response = $this->get(SecureFiles::signedUrl($pdf, 5, true))->assertOk();
        $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
        $this->assertNull($response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_a_module_download_keeps_the_real_extension_and_serves_byte_ranges(): void
    {
        $file = $this->store($this->pdf());
        $response = SecureFiles::download($file, 'Mpango.html');
        $this->assertMatchesRegularExpression('/filename="?Mpango\.html\.pdf/', $response->headers->get('Content-Disposition'));

        $response = $this->get(SecureFiles::signedUrl($file), ['Range' => 'bytes=0-7']);
        $response->assertStatus(206);
        $this->assertSame('%PDF-1.4', $response->streamedContent());
        $size = strlen($this->pdfBytes());
        $this->assertSame('bytes 0-7/'.$size, $response->headers->get('Content-Range'));
        $this->assertSame('8', $response->headers->get('Content-Length'));

        $response = $this->get(SecureFiles::signedUrl($file), ['Range' => 'bytes=-6']);
        $response->assertStatus(206);
        $this->assertSame("%%EOF\n", $response->streamedContent());

        $this->get(SecureFiles::signedUrl($file), ['Range' => 'bytes='.($size + 10).'-'])->assertStatus(416)
            ->assertHeader('Content-Range', 'bytes */'.$size);
    }

    public function test_a_file_still_waiting_for_its_scan_answers_409(): void
    {
        Queue::fake();
        $file = $this->store($this->pdf());

        $this->getJson(SecureFiles::signedUrl($file))->assertStatus(409)->assertJsonPath('errors.code', 'file_not_ready');
        try {
            SecureFiles::download($file);
            $this->fail('A file waiting for its scan was served');
        } catch (AccessRefused $e) {
            $this->assertSame(['file_not_ready', 409], [$e->reason, $e->status]);
        }
    }

    public function test_an_infected_file_is_deleted_from_quarantine_audited_and_blocked(): void
    {
        Event::fake([FileScanned::class]);
        $this->assertContains('file_infected', AccessAudit::actions());

        $response = $this->upload($this->eicarFile('notes.txt'))->assertCreated()->assertJsonPath('data.status', 'infected');
        $file = StoredFile::query()->where('uuid', $response->json('data.uuid'))->firstOrFail();

        $this->assertSame(StoredFile::INFECTED, $file->status);
        $this->assertSame('FOUND Eicar-Test-Signature', $file->scan_result);
        Storage::disk('s3')->assertMissing($file->path);
        $this->assertSame([], Storage::disk('s3')->allFiles());
        Event::assertDispatched(FileScanned::class, fn (FileScanned $event) => $event->file->id === $file->id && $event->file->status === StoredFile::INFECTED);

        $entry = OrganizationAuditLog::query()->where('action', 'file_infected')->firstOrFail();
        $this->assertSame((int) $this->organization->id, (int) $entry->organization_id);
        $this->assertSame('stored_file', $entry->subject_type);
        $this->assertSame($file->id, (int) $entry->subject_id);
        $this->assertSame('notes.txt', $entry->subject_label);
        $this->assertSame((int) $this->orgUser->id, (int) $entry->actor_user_id);
        $this->assertSame(['old' => 'pending_scan', 'new' => 'infected'], $entry->changes['status']);
        $this->assertSame('Eicar-Test-Signature', $entry->changes['signature']['new']);
        $this->assertStringNotContainsString('EICAR-STANDARD', json_encode($entry->changes));
        $this->assertStringNotContainsString('Meeting notes', json_encode($entry->toArray()));

        $this->getJson(SecureFiles::signedUrl($file))->assertStatus(423)->assertJsonPath('errors.code', 'file_blocked');
    }

    public function test_a_failed_scan_is_blocked_too(): void
    {
        $file = $this->store($this->pdf());
        $file->forceFill(['status' => StoredFile::FAILED])->save();

        $this->getJson(SecureFiles::signedUrl($file))->assertStatus(423)->assertJsonPath('errors.code', 'file_blocked');
    }

    public function test_every_scan_tells_the_modules(): void
    {
        Event::fake([FileScanned::class]);
        $file = $this->store($this->pdf());

        Event::assertDispatchedTimes(FileScanned::class, 1);
        Event::assertDispatched(FileScanned::class, fn (FileScanned $event) => $event->file->id === $file->id && $event->file->status === StoredFile::CLEAN);
    }

    public function test_a_signed_link_works_without_a_session_and_fails_when_changed_or_expired(): void
    {
        $file = $this->store($this->pdf());
        $url = SecureFiles::signedUrl($file, 5);
        $this->assertStringContainsString('/api/v1/secure-files/'.$file->uuid.'?expires=', $url);
        $this->assertStringNotContainsString($file->path, $url);

        $this->get($url)->assertOk();
        $this->getJson($url.'x')->assertStatus(403);
        $this->getJson(str_replace($file->uuid, (string) \Illuminate\Support\Str::uuid(), $url))->assertStatus(403);
        // Asking for inline on an attachment link changes the signed query
        $this->getJson($url.'&inline=1')->assertStatus(403);
        $this->getJson('/api/v1/secure-files/'.$file->uuid)->assertStatus(403);

        $this->travel(6)->minutes();
        $this->getJson($url)->assertStatus(403);
    }

    public function test_signed_links_are_rate_limited_per_address_and_file(): void
    {
        config(['secure_files.downloads_per_minute' => 2]);
        $file = $this->store($this->pdf());
        $other = $this->store($this->pdf('other.pdf'));
        $url = SecureFiles::signedUrl($file);

        $this->get($url)->assertOk();
        $this->get($url)->assertOk();
        $this->get($url)->assertStatus(429);
        // Another file from the same address still opens
        $this->get(SecureFiles::signedUrl($other))->assertOk();
    }

    public function test_a_signed_link_lives_at_most_the_configured_time(): void
    {
        $file = $this->store($this->pdf());
        parse_str((string) parse_url(SecureFiles::signedUrl($file, 100000), PHP_URL_QUERY), $query);
        $this->assertLessThanOrEqual(now()->addMinutes(120)->getTimestamp(), (int) $query['expires']);
        parse_str((string) parse_url(SecureFiles::signedUrl($file, 0), PHP_URL_QUERY), $query);
        $this->assertGreaterThan(now()->getTimestamp(), (int) $query['expires']);
    }

    public function test_deleting_removes_the_bytes_and_keeps_the_row(): void
    {
        $file = $this->store($this->pdf());
        $url = SecureFiles::signedUrl($file);
        $path = $file->path;

        SecureFiles::delete($file);

        Storage::disk('s3')->assertMissing($path);
        $this->assertSoftDeleted('stored_files', ['id' => $file->id]);
        $this->getJson($url)->assertStatus(404)->assertJsonPath('errors.code', 'not_found');
        $this->expectException(AccessRefused::class);
        SecureFiles::download(StoredFile::withTrashed()->findOrFail($file->id));
    }

    public function test_a_clean_file_whose_bytes_are_gone_answers_404(): void
    {
        $file = $this->store($this->pdf());
        Storage::disk('s3')->delete($file->path);

        $this->getJson(SecureFiles::signedUrl($file))->assertStatus(404)->assertJsonPath('errors.code', 'not_found');
    }

    public function test_the_rescan_command_queues_waiting_and_failed_files_again(): void
    {
        Queue::fake();
        $waiting = $this->store($this->pdf('waiting.pdf'));
        $recent = $this->store($this->pdf('recent.pdf'));
        $failed = $this->store($this->pdf('failed.pdf'));
        $failed->forceFill(['status' => StoredFile::FAILED, 'scan_result' => 'clamd: timeout'])->save();
        StoredFile::query()->whereKey($waiting->id)->update(['updated_at' => now()->subMinutes(30)]);
        Queue::fake();

        Artisan::call('secure-files:rescan');
        Queue::assertPushed(ScanStoredFile::class, 1);
        Queue::assertPushed(ScanStoredFile::class, fn (ScanStoredFile $job) => $job->storedFileId === $waiting->id);

        Queue::fake();
        Artisan::call('secure-files:rescan', ['--failed' => true]);
        $this->assertSame(StoredFile::PENDING, $failed->fresh()->status);
        Queue::assertPushed(ScanStoredFile::class, 3);
        Queue::assertPushed(ScanStoredFile::class, fn (ScanStoredFile $job) => $job->storedFileId === $recent->id);

        // Now with a real queue the failed file passes
        (new ScanStoredFile($failed->id))->handle();
        $this->assertSame(StoredFile::CLEAN, $failed->fresh()->status);

        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($event) => (string) $event->command)->implode(' ');
        $this->assertStringContainsString('secure-files:rescan', $scheduled);
    }

    public function test_the_check_command_reports_the_scanner(): void
    {
        $this->artisan('secure-files:check')->expectsOutputToContain('Scanner: fake')
            ->expectsOutputToContain('The EICAR test string was caught')->assertExitCode(0);

        config(['secure_files.scanner' => 'none']);
        $this->artisan('secure-files:check')->expectsOutputToContain('Uploads are OFF')->assertExitCode(1);
    }
}
