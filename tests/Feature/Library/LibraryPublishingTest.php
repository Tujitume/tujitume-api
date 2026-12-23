<?php

namespace Tests\Feature\Library;

use App\Models\Auth\User;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Services\TemplateService;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryEvent;
use App\Modules\Library\Models\LibraryItem;
use Illuminate\Support\Facades\DB;

/** Publishing: checks, dates (scheduled and idempotent), unpublish and archive, approval before publication, analytics. */
class LibraryPublishingTest extends LibraryTestCase
{
    public function test_publishing_needs_content_an_audience_and_sensible_dates(): void
    {
        $this->as($this->orgUser);
        $empty = $this->item(['type' => 'faq', 'body' => ''], null);
        $empty->update(['body' => null]);
        $this->shareWith($empty, LibraryAudience::ORGANIZATION);
        $this->postJson("/api/v1/library/items/{$empty->id}/publish")->assertStatus(422)->assertJsonPath('errors.code', 'no_content');

        $noAudience = $this->item();
        $this->postJson("/api/v1/library/items/{$noAudience->id}/publish")->assertStatus(422)->assertJsonPath('errors.code', 'no_audience');

        $item = $this->item();
        $this->shareWith($item, LibraryAudience::ORGANIZATION);
        $this->postJson("/api/v1/library/items/{$item->id}/publish", ['expires_at' => now()->subHour()->toIso8601String()])
            ->assertStatus(422)->assertJsonPath('errors.code', 'invalid_dates');
        $this->postJson("/api/v1/library/items/{$item->id}/publish")->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.live', true);
        $this->assertSame(['old' => 'draft', 'new' => 'published'], $this->audit('library_published')->changes['status']);
        $this->postJson("/api/v1/library/items/{$item->id}/publish")->assertStatus(422)->assertJsonPath('errors.code', 'already_published');
        // Viewers and Business Coaches cannot publish
        $this->as($this->member('viewer'))->postJson("/api/v1/library/items/{$item->id}/unpublish")->assertForbidden();
    }

    public function test_a_scheduled_item_goes_live_on_its_date_once_and_expires_on_its_date(): void
    {
        $person = $this->participant();
        $item = $this->item(['required_reading' => true]);
        $this->shareWith($item, LibraryAudience::PARTICIPANTS, $this->program->id);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/publish", [
            'publish_at' => now()->addDay()->toIso8601String(), 'expires_at' => now()->addDays(3)->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.live', false);
        $this->assertSame([], $this->myLibraryIds($person));
        $this->assertDatabaseMissing('notifications', ['receiver_id' => $person->id]);

        $this->artisan('library:tick')->assertExitCode(0);
        $this->assertSame('scheduled', $item->fresh()->status);

        $this->travel(25)->hours();
        $this->artisan('library:tick')->assertExitCode(0);
        $this->assertSame('published', $item->fresh()->status);
        $this->assertSame([$item->id], $this->myLibraryIds($person));
        $this->assertSame(1, DB::table('notifications')->where('receiver_id', $person->id)->count());
        $this->artisan('library:tick')->assertExitCode(0);
        $this->assertSame(1, DB::table('notifications')->where('receiver_id', $person->id)->count()); // idempotent
        $this->assertSame(1, \App\Models\Organizations\OrganizationAuditLog::where('action', 'library_published')->whereNull('actor_user_id')->count());

        $this->travel(3)->days();
        // Hidden at once at read time, before the run marks it
        $this->assertSame([], $this->myLibraryIds($person));
        $this->artisan('library:tick')->assertExitCode(0);
        $this->assertSame('expired', $item->fresh()->status);
        $this->assertSame(['old' => 'published', 'new' => 'expired'], $this->audit('library_unpublished')->changes['status']);
    }

