<?php

namespace Tests\Feature\Library;

use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\SecureFiles\Events\FileScanned;
use App\Modules\SecureFiles\Models\StoredFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/** Files through Secure Files: scanned uploads, versions that keep the link, view-only and download links. */
class LibraryFilesTest extends LibraryTestCase
{
    private function upload(array $data, ?UploadedFile $file = null)
    {
        return $this->as($this->orgUser)->post('/api/v1/library/items', $data + array_filter(['file' => $file]), ['Accept' => 'application/json']);
    }

    public function test_a_clean_upload_becomes_the_current_version_and_never_exposes_its_path(): void
    {
        $res = $this->upload(['type' => 'policy', 'title' => 'Safeguarding policy', 'allow_download' => 'false'], $this->pdf())->assertStatus(201);
        $res->assertJsonPath('data.version.number', 1)->assertJsonPath('data.version.status', 'ready')
            ->assertJsonPath('data.version.file.name', 'policy.pdf')->assertJsonPath('data.allow_download', false);
        $this->assertStringNotContainsString('secure-files/', $res->getContent());
        $file = StoredFile::first();
        $this->assertSame('library', $file->module);
        $this->assertSame(StoredFile::CLEAN, $file->status);
        $this->assertSame((int) $this->organization->id, (int) $file->organization_id);
    }

