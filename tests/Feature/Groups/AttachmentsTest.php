<?php

namespace Tests\Feature\Groups;

use App\Modules\Groups\Models\MessageGroupAttachment;
use App\Modules\Groups\Models\MessageGroupSettings;
use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\Scanners\FakeScanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Files in groups through SecureFiles: refused while no scanner is configured (text still works, Q-17); typed and
 * size-checked by the organization's settings; quarantined and scanned; downloaded only when clean and only by live
 * members; infected files blocked, audited and the uploader told.
 */
class AttachmentsTest extends GroupsTestCase
{
    private function pdf(string $name = 'plan.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    private function upload($group, $as, UploadedFile $file)
    {
        return $this->as($as)->post("/api/v1/my/groups/{$group->id}/attachments", ['file' => $file], ['Accept' => 'application/json']);
    }

    public function test_with_no_scanner_uploads_are_refused_and_text_and_links_still_work(): void
    {
        config(['secure_files.scanner' => 'none']);
        $group = $this->group([], [$this->applicantUser->id]);
        $this->upload($group, $this->applicantUser, $this->pdf())->assertStatus(422)->assertJsonPath('errors.code', 'uploads_off');
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}")->assertJsonPath('data.uploads_on', false);
        $this->say($group, $this->applicantUser, ['body' => 'The plan is at https://example.org/plan.pdf'])->assertCreated();
        $this->assertSame(0, StoredFile::count());
    }

    public function test_a_member_shares_a_clean_file_and_members_download_it(): void
    {
        config(['secure_files.scanner' => 'fake', 'secure_files.disk' => 's3']);
        Storage::fake('s3');
        $coach = $this->coach();
        $group = $this->group(['name' => 'Budget'], [$this->applicantUser->id, $coach->id]);

        $upload = $this->upload($group, $this->applicantUser, $this->pdf('Budget 2027.pdf'))->assertCreated()
            ->assertJsonPath('data.kind', 'document')->assertJsonPath('data.name', 'Budget 2027.pdf')->assertJsonPath('data.status', 'clean');
        $attachmentId = $upload->json('data.id');
        $this->assertSame('groups', StoredFile::firstOrFail()->module);
        $this->assertSame(['old' => null, 'new' => 'document'], $this->auditRow('group_attachment_uploaded')->changes['kind']);

        // Not sent yet: only the uploader sees it
        $this->as($coach)->get("/api/v1/my/groups/{$group->id}/attachments/{$attachmentId}")->assertNotFound();
        // Someone else cannot send my file
        $this->say($group, $coach, ['attachment_ids' => [$attachmentId]])->assertNotFound();

        $message = $this->say($group, $this->applicantUser, ['body' => '', 'attachment_ids' => [$attachmentId]])->assertCreated()
            ->assertJsonPath('data.attachments.0.id', $attachmentId)->assertJsonPath('data.attachments.0.status', 'clean');
        $this->assertStringContainsString('/api/v1/secure-files/', (string) $message->json('data.attachments.0.url'));
        // Sent once only
        $this->say($group, $this->applicantUser, ['attachment_ids' => [$attachmentId]])->assertNotFound();

        $download = $this->as($coach)->get("/api/v1/my/groups/{$group->id}/attachments/{$attachmentId}")->assertOk();
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->as($coach)->getJson("/api/v1/my/groups/{$group->id}/files")->assertOk()->assertJsonCount(1, 'data.items');

        // Outsiders and people who left get nothing
        $this->as($this->participant())->get("/api/v1/my/groups/{$group->id}/attachments/{$attachmentId}", ['Accept' => 'application/json'])->assertNotFound();

        // A removed message hides its files
        $this->as($this->applicantUser)->deleteJson("/api/v1/my/groups/{$group->id}/messages/{$message->json('data.id')}")->assertOk();
        $this->as($coach)->get("/api/v1/my/groups/{$group->id}/attachments/{$attachmentId}", ['Accept' => 'application/json'])->assertNotFound();
        $this->as($coach)->getJson("/api/v1/my/groups/{$group->id}/files")->assertJsonCount(0, 'data.items');
    }