    public function test_unpublish_and_archive_take_it_away_and_it_can_come_back(): void
    {
        $person = $this->participant();
        $item = $this->published(LibraryAudience::USER, (int) $person->id);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->assertSame([], $this->myLibraryIds($person));
        $this->assertSame(['old' => 'published', 'new' => 'archived'], $this->audit('library_archived')->changes['status']);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/archive")->assertStatus(422)->assertJsonPath('errors.code', 'already_archived');
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/unpublish")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/unpublish")->assertStatus(422)->assertJsonPath('errors.code', 'not_published');
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/publish")->assertOk();
        $this->assertSame([$item->id], $this->myLibraryIds($person));
    }

    public function test_an_item_waiting_for_approval_cannot_change_but_access_can_always_be_taken_away(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->approvalTemplate($this->member('editor'));
        $item = $this->item();
        $staff = $this->shareWith($item, LibraryAudience::ORGANIZATION);
        $this->shareWith($item, LibraryAudience::COACHES);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/publish")->assertOk()->assertJsonPath('data.status', 'pending_approval');

        $this->patchJson("/api/v1/library/items/{$item->id}", ['title' => 'X'])->assertStatus(422)->assertJsonPath('errors.code', 'pending_approval');
        $this->postJson("/api/v1/library/items/{$item->id}/archive")->assertStatus(422);
        $this->postJson("/api/v1/library/items/{$item->id}/publish")->assertStatus(422);
        $this->postJson("/api/v1/library/items/{$item->id}/versions", ['url' => 'https://example.org/x'])->assertStatus(422);
        $this->postJson("/api/v1/library/items/{$item->id}/audiences", ['audiences' => [['type' => 'trainers']]])->assertStatus(422)->assertJsonPath('errors.code', 'pending_approval');

        // Removing an audience is always allowed: what the approver saw changed, so the approval is void and the item is a draft again
        $this->deleteJson("/api/v1/library/items/{$item->id}/audiences/{$staff->id}")->assertOk();
        $this->assertSame('voided', ApprovalRequest::where('subject_id', $item->id)->value('status'));
        $this->assertSame('draft', $item->fresh()->status);
    }

    public function test_an_item_marked_waiting_without_an_open_request_goes_back_to_draft(): void
    {
        $item = $this->item(['status' => 'pending_approval']);
        $this->as($this->orgUser)->getJson("/api/v1/library/items/{$item->id}")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertSame(['old' => 'pending_approval', 'new' => 'draft'], $this->audit('library_item_updated')->changes['status']);
    }

    private function approvalTemplate(User $approver): ApprovalTemplate
    {
        $this->moduleOn('approvals');

        return app(TemplateService::class)->create($this->orgUser, (int) $this->organization->id, [
            'name' => 'Library review', 'permission' => 'library.publish', 'status' => ApprovalTemplate::ACTIVE,
            'definition' => ['steps' => [['name' => 'Comms review', 'approver_role_ids' => [], 'approver_user_ids' => [$approver->id], 'rule' => 'one']]],
        ]);
    }

    public function test_with_an_approval_template_publishing_waits_for_the_approver(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $approver = $this->member('editor');
        $editor = $this->member('editor');
        $person = $this->participant();
        $this->approvalTemplate($approver);
        $item = $this->item(['created_by' => $editor->id]);
        $this->shareWith($item, LibraryAudience::USER, (int) $person->id);

        $this->as($editor)->postJson("/api/v1/library/items/{$item->id}/publish")->assertOk()
            ->assertJsonPath('data.status', 'pending_approval')->assertJsonPath('message', 'Sent for approval.');
        $request = ApprovalRequest::where('subject_id', $item->id)->firstOrFail();
        $this->assertSame((int) $request->id, (int) $item->fresh()->approval_request_id);
        $this->assertSame([], $this->myLibraryIds($person));

        $this->as($approver)->postJson("/api/v1/approvals/requests/{$request->id}/decide", ['decision' => 'approve'])->assertOk();
        $this->assertSame('published', $item->fresh()->status);
        $this->assertSame($editor->id, (int) $item->fresh()->published_by);
        $this->assertSame([$item->id], $this->myLibraryIds($person));
        $this->assertDatabaseHas('notifications', ['receiver_id' => $person->id, 'link' => 'dashboard.entrepreneur.library']);
    }

    public function test_a_rejected_or_returned_item_goes_back_to_draft_with_the_reason(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $approver = $this->member('editor');
        $editor = $this->member('editor');
        $this->approvalTemplate($approver);
        $item = $this->item(['created_by' => $editor->id]);
        $this->shareWith($item, LibraryAudience::ORGANIZATION);

        $this->as($editor)->postJson("/api/v1/library/items/{$item->id}/publish")->assertOk();
        $request = ApprovalRequest::where('subject_id', $item->id)->firstOrFail();
        $this->as($approver)->postJson("/api/v1/approvals/requests/{$request->id}/decide", ['decision' => 'return', 'comment' => 'Add the 2027 dates'])->assertOk();
        $this->assertSame('draft', $item->fresh()->status);
        $this->assertSame('Add the 2027 dates', $item->fresh()->review_note);
        $this->assertStringContainsString('returned for changes', (string) DB::table('notifications')->where('receiver_id', $editor->id)->where('type', 'library')->latest('id')->value('text'));

        // The submitter edits and sends it again: the same request goes back to the approver
        $this->as($editor)->patchJson("/api/v1/library/items/{$item->id}", ['title' => 'With the 2027 dates'])->assertOk();
        $this->as($this->member('editor'))->postJson("/api/v1/library/items/{$item->id}/publish")->assertStatus(409)->assertJsonPath('errors.code', 'approval_open');
        $this->as($editor)->postJson("/api/v1/library/items/{$item->id}/publish")->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->assertSame(1, ApprovalRequest::where('subject_id', $item->id)->count());

        $this->as($approver)->postJson("/api/v1/approvals/requests/{$request->id}/decide", ['decision' => 'reject', 'comment' => 'Not for this cohort'])->assertOk();
        $this->assertSame('draft', $item->fresh()->status);
        $this->assertSame(['old' => 'pending', 'new' => 'rejected'], $this->audit('library_item_updated')->changes['approval']);
    }

    public function test_analytics_count_views_downloads_and_acknowledgements_per_audience_and_export_them(): void
    {
        $role = $this->customRole(['library.view' => 'organization'], 'Evaluator');
        $evaluator = $this->member('viewer');
        $this->give($evaluator, $role);
        $a = $this->participant();
        $b = $this->participant();
        $b->update(['first_name' => '=cmd', 'last_name' => 'Smith']);
        $item = $this->published(LibraryAudience::PARTICIPANTS, $this->program->id, ['requires_acknowledgement' => true]);
        $this->shareWith($item, LibraryAudience::ROLE, (int) $role->id);

        $this->as($a)->getJson("/api/v1/my/library/{$item->id}")->assertOk();
        $this->as($a)->postJson("/api/v1/my/library/{$item->id}/acknowledge")->assertOk();
        $this->as($evaluator->fresh())->getJson("/api/v1/my/library/{$item->id}")->assertOk();

        $res = $this->as($this->orgUser)->getJson("/api/v1/library/items/{$item->id}/analytics")->assertOk();
        $res->assertJsonPath('data.totals.people', 3)->assertJsonPath('data.totals.views', 2)->assertJsonPath('data.totals.opened', 2)
            ->assertJsonPath('data.totals.acknowledged', 1)->assertJsonPath('data.waiting.count', 2)
            ->assertJsonPath('data.by_match.participants.views', 1)->assertJsonPath('data.by_match.role.views', 1)
            ->assertJsonPath('data.retention_months', 24);
        $participants = collect($res->json('data.by_audience'))->firstWhere('type', 'participants');
        $this->assertSame(['people' => 2, 'opened' => 1, 'acknowledged' => 1], array_intersect_key($participants, array_flip(['people', 'opened', 'acknowledged'])));
        $this->assertCount(30, $res->json('data.daily'));

        $csv = $this->as($this->orgUser)->get("/api/v1/library/items/{$item->id}/analytics/export")->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringContainsString('Name,"Still shared"', $body);
        $this->assertStringContainsString("'=cmd Smith", $body); // never a formula
        $this->assertSame(['old' => null, 'new' => 3], $this->audit('library_exported')->changes['rows']);
        $this->as($this->member('internal_reviewer'))->get("/api/v1/library/items/{$item->id}/analytics/export", ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_views_and_downloads_older_than_the_retention_are_deleted(): void
    {
        $item = $this->published();
        LibraryEvent::create(['organization_id' => $this->organization->id, 'library_item_id' => $item->id, 'user_id' => $this->orgUser->id, 'event' => 'view', 'created_at' => now()->subMonths(25)]);
        LibraryEvent::create(['organization_id' => $this->organization->id, 'library_item_id' => $item->id, 'user_id' => $this->orgUser->id, 'event' => 'view', 'created_at' => now()->subMonths(23)]);
        $this->artisan('library:tick')->assertExitCode(0);
        $this->assertSame(1, LibraryEvent::count());
    }
}
