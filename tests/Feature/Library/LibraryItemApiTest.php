<?php

namespace Tests\Feature\Library;

use App\Modules\Library\Models\LibraryCategory;
use App\Modules\Library\Models\LibraryFolder;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;

/** The staff Library manager: switches, permissions, tenant isolation, items, folders, categories, audit. */
class LibraryItemApiTest extends LibraryTestCase
{
    public function test_guests_are_refused(): void
    {
        $this->getJson('/api/v1/library/items')->assertStatus(401);
        $this->getJson('/api/v1/my/library')->assertStatus(401);
    }

    public function test_every_route_is_not_found_while_the_module_or_the_engine_is_off(): void
    {
        $this->moduleOff('library');
        $this->as($this->orgUser)->getJson('/api/v1/library/items')->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->as($this->orgUser)->getJson('/api/v1/my/library')->assertNotFound();

        $this->moduleOn('library');
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/library/items')->assertNotFound();
        $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'X'])->assertNotFound();
    }

    public function test_the_module_switched_on_for_another_organization_only_stays_off_here(): void
    {
        [$owner, $organization] = $this->otherOrganization();
        $this->moduleOff('library');
        config(['program_modules.modules.library' => true]);
        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'library', false, null);
        \App\Modules\Access\Modules::switch((int) $organization->id, 'library', true, null);

        $this->as($this->orgUser)->getJson('/api/v1/library/items')->assertNotFound();
        $this->as($owner)->getJson('/api/v1/library/items')->assertOk();
    }

    public function test_the_owner_creates_a_faq_with_tags_and_it_is_audited(): void
    {
        $res = $this->as($this->orgUser)->postJson('/api/v1/library/items', [
            'type' => 'faq', 'title' => 'How do I claim a milestone?', 'body' => 'Upload the receipts, then press Submit.',
            'tags' => ['Milestones', 'milestones', ' Funding '], 'required_reading' => true,
        ])->assertStatus(201);

        $res->assertJsonPath('data.status', 'draft')->assertJsonPath('data.type', 'faq')
            ->assertJsonPath('data.tags', ['funding', 'milestones'])->assertJsonPath('data.required_reading', true);
        $audit = $this->audit('library_item_created');
        $this->assertSame(['old' => null, 'new' => 'faq'], $audit->changes['type']);
        $this->assertSame((int) $res->json('data.id'), (int) $audit->subject_id);
        $this->assertSame('library_item', $audit->subject_type);
    }

    public function test_a_link_needs_a_real_url_and_a_document_cannot_take_one(): void
    {
        $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'link', 'title' => 'Bad', 'url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'document', 'title' => 'Doc', 'url' => 'https://example.org/a.pdf'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'invalid');
        $res = $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'link', 'title' => 'KRA portal', 'url' => 'https://itax.kra.go.ke'])->assertStatus(201);
        $res->assertJsonPath('data.version.kind', 'url')->assertJsonPath('data.version.url', 'https://itax.kra.go.ke')->assertJsonPath('data.version.number', 1);
        $this->assertNotNull($this->audit('library_version_added'));
    }

    public function test_validation_and_dates(): void
    {
        $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'poster', 'title' => 'X'])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'faq'])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->as($this->orgUser)->postJson('/api/v1/library/items', [
            'type' => 'faq', 'title' => 'X', 'publish_at' => now()->addDays(3)->toIso8601String(), 'expires_at' => now()->addDay()->toIso8601String(),
        ])->assertStatus(422)->assertJsonPath('errors.code', 'invalid_dates');
    }

    public function test_viewers_read_but_do_not_change_and_editors_do_not_delete(): void
    {
        $item = $this->item();
        $viewer = $this->member('viewer');
        $this->as($viewer)->getJson('/api/v1/library/items')->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->as($viewer)->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'X'])->assertForbidden();
        $this->as($viewer)->patchJson("/api/v1/library/items/{$item->id}", ['title' => 'Y'])->assertForbidden();

        $editor = $this->member('editor');
        $this->as($editor)->patchJson("/api/v1/library/items/{$item->id}", ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.title', 'Renamed');
        $this->as($editor)->deleteJson("/api/v1/library/items/{$item->id}")->assertForbidden();

        $coach = $this->member('internal_reviewer');
        $this->as($coach)->getJson('/api/v1/library/items')->assertForbidden(); // Q-16: no staff permissions in the library

        $this->as($this->admin())->deleteJson("/api/v1/library/items/{$item->id}")->assertOk();
        $this->assertSoftDeleted('library_items', ['id' => $item->id]);
        $this->assertSame(['old' => 'draft', 'new' => 'deleted'], $this->audit('library_item_deleted')->changes['status']);
    }

    public function test_another_organizations_records_are_not_found(): void
    {
        [$owner, $organization] = $this->otherOrganization();
        $theirs = LibraryItem::create(['organization_id' => $organization->id, 'type' => 'faq', 'title' => 'Theirs', 'body' => 'x', 'status' => 'draft', 'created_by' => $owner->id]);
        $folder = LibraryFolder::create(['organization_id' => $organization->id, 'name' => 'Theirs']);
        $category = LibraryCategory::create(['organization_id' => $organization->id, 'name' => 'Theirs']);

        $this->as($this->orgUser);
        $this->getJson("/api/v1/library/items/{$theirs->id}")->assertNotFound();
        $this->patchJson("/api/v1/library/items/{$theirs->id}", ['title' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/v1/library/items/{$theirs->id}")->assertNotFound();
        $this->postJson("/api/v1/library/items/{$theirs->id}/publish")->assertNotFound();
        $this->getJson("/api/v1/library/items/{$theirs->id}/analytics")->assertNotFound();
        $this->patchJson("/api/v1/library/folders/{$folder->id}", ['name' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/v1/library/categories/{$category->id}")->assertNotFound();
        $this->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'X', 'folder_id' => $folder->id])->assertNotFound();
        $this->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'X', 'category_id' => $category->id])->assertNotFound();
        $this->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'X', 'program_id' => $organization->id + 999])->assertNotFound();
        $this->getJson('/api/v1/library/items')->assertJsonPath('data.meta.total', 0);
        $this->assertSame('Theirs', $theirs->fresh()->title);
    }

    public function test_a_role_given_for_one_program_sees_and_changes_only_its_items(): void
    {
        $other = $this->secondProgram();
        $mine = $this->item(['program_id' => $this->program->id, 'title' => 'Mine']);
        $theirs = $this->item(['program_id' => $other->id, 'title' => 'Other program']);
        $orgWide = $this->item(['title' => 'Organization']);
        $role = $this->customRole(['library.view' => 'assignment', 'library.edit' => 'assignment', 'library.create' => 'assignment'], 'Library Officer');
        // A Business Coach has no library access of their own (Q-16): only the role, for one program
        $person = $this->member('internal_reviewer');
        $this->give($person, $role, 'programs', [$this->program->id]);
        $person = $person->fresh();

        $ids = collect($this->as($person)->getJson('/api/v1/library/items')->assertOk()->json('data.items'))->pluck('id')->all();
        $this->assertSame([$mine->id], $ids);
        $this->as($person)->getJson("/api/v1/library/items/{$theirs->id}")->assertForbidden();
        $this->as($person)->patchJson("/api/v1/library/items/{$orgWide->id}", ['title' => 'No'])->assertForbidden();
        $this->as($person)->patchJson("/api/v1/library/items/{$mine->id}", ['title' => 'Yes'])->assertOk();
        // Creating: only inside the program
        $this->as($person)->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'Org level'])->assertForbidden();
        $this->as($person)->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'In program', 'program_id' => $this->program->id])->assertStatus(201);
        $this->as($person)->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'Elsewhere', 'program_id' => $other->id])->assertForbidden();
        // Moving an item out of the program needs the permission there too
        $this->as($person)->patchJson("/api/v1/library/items/{$mine->id}", ['program_id' => $other->id])->assertForbidden();
    }

    public function test_an_item_in_a_cohort_takes_its_program_and_a_cohort_scoped_role_reaches_it(): void
    {
        $cohort = $this->cohort();
        $res = $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'Cohort FAQ', 'cohort_id' => $cohort->id])->assertStatus(201);
        $res->assertJsonPath('data.program.id', $this->program->id)->assertJsonPath('data.cohort_id', $cohort->id);

        $other = $this->secondProgram();
        $this->as($this->orgUser)->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'X', 'cohort_id' => $cohort->id, 'program_id' => $other->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'invalid');

        $this->moduleOn('cohorts');
        $role = $this->customRole(['library.view' => 'assignment', 'library.edit' => 'assignment'], 'Cohort Lead');
        $person = $this->member('internal_reviewer');
        app(\App\Modules\Access\Services\AssignmentService::class)->give($this->orgUser, (int) $this->organization->id, $person, $role, 'cohorts', [$cohort->id]);
        $this->item(['title' => 'Not in the cohort', 'program_id' => $this->program->id]);
        $ids = collect($this->as($person->fresh())->getJson('/api/v1/library/items')->assertOk()->json('data.items'))->pluck('id')->all();
        $this->assertSame([(int) $res->json('data.id')], $ids);
        $this->as($person->fresh())->patchJson('/api/v1/library/items/'.$res->json('data.id'), ['title' => 'Cohort FAQ 2'])->assertOk();
    }

    public function test_the_list_searches_filters_and_counts(): void
    {
        $category = LibraryCategory::create(['organization_id' => $this->organization->id, 'name' => 'Policies']);
        $folder = LibraryFolder::create(['organization_id' => $this->organization->id, 'name' => 'Onboarding']);
        $a = $this->item(['title' => 'Safeguarding policy', 'type' => 'link', 'category_id' => $category->id, 'folder_id' => $folder->id]);
        $b = $this->item(['title' => 'Budget template', 'type' => 'link', 'status' => 'published', 'required_reading' => true]);
        \App\Modules\Library\Models\LibraryItemTag::create(['library_item_id' => $b->id, 'organization_id' => $this->organization->id, 'tag' => 'finance']);

        $this->as($this->orgUser);
        $this->assertSame([$a->id], collect($this->getJson('/api/v1/library/items?q=safeguard')->json('data.items'))->pluck('id')->all());
        $this->assertSame([$b->id], collect($this->getJson('/api/v1/library/items?q=finance')->json('data.items'))->pluck('id')->all());
        $this->assertSame([$b->id], collect($this->getJson('/api/v1/library/items?tag=finance')->json('data.items'))->pluck('id')->all());
        $this->assertSame([$a->id], collect($this->getJson("/api/v1/library/items?category_id={$category->id}")->json('data.items'))->pluck('id')->all());
        $this->assertSame([$a->id], collect($this->getJson("/api/v1/library/items?folder_id={$folder->id}")->json('data.items'))->pluck('id')->all());
        $this->assertSame([$b->id], collect($this->getJson('/api/v1/library/items?folder_id=none')->json('data.items'))->pluck('id')->all());
        $this->assertSame([$b->id], collect($this->getJson('/api/v1/library/items?status=published')->json('data.items'))->pluck('id')->all());
        $this->assertSame([$b->id], collect($this->getJson('/api/v1/library/items?required=1')->json('data.items'))->pluck('id')->all());
        $res = $this->getJson('/api/v1/library/items')->assertOk();
        $res->assertJsonPath('data.stats.draft', 1)->assertJsonPath('data.stats.published', 1)->assertJsonPath('data.tags', ['finance']);
    }

    public function test_an_edit_is_audited_with_old_and_new_values_and_never_the_faq_text(): void
    {
        $item = $this->item(['type' => 'faq', 'title' => 'Old title'], null);
        $this->as($this->orgUser)->patchJson("/api/v1/library/items/{$item->id}", [
            'title' => 'New title', 'body' => 'A secret-ish new answer', 'allow_download' => false, 'tags' => ['a'],
        ])->assertOk();

        $changes = $this->audit('library_item_updated')->changes;
        $this->assertSame(['old' => 'Old title', 'new' => 'New title'], $changes['title']);
        $this->assertSame(['old' => true, 'new' => false], $changes['allow_download']);
        $this->assertSame(['old' => [], 'new' => ['a']], $changes['tags']);
        $this->assertStringNotContainsString('secret', json_encode($changes));
    }

    public function test_folders_are_a_tree_without_loops_and_only_empty_ones_are_deleted(): void
    {
        $this->as($this->orgUser);
        $top = $this->postJson('/api/v1/library/folders', ['name' => 'Training'])->assertStatus(201)->json('data');
        $child = $this->postJson('/api/v1/library/folders', ['name' => 'Week 1', 'parent_id' => $top['id']])->assertStatus(201)->json('data');
        $this->postJson('/api/v1/library/folders', ['name' => 'week 1', 'parent_id' => $top['id']])->assertStatus(422)->assertJsonPath('errors.code', 'name_taken');
        $this->patchJson("/api/v1/library/folders/{$top['id']}", ['parent_id' => $child['id']])->assertStatus(422)->assertJsonPath('errors.code', 'folder_loop');
        $this->patchJson("/api/v1/library/folders/{$child['id']}", ['name' => 'Week one'])->assertOk()->assertJsonPath('data.name', 'Week one');
        $this->assertSame(['old' => 'Week 1', 'new' => 'Week one'], $this->audit('library_folder_updated')->changes['name']);

        $item = $this->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'Q', 'folder_id' => $child['id']])->assertStatus(201)->json('data');
        $this->deleteJson("/api/v1/library/folders/{$top['id']}")->assertStatus(422)->assertJsonPath('errors.code', 'folder_not_empty');
        $this->deleteJson("/api/v1/library/folders/{$child['id']}")->assertStatus(422);
        $this->patchJson("/api/v1/library/items/{$item['id']}", ['folder_id' => null])->assertOk();
        $this->deleteJson("/api/v1/library/folders/{$child['id']}")->assertOk();
        $this->assertNotNull($this->audit('library_folder_deleted'));
        $list = $this->getJson('/api/v1/library/folders')->assertOk()->json('data.items');
        $this->assertSame(['Training'], array_column($list, 'name'));
    }

    public function test_a_program_folder_places_its_items_in_the_program(): void
    {
        $this->as($this->orgUser);
        $folder = $this->postJson('/api/v1/library/folders', ['name' => 'Agri', 'program_id' => $this->program->id])->assertStatus(201)->json('data');
        $this->assertSame($this->program->id, $folder['program']['id']);
        $item = $this->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'Q', 'folder_id' => $folder['id']])->assertStatus(201);
        $item->assertJsonPath('data.program.id', $this->program->id);
        $other = $this->secondProgram();
        $this->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'Q', 'folder_id' => $folder['id'], 'program_id' => $other->id])->assertStatus(422);
    }

    public function test_categories_are_unique_and_deleting_one_keeps_its_items(): void
    {
        $this->as($this->orgUser);
        $category = $this->postJson('/api/v1/library/categories', ['name' => 'Policies'])->assertStatus(201)->json('data');
        $this->postJson('/api/v1/library/categories', ['name' => 'policies'])->assertStatus(422)->assertJsonPath('errors.code', 'name_taken');
        $item = $this->postJson('/api/v1/library/items', ['type' => 'faq', 'title' => 'Q', 'category_id' => $category['id']])->assertStatus(201)->json('data');
        $this->getJson('/api/v1/library/categories')->assertJsonPath('data.items.0.items_count', 1);

        $editor = $this->member('editor');
        $this->as($editor)->deleteJson("/api/v1/library/categories/{$category['id']}")->assertForbidden();
        $this->as($this->orgUser)->deleteJson("/api/v1/library/categories/{$category['id']}")->assertOk()->assertJsonPath('data.items_updated', 1);
        $this->assertNull(LibraryItem::find($item['id'])->category_id);
        $this->assertSame(['old' => 1, 'new' => 0], $this->audit('library_category_deleted')->changes['items']);
    }

    public function test_dates_sent_with_a_zone_are_kept_as_that_instant(): void
    {
        $id = $this->as($this->orgUser)->postJson('/api/v1/library/items', [
            'type' => 'faq', 'title' => 'Dates', 'body' => 'x',
            'publish_at' => '2030-01-10T10:00:00+03:00', 'expires_at' => '2030-01-20T07:00:00.000Z',
        ])->assertStatus(201)->json('data.id');

        $item = LibraryItem::find($id);
        $this->assertSame('2030-01-10 07:00:00', $item->publish_at->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-20 07:00:00', $item->expires_at->format('Y-m-d H:i:s'));

        $this->as($this->orgUser)->patchJson("/api/v1/library/items/{$id}", ['expires_at' => '2030-01-21T12:00:00+03:00'])->assertOk();
        $this->assertSame('2030-01-21 09:00:00', $item->fresh()->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_meta_describes_types_and_file_rules(): void
    {
        $res = $this->as($this->member('viewer'))->getJson('/api/v1/library/meta')->assertOk();
        $res->assertJsonPath('data.uploads_on', true)->assertJsonPath('data.files.link', null)->assertJsonPath('data.files.faq', null);
        $this->assertContains('document', $res->json('data.files.document.types'));
        $this->assertSame(LibraryItem::TYPES, $res->json('data.types'));
        // A viewer may place nothing; an editor gets the organization's programs (and their cohorts) for the pickers
        $this->assertSame([], $res->json('data.programs'));
        $this->moduleOn('cohorts');
        $cohort = $this->cohort();
        $editor = $this->as($this->member('editor'))->getJson('/api/v1/library/meta')->assertOk();
        $this->assertContains((int) $this->program->id, array_column($editor->json('data.programs'), 'id'));
        $this->assertContains((int) $cohort->id, array_column($editor->json('data.cohorts'), 'id'));
    }

    public function test_every_status_has_a_colour(): void
    {
        $this->assertSame(LibraryItem::STATUSES, array_keys(config('status.library_item')));
        $this->assertSame(LibraryVersion::STATUSES, array_keys(config('status.library_version')));
    }

    public function test_every_library_route_is_mapped_and_audit_actions_are_registered(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/library') && ! str_starts_with($route->uri(), 'api/v1/my/library')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->assertArrayHasKey($method.' '.$route->uri(), \App\Modules\Access\RouteMap::all());
            }
        }
        foreach (\App\Modules\Library\LibraryServiceProvider::AUDIT_ACTIONS as $action) {
            $this->assertContains($action, \App\Modules\Access\AccessAudit::actions());
        }
    }
}