    public function test_an_infected_upload_is_blocked_and_the_uploader_told(): void
    {
        $res = $this->upload(['type' => 'document', 'title' => 'Notes'], $this->eicar())->assertStatus(201);
        $res->assertJsonPath('data.version', null);
        $item = LibraryItem::find($res->json('data.id'));
        $this->assertSame('infected', LibraryVersion::where('library_item_id', $item->id)->value('status'));
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->orgUser->id, 'link' => 'dashboard.programOrg.library']);
        $this->shareWith($item, LibraryAudience::ORGANIZATION);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/publish")->assertStatus(422)->assertJsonPath('errors.code', 'no_content');
    }

    public function test_uploads_are_refused_while_no_virus_scanner_is_set_up_but_links_still_work(): void
    {
        config(['secure_files.scanner' => 'none']);
        $this->upload(['type' => 'document', 'title' => 'Doc'], $this->pdf())->assertStatus(422)->assertJsonPath('errors.code', 'uploads_off');
        $this->assertSame(0, LibraryItem::count());
        $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'video', 'title' => 'Intro', 'url' => 'https://youtu.be/abc'])->assertStatus(201);
        $this->as($this->orgUser)->getJson('/api/v1/library/meta')->assertJsonPath('data.uploads_on', false);
    }

    public function test_a_file_of_the_wrong_kind_is_refused(): void
    {
        $this->upload(['type' => 'image', 'title' => 'Logo'], $this->pdf())->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
        $this->upload(['type' => 'link', 'title' => 'Link'], $this->pdf())->assertStatus(422);
        $this->upload(['type' => 'faq', 'title' => 'FAQ'], $this->pdf())->assertStatus(422)->assertJsonPath('errors.code', 'file_type');
    }

    public function test_replacing_the_file_keeps_the_item_and_its_link_and_the_history(): void
    {
        $id = $this->upload(['type' => 'template', 'title' => 'Budget template'], $this->pdf('budget-v1.pdf', 'One'))->assertStatus(201)->json('data.id');
        $this->as($this->orgUser)->post("/api/v1/library/items/{$id}/versions", ['file' => $this->pdf('budget-v2.pdf', 'Two'), 'note' => 'New rates'], ['Accept' => 'application/json'])
            ->assertStatus(201)->assertJsonPath('data.item.id', $id)->assertJsonPath('data.item.version.number', 2)->assertJsonPath('data.item.version.file.name', 'budget-v2.pdf');

        $versions = $this->as($this->orgUser)->getJson("/api/v1/library/items/{$id}/versions")->assertOk()->json('data.items');
        $this->assertSame([2, 1], array_column($versions, 'number'));
        $this->assertSame([true, false], array_column($versions, 'current'));
        $this->assertSame(['old' => 1, 'new' => 2], $this->audit('library_version_added')->changes['version']);

        // The old version still opens for staff, and can be made current again (as version 3)
        $old = collect($versions)->firstWhere('number', 1);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$id}/preview", ['version_id' => $old['id']])->assertOk()->assertJsonPath('data.version', 1);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$id}/versions/{$old['id']}/restore")->assertStatus(201)
            ->assertJsonPath('data.version.number', 3)->assertJsonPath('data.version.restored_from', 1)->assertJsonPath('data.item.version.file.name', 'budget-v1.pdf');
        $this->assertSame(2, StoredFile::count()); // a restore reuses the file
    }

    public function test_a_new_file_waiting_for_its_scan_leaves_the_old_one_serving_until_it_is_clean(): void
    {
        $id = $this->upload(['type' => 'policy', 'title' => 'Policy'], $this->pdf())->json('data.id');
        $item = LibraryItem::find($id);
        $first = $item->current_version_id;
        // A second file still in quarantine (a real queue scans it later)
        $pending = StoredFile::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'module' => 'library', 'original_name' => 'policy-v2.pdf',
            'mime' => 'application/pdf', 'extension' => 'pdf', 'size' => 10, 'sha256' => str_repeat('a', 64), 'status' => StoredFile::PENDING,
            'uploaded_by' => $this->orgUser->id, 'disk' => 's3', 'path' => 'secure-files/quarantine/x',
        ]);
        $version = LibraryVersion::create(['library_item_id' => $id, 'organization_id' => $this->organization->id, 'number' => 2, 'kind' => 'file',
            'stored_file_id' => $pending->id, 'file_name' => 'policy-v2.pdf', 'status' => 'pending_scan', 'created_by' => $this->orgUser->id]);

        $show = $this->as($this->orgUser)->getJson("/api/v1/library/items/{$id}")->assertOk();
        $show->assertJsonPath('data.version.number', 1)->assertJsonPath('data.pending_version.number', 2)->assertJsonPath('data.pending_version.status', 'pending_scan');

        $pending->update(['status' => StoredFile::CLEAN]);
        event(new FileScanned($pending->fresh()));
        $this->assertSame((int) $version->id, (int) $item->fresh()->current_version_id);
        $this->assertNotSame($first, $item->fresh()->current_version_id);
        $this->assertSame('ready', $version->fresh()->status);
        event(new FileScanned($pending->fresh())); // twice: nothing more happens
        $this->assertSame(2, LibraryVersion::where('library_item_id', $id)->count());
    }

    public function test_publishing_waits_for_the_virus_check(): void
    {
        $item = $this->item(['type' => 'document'], null);
        $file = StoredFile::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'module' => 'library', 'original_name' => 'a.pdf',
            'mime' => 'application/pdf', 'extension' => 'pdf', 'size' => 10, 'sha256' => str_repeat('b', 64), 'status' => StoredFile::PENDING,
            'disk' => 's3', 'path' => 'q/a',
        ]);
        LibraryVersion::create(['library_item_id' => $item->id, 'organization_id' => $item->organization_id, 'number' => 1, 'kind' => 'file',
            'stored_file_id' => $file->id, 'status' => 'pending_scan']);
        $this->shareWith($item, LibraryAudience::ORGANIZATION);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/publish")->assertStatus(422)->assertJsonPath('errors.code', 'file_not_ready');
    }

    public function test_participants_view_inline_and_download_only_when_allowed_with_short_signed_links(): void
    {
        $person = $this->participant();
        $id = $this->upload(['type' => 'training', 'title' => 'Bookkeeping basics'], $this->pdf())->json('data.id');
        $item = LibraryItem::find($id);
        $this->shareWith($item, LibraryAudience::PARTICIPANTS, $this->program->id);
        $item->update(['status' => 'published', 'published_at' => now()]);

        $view = $this->as($person)->postJson("/api/v1/my/library/{$id}/open")->assertOk();
        $view->assertJsonPath('data.kind', 'file')->assertJsonPath('data.download', false);
        $this->assertStringContainsString('inline=1', $view->json('data.url'));
        $this->assertStringContainsString('signature=', $view->json('data.url'));
        $this->assertNull($this->audit('library_downloaded'));

        $download = $this->as($person)->postJson("/api/v1/my/library/{$id}/open", ['download' => true])->assertOk();
        $this->assertStringNotContainsString('inline=1', $download->json('data.url'));
        $this->assertSame(['old' => null, 'new' => 'participants'], $this->audit('library_downloaded')->changes['as']);
        // The signed link serves the clean file, without a sign-in
        auth()->forgetGuards();
        $this->get($download->json('data.url'))->assertOk();

        $item->update(['allow_download' => false]);
        $this->as($person)->postJson("/api/v1/my/library/{$id}/open", ['download' => true])->assertForbidden()->assertJsonPath('errors.code', 'view_only');
        $this->as($person)->postJson("/api/v1/my/library/{$id}/open")->assertOk();
        // Staff may still download it (audited as staff)
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$id}/preview", ['download' => true])->assertOk();
        $this->assertSame(['old' => null, 'new' => 'staff'], $this->audit('library_downloaded')->changes['as']);
    }
}