    public function test_an_infected_file_is_blocked_audited_and_the_uploader_told(): void
    {
        config(['secure_files.scanner' => 'fake', 'secure_files.disk' => 's3']);
        Storage::fake('s3');
        $group = $this->group(['name' => 'Notes'], [$this->applicantUser->id]);
        $file = UploadedFile::fake()->createWithContent('notes.txt', "Meeting notes\n".FakeScanner::eicar()."\n");

        $id = $this->upload($group, $this->applicantUser, $file)->assertCreated()->assertJsonPath('data.status', 'infected')->json('data.id');
        $this->assertSame(['old' => 'pending_scan', 'new' => 'infected'], $this->auditRow('group_attachment_blocked')->changes['status']);
        $this->assertStringContainsString('was blocked by the virus check', $this->noticesFor($this->applicantUser)->last()->text);

        $this->say($group, $this->applicantUser, ['attachment_ids' => [$id]])->assertStatus(422)->assertJsonPath('errors.code', 'file_blocked');
        $this->as($this->applicantUser)->get("/api/v1/my/groups/{$group->id}/attachments/{$id}", ['Accept' => 'application/json'])->assertStatus(423);
    }

    public function test_the_organizations_types_and_size_limit_apply(): void
    {
        config(['secure_files.scanner' => 'fake', 'secure_files.disk' => 's3']);
        Storage::fake('s3');
        $group = $this->group([], [$this->applicantUser->id]);
        MessageGroupSettings::create(['organization_id' => $this->organization->id, 'allowed_kinds' => 'image', 'max_file_mb' => 1]);

        $this->upload($group, $this->applicantUser, $this->pdf())->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
        $this->assertSame(['old' => null, 'new' => 'file_type'], $this->auditRow('group_attachment_blocked')->changes['reason']);

        MessageGroupSettings::where('organization_id', $this->organization->id)->update(['allowed_kinds' => 'image,document']);
        $big = UploadedFile::fake()->createWithContent('big.pdf', "%PDF-1.4\n".str_repeat('a', 1024 * 1024 + 10));
        $this->upload($group, $this->applicantUser, $big)->assertStatus(422)->assertJsonPath('errors.code', 'file_too_large');

        MessageGroupSettings::where('organization_id', $this->organization->id)->update(['allowed_kinds' => '']);
        $this->upload($group, $this->applicantUser, $this->pdf())->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
        $this->assertSame(0, MessageGroupAttachment::count());
    }

    public function test_uploads_follow_the_posting_rules(): void
    {
        config(['secure_files.scanner' => 'fake', 'secure_files.disk' => 's3']);
        Storage::fake('s3');
        $group = $this->group(['posting' => 'moderators'], [$this->applicantUser->id]);
        $this->upload($group, $this->applicantUser, $this->pdf())->assertForbidden()->assertJsonPath('errors.code', 'announcement_only');
        $this->upload($group, $this->participant(), $this->pdf())->assertNotFound();
    }
    public function test_a_file_waits_while_the_queued_scan_runs_and_the_scan_event_shows_it(): void
    {
        config(['secure_files.scanner' => 'fake', 'secure_files.disk' => 's3']);
        Storage::fake('s3');
        \Illuminate\Support\Facades\Queue::fake();
        $group = $this->group([], [$this->applicantUser->id]);
        $id = $this->upload($group, $this->applicantUser, $this->pdf())->assertCreated()->assertJsonPath('data.status', 'pending_scan')->assertJsonPath('data.url', null)->json('data.id');
        $this->say($group, $this->applicantUser, ['attachment_ids' => [$id]])->assertCreated()->assertJsonPath('data.attachments.0.status', 'pending_scan');
        $this->as($this->applicantUser)->get("/api/v1/my/groups/{$group->id}/attachments/{$id}", ['Accept' => 'application/json'])->assertStatus(409);

        (new \App\Modules\SecureFiles\Jobs\ScanStoredFile((int) MessageGroupAttachment::find($id)->stored_file_id))->handle();
        $this->assertSame('clean', MessageGroupAttachment::find($id)->status);
        $this->as($this->applicantUser)->get("/api/v1/my/groups/{$group->id}/attachments/{$id}")->assertOk();
        // Open conversations are told (ids only) to read the message again and show the file
        $messageId = (int) MessageGroupAttachment::find($id)->message_id;
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Modules\Groups\Events\GroupActivity::class,
            fn ($event) => $event->kind === 'message_edited' && $event->messageId === $messageId && $event->groupId === (int) $group->id);
    }
}
