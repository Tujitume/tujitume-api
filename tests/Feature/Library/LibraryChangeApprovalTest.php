<?php

namespace Tests\Feature\Library;

use App\Models\Auth\User;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Services\TemplateService;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryChange;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\Library\Services\ChangeService;
use App\Modules\SecureFiles\Events\FileScanned;
use App\Modules\SecureFiles\Models\StoredFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * D-081: a change to a published item's material content (a new file or link, its title or FAQ text, a new audience)
 * waits for approval while an approval template covers library.publish; the live content keeps being served until it
 * is approved. Rejected, returned or withdrawn, the live content stays. Without a template it goes live at once.
 */
class LibraryChangeApprovalTest extends LibraryTestCase
{
    private User $approver;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->approver = $this->member('editor');
        $this->editor = $this->member('editor');
    }

    private function template(): ApprovalTemplate
    {
        $this->moduleOn('approvals');

        return app(TemplateService::class)->create($this->orgUser, (int) $this->organization->id, [
            'name' => 'Library review', 'permission' => 'library.publish', 'status' => ApprovalTemplate::ACTIVE,
            'definition' => ['steps' => [['name' => 'Comms review', 'approver_role_ids' => [], 'approver_user_ids' => [$this->approver->id], 'rule' => 'one']]],
        ]);
    }

    private function request(): ApprovalRequest
    {
        return ApprovalRequest::where('subject_type', (new LibraryChange())->getMorphClass())->latest('id')->firstOrFail();
    }

    private function decide(string $decision, ?string $comment = null): void
    {
        $this->as($this->approver)->postJson('/api/v1/approvals/requests/'.$this->request()->id.'/decide', array_filter(['decision' => $decision, 'comment' => $comment]))->assertOk();
    }

    private function opened(User $person, LibraryItem $item): array
    {
        return $this->as($person)->postJson("/api/v1/my/library/{$item->id}/open")->assertOk()->json('data');
    }

    public function test_a_new_version_waits_for_approval_while_the_live_one_keeps_being_served(): void
    {
        $this->template();
        $person = $this->participant();
        $item = $this->published(LibraryAudience::USER, (int) $person->id, ['created_by' => $this->editor->id]);

        $res = $this->as($this->editor)->postJson("/api/v1/library/items/{$item->id}/versions", ['url' => 'https://example.org/guide-v2', 'note' => '2027 rates'])
            ->assertStatus(201)->assertJsonPath('message', 'Sent for approval. The current version stays live until it is approved.');
        $res->assertJsonPath('data.version.status', 'pending_approval')->assertJsonPath('data.item.version.number', 1)
            ->assertJsonPath('data.item.pending_change.kind', 'version')->assertJsonPath('data.item.pending_change.version.number', 2);
        $this->assertSame(['old' => null, 'new' => 'pending'], $this->audit('library_change_submitted')->changes['approval']);
        $this->assertSame(['old' => null, 'new' => 'https://example.org/guide-v2'], $this->audit('library_change_submitted')->changes['url']);

        // Not served: the audience still gets version 1; staff can open the waiting one to review it
        $this->assertSame('https://example.org/guide', $this->opened($person, $item)['url']);
        $this->as($person)->getJson("/api/v1/my/library/{$item->id}")->assertOk()->assertJsonPath('data.version', 1);
        $this->as($this->approver)->postJson("/api/v1/library/items/{$item->id}/preview", ['version_id' => $res->json('data.version.id')])
            ->assertOk()->assertJsonPath('data.url', 'https://example.org/guide-v2');

        // One change waits at a time; other fields still save at once
        $this->as($this->editor)->patchJson("/api/v1/library/items/{$item->id}", ['title' => 'Other'])->assertStatus(422)->assertJsonPath('errors.code', 'change_pending');
        $this->as($this->editor)->postJson("/api/v1/library/items/{$item->id}/versions", ['url' => 'https://example.org/v3'])->assertStatus(422)->assertJsonPath('errors.code', 'change_pending');
        $this->as($this->editor)->patchJson("/api/v1/library/items/{$item->id}", ['description' => 'Updated rates'])->assertOk()->assertJsonPath('message', 'Saved.');

        // Approved: it becomes current, the audience gets it
        $this->decide('approve');
        $this->assertSame((int) $res->json('data.version.id'), (int) $item->fresh()->current_version_id);
        $this->assertSame('ready', LibraryVersion::find($res->json('data.version.id'))->status);
        $this->assertSame('https://example.org/guide-v2', $this->opened($person, $item)['url']);
        $decided = $this->audit('library_change_decided');
        $this->assertSame(['old' => 'pending', 'new' => 'approved'], $decided->changes['approval']);
        $this->assertSame((int) $this->approver->id, (int) $decided->actor_user_id);
        $this->assertSame((int) $res->json('data.version.id'), $decided->changes['current_version_id']['new']);
        $this->as($this->editor)->getJson("/api/v1/library/items/{$item->id}")->assertOk()->assertJsonPath('data.pending_change', null);
        $this->assertSame('approved', LibraryChange::first()->status);
    }

    public function test_a_rejected_change_keeps_the_live_text_and_a_returned_one_keeps_the_live_version(): void
    {
        $this->template();
        $person = $this->participant();
        $faq = $this->published(LibraryAudience::USER, (int) $person->id, ['type' => 'faq', 'body' => 'The answer.', 'created_by' => $this->editor->id]);

        $this->as($this->editor)->patchJson("/api/v1/library/items/{$faq->id}", ['body' => 'A new answer', 'title' => 'New question', 'description' => 'Now'])->assertOk()
            ->assertJsonPath('message', 'Saved. The new title or text goes live once it is approved.')
            ->assertJsonPath('data.description', 'Now')->assertJsonPath('data.body', 'The answer.')
            ->assertJsonPath('data.pending_change.kind', 'content')->assertJsonPath('data.pending_change.title', 'New question')
            ->assertJsonPath('data.pending_change.body', 'A new answer');
        $this->assertSame('The answer.', $this->opened($person, $faq)['body']);
        $submitted = $this->audit('library_change_submitted');
        $this->assertSame(['old' => '(text)', 'new' => '(text changed)'], $submitted->changes['body']); // the text itself is never in the audit
        $this->assertStringNotContainsString('A new answer', json_encode($submitted->changes));

        $this->decide('reject', 'Not approved wording');
        $this->assertSame('The answer.', $faq->fresh()->body);
        $this->assertNotSame('New question', $faq->fresh()->title);
        $this->assertSame('rejected', LibraryChange::first()->status);
        $this->assertSame(['old' => 'pending', 'new' => 'rejected'], $this->audit('library_change_decided')->changes['approval']);
        $this->assertStringContainsString('Your change was rejected', (string) DB::table('notifications')->where('receiver_id', $this->editor->id)->where('type', 'library')->latest('id')->value('text'));

        // Returned: the live version stays, the new one is marked returned, and the request does not stay open
        $link = $this->published(LibraryAudience::USER, (int) $person->id, ['created_by' => $this->editor->id]);
        $new = $this->as($this->editor)->postJson("/api/v1/library/items/{$link->id}/versions", ['url' => 'https://example.org/draft'])->assertStatus(201)->json('data.version.id');
        $this->decide('return', 'Use the final link');
        $this->assertSame('returned', LibraryVersion::find($new)->status);
        $this->assertSame('https://example.org/guide', $this->opened($person, $link)['url']);
        $this->assertSame('cancelled', $this->request()->fresh()->status);
        $this->assertSame('Use the final link', LibraryChange::latest('id')->first()->review_note);
        // A new change can be made at once
        $this->as($this->editor)->postJson("/api/v1/library/items/{$link->id}/versions", ['url' => 'https://example.org/final'])->assertStatus(201)
            ->assertJsonPath('data.version.status', 'pending_approval');
    }

    public function test_without_a_template_changes_go_live_at_once(): void
    {
        $person = $this->participant();
        $item = $this->published(LibraryAudience::USER, (int) $person->id);
        $this->as($this->editor)->patchJson("/api/v1/library/items/{$item->id}", ['title' => 'Renamed'])->assertOk()->assertJsonPath('message', 'Saved.')
            ->assertJsonPath('data.title', 'Renamed')->assertJsonPath('data.pending_change', null);
        $this->as($this->editor)->postJson("/api/v1/library/items/{$item->id}/versions", ['url' => 'https://example.org/v2'])->assertStatus(201)
            ->assertJsonPath('message', 'New version added.')->assertJsonPath('data.item.version.number', 2);
        $this->assertSame('https://example.org/v2', $this->opened($person, $item)['url']);
        $this->assertSame(0, LibraryChange::count());

        // With a template, a draft still changes at once: it is checked when it is published
        $this->template();
        $draft = $this->item(['created_by' => $this->editor->id]);
        $this->as($this->editor)->patchJson("/api/v1/library/items/{$draft->id}", ['title' => 'Draft renamed'])->assertOk()->assertJsonPath('data.title', 'Draft renamed');
        $this->assertSame(0, LibraryChange::count());
    }

    public function test_new_audiences_and_access_given_back_wait_but_taking_access_away_does_not(): void
    {
        $this->template();
        $first = $this->participant();
        $second = $this->participant();
        $item = $this->published(LibraryAudience::USER, (int) $first->id, ['created_by' => $this->editor->id]);

        $this->as($this->editor)->postJson("/api/v1/library/items/{$item->id}/audiences", ['audiences' => [['type' => 'user', 'target_id' => $second->id]]])
            ->assertStatus(202)->assertJsonPath('data.pending_change.kind', 'audiences');
        $this->assertSame([], $this->myLibraryIds($second));
        $this->decide('approve');
        $this->assertSame([$item->id], $this->myLibraryIds($second));
        $this->assertDatabaseHas('notifications', ['receiver_id' => $second->id, 'link' => 'dashboard.entrepreneur.library']);
        $this->assertSame((int) $this->editor->id, (int) LibraryAudience::where('library_item_id', $item->id)->where('target_id', $second->id)->value('created_by'));

        // Taking access away never waits (D-080)
        $program = $this->published(LibraryAudience::PARTICIPANTS, (int) $this->program->id, ['created_by' => $this->editor->id]);
        $this->assertSame([$item->id, $program->id], $this->myLibraryIds($second));
        $this->as($this->editor)->postJson("/api/v1/library/items/{$program->id}/revoke", ['user_id' => $second->id])->assertOk();
        $this->assertSame([$item->id], $this->myLibraryIds($second));

        // Giving it back widens the audience: it waits for approval
        $exclude = LibraryAudience::where('library_item_id', $program->id)->where('effect', 'exclude')->firstOrFail();
        $this->as($this->editor)->deleteJson("/api/v1/library/items/{$program->id}/audiences/{$exclude->id}")->assertStatus(202)
            ->assertJsonPath('data.pending_change.restore.0', app(\App\Modules\Library\Services\ShareService::class)->personName((int) $second->id));
        $this->assertSame([$item->id], $this->myLibraryIds($second));
        $this->decide('approve');
        $this->assertSame([$item->id, $program->id], $this->myLibraryIds($second));
        $this->assertNotNull($this->audit('library_change_decided')->changes['restored'] ?? null);
    }

    public function test_the_maker_can_withdraw_a_waiting_change_and_a_change_withdrawn_elsewhere_is_settled(): void
    {
        $this->template();
        $item = $this->published(LibraryAudience::ORGANIZATION, null, ['created_by' => $this->editor->id]);
        $version = $this->as($this->editor)->postJson("/api/v1/library/items/{$item->id}/versions", ['url' => 'https://example.org/v2'])->assertStatus(201)->json('data.version.id');

        $this->as($this->member('editor'))->deleteJson("/api/v1/library/items/{$item->id}/change")->assertForbidden()->assertJsonPath('errors.code', 'not_submitter');
        $this->as($this->editor)->deleteJson("/api/v1/library/items/{$item->id}/change")->assertOk()->assertJsonPath('data.pending_change', null);
        $this->assertSame('cancelled', LibraryVersion::find($version)->status);
        $this->assertSame('cancelled', $this->request()->fresh()->status);
        $this->assertSame(['old' => 'pending', 'new' => 'cancelled'], $this->audit('library_change_decided')->changes['approval']);
        $this->as($this->editor)->deleteJson("/api/v1/library/items/{$item->id}/change")->assertNotFound();

        // Withdrawn in the Approvals module: the item shows no waiting change and takes a new one
        $this->as($this->editor)->patchJson("/api/v1/library/items/{$item->id}", ['title' => 'Renamed'])->assertOk();
        app(\App\Modules\Approvals\Services\Engine::class)->cancel($this->editor, $this->request());
        $this->as($this->editor)->getJson("/api/v1/library/items/{$item->id}")->assertOk()->assertJsonPath('data.pending_change', null);
        $this->assertSame('cancelled', LibraryChange::latest('id')->first()->status);
        $this->as($this->editor)->patchJson("/api/v1/library/items/{$item->id}", ['title' => 'Renamed again'])->assertOk()
            ->assertJsonPath('data.pending_change.title', 'Renamed again');
    }

    public function test_a_new_file_is_scanned_before_it_waits_and_an_infected_one_cancels_its_change(): void
    {
        $this->template();
        $item = $this->published(LibraryAudience::ORGANIZATION, null, ['type' => 'document', 'created_by' => $this->editor->id]);
        $first = (int) $item->current_version_id;
        [$clean, $cleanVersion] = $this->waitingFile($item, 2);

        $clean->update(['status' => StoredFile::CLEAN]);
        event(new FileScanned($clean->fresh()));
        $this->assertSame('pending_approval', $cleanVersion->fresh()->status);
        $this->assertSame($first, (int) $item->fresh()->current_version_id); // clean, but not approved yet
        $this->decide('approve');
        $this->assertSame((int) $cleanVersion->id, (int) $item->fresh()->current_version_id);

        [$bad, $badVersion] = $this->waitingFile($item->fresh(), 3);
        $bad->update(['status' => StoredFile::INFECTED]);
        event(new FileScanned($bad->fresh()));
        $this->assertSame('infected', $badVersion->fresh()->status);
        $this->assertSame('cancelled', LibraryChange::where('library_version_id', $badVersion->id)->value('status'));
        $this->assertSame('cancelled', $this->request()->fresh()->status);
        $this->assertSame((int) $cleanVersion->id, (int) $item->fresh()->current_version_id);

        // A file the scan blocks at once is never sent for approval
        $res = $this->as($this->editor)->post("/api/v1/library/items/{$item->id}/versions", ['file' => $this->eicar('notes.pdf')], ['Accept' => 'application/json']);
        $this->assertContains($res->status(), [201, 422], (string) $res->getContent());
        $this->assertSame(2, LibraryChange::count());
    }

    /** @return array{0: StoredFile, 1: LibraryVersion} a file version still in its scan, submitted as a change */
    private function waitingFile(LibraryItem $item, int $number): array
    {
        $file = StoredFile::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'module' => 'library', 'original_name' => "v{$number}.pdf",
            'mime' => 'application/pdf', 'extension' => 'pdf', 'size' => 10, 'sha256' => str_repeat((string) $number, 64), 'status' => StoredFile::PENDING,
            'uploaded_by' => $this->editor->id, 'disk' => 's3', 'path' => 'secure-files/quarantine/'.$number,
        ]);
        $version = LibraryVersion::create(['library_item_id' => $item->id, 'organization_id' => $item->organization_id, 'number' => $number, 'kind' => 'file',
            'stored_file_id' => $file->id, 'file_name' => "v{$number}.pdf", 'status' => 'pending_scan', 'created_by' => $this->editor->id]);
        DB::transaction(fn () => app(ChangeService::class)->submit($this->editor, $item, 'version', [], $version, []));

        return [$file, $version];
    }
}
