<?php

namespace Tests\Feature\Groups;

use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupSettings;

/**
 * Staff managing groups (/api/v1/groups): the switch, permissions per Q-16, tenant isolation, validation, the member
 * rules and safeguards, archive and delete, settings, scope, audit with old and new values, notices.
 */
class GroupApiTest extends GroupsTestCase
{
    public function test_guests_get_401_and_the_module_off_or_the_engine_off_answers_404(): void
    {
        $this->getJson('/api/v1/groups')->assertUnauthorized();

        $this->as($this->orgUser)->getJson('/api/v1/groups')->assertOk();
        $this->moduleOff('groups');
        $this->as($this->orgUser)->getJson('/api/v1/groups')->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->as($this->applicantUser)->getJson('/api/v1/my/groups')->assertNotFound();

        $this->moduleOn('groups');
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/groups')->assertNotFound();
    }

    public function test_the_owner_creates_a_group_with_members_and_moderators_and_everyone_is_told(): void
    {
        $coach = $this->coach();
        $editor = $this->member('editor');
        $response = $this->as($this->orgUser)->postJson('/api/v1/groups', [
            'name' => 'Cohort A leads',
            'description' => 'Weekly check-ins',
            'audience' => 'mixed',
            'posting' => 'everyone',
            'program_id' => $this->program->id,
            'member_ids' => [$this->applicantUser->id, $editor->id],
            'moderator_ids' => [$coach->id],
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Cohort A leads')
            ->assertJsonPath('data.kind', 'private')
            ->assertJsonPath('data.program.id', $this->program->id)
            ->assertJsonPath('data.members_count', 4)
            ->assertJsonPath('data.my_role', 'owner');

        $group = MessageGroup::findOrFail($response->json('data.id'));
        $roles = MessageGroupMember::where('group_id', $group->id)->pluck('role', 'user_id')->all();
        $this->assertSame('owner', $roles[$this->orgUser->id]);
        $this->assertSame('moderator', $roles[$coach->id]);
        $this->assertSame('member', $roles[$this->applicantUser->id]);
        $types = MessageGroupMember::where('group_id', $group->id)->pluck('member_type', 'user_id')->all();
        $this->assertSame(['staff', 'coach', 'participant', 'staff'], [$types[$this->orgUser->id], $types[$coach->id], $types[$this->applicantUser->id], $types[$editor->id]]);

        $audit = $this->auditRow('group_created');
        $this->assertSame('message_group', $audit->subject_type);
        $this->assertSame(['old' => null, 'new' => 'Cohort A leads'], $audit->changes['name']);
        $this->assertSame(4, \App\Models\Organizations\OrganizationAuditLog::where('action', 'group_member_added')->count());

        $this->assertCount(1, $this->noticesFor($this->applicantUser));
        $this->assertSame('dashboard.entrepreneur.groups?group=@'.$group->id, $this->noticesFor($this->applicantUser)->first()->link);
        $this->assertSame('dashboard.businessCoach.groups?group=@'.$group->id, $this->noticesFor($coach)->first()->link);
        $this->assertSame('dashboard.programOrg.groups?group=@'.$group->id, $this->noticesFor($editor)->first()->link);
        $this->assertCount(0, $this->noticesFor($this->orgUser), 'the creator is not told about their own group');
    }

    public function test_system_roles_follow_q16(): void
    {
        $editor = $this->member('editor');
        $viewer = $this->member('viewer');
        $coach = $this->member('internal_reviewer');
        $admin = $this->admin();
        $group = $this->group();

        // Editor: view, create, edit; no delete and no retention change
        $this->as($editor)->postJson('/api/v1/groups', ['name' => 'By editor'])->assertCreated();
        $this->as($editor)->patchJson("/api/v1/groups/{$group->id}", ['name' => 'Renamed'])->assertOk();
        $this->as($editor)->deleteJson("/api/v1/groups/{$group->id}")->assertForbidden();
        $this->as($editor)->patchJson('/api/v1/groups/settings', ['retention_months' => 12])->assertForbidden();

        // Viewer: view only
        $this->as($viewer)->getJson('/api/v1/groups')->assertOk();
        $this->as($viewer)->getJson("/api/v1/groups/{$group->id}")->assertOk();
        $this->as($viewer)->postJson('/api/v1/groups', ['name' => 'No'])->assertForbidden();
        $this->as($viewer)->patchJson("/api/v1/groups/{$group->id}", ['name' => 'No'])->assertForbidden();
        $this->as($viewer)->getJson('/api/v1/groups/people')->assertForbidden();

        // Business Coach: no staff permissions in the new modules
        $this->as($coach)->getJson('/api/v1/groups')->assertForbidden();

        // Admin: everything
        $this->as($admin)->patchJson('/api/v1/groups/settings', ['retention_months' => 12])->assertOk();
        $this->as($admin)->deleteJson("/api/v1/groups/{$group->id}")->assertOk();
    }

    public function test_staff_see_a_group_and_its_members_but_never_its_messages_unless_they_are_members(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $this->say($group, $this->applicantUser, ['body' => 'Hello'])->assertCreated();
        $viewer = $this->member('viewer');

        $detail = $this->as($viewer)->getJson("/api/v1/groups/{$group->id}")->assertOk()->json('data');
        $this->assertArrayNotHasKey('messages', $detail);
        $this->as($viewer)->getJson("/api/v1/groups/{$group->id}/members")->assertOk()->assertJsonCount(2, 'data.items');
        $this->as($viewer)->getJson("/api/v1/my/groups/{$group->id}/messages")->assertNotFound();
    }

    public function test_another_organizations_group_is_not_found(): void
    {
        [$otherOwner, $otherOrganization] = $this->otherOrganization();
        $this->moduleOn('groups', $otherOrganization);
        $theirs = app(\App\Modules\Groups\Services\GroupService::class)->create($otherOwner, (int) $otherOrganization->id, ['name' => 'Theirs']);

        foreach (['getJson' => "/api/v1/groups/{$theirs->id}", 'patchJson' => "/api/v1/groups/{$theirs->id}", 'deleteJson' => "/api/v1/groups/{$theirs->id}"] as $method => $url) {
            $this->as($this->orgUser)->{$method}($url, ['name' => 'Mine now'])->assertNotFound()->assertJsonPath('errors.code', 'not_found');
        }
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$theirs->id}/members", ['user_ids' => [$this->applicantUser->id]])->assertNotFound();
        $this->as($this->orgUser)->getJson("/api/v1/my/groups/{$theirs->id}")->assertNotFound();
        $this->assertSame([], collect($this->as($this->orgUser)->getJson('/api/v1/groups')->json('data.items'))->where('id', $theirs->id)->all());
    }

    public function test_validation_and_the_people_rules(): void
    {
        $this->as($this->orgUser)->postJson('/api/v1/groups', [])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as($this->orgUser)->postJson('/api/v1/groups', ['name' => 'X', 'audience' => 'everyone'])->assertStatus(422);
        $this->as($this->orgUser)->postJson('/api/v1/groups', ['name' => str_repeat('a', 121)])->assertStatus(422);

        // A stranger (no application, no link) cannot be added
        $stranger = \App\Models\Auth\User::factory()->create(['user_type_id' => 1]);
        $this->as($this->orgUser)->postJson('/api/v1/groups', ['name' => 'X', 'member_ids' => [$stranger->id]])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_connected')->assertJsonPath('errors.user_ids.0', 'These people are not connected to your organization.');

        // Another organization's program
        [, , $otherProgram] = $this->otherOrganization();
        $this->as($this->orgUser)->postJson('/api/v1/groups', ['name' => 'X', 'program_id' => $otherProgram->id])->assertNotFound();

        // A staff group takes staff only
        $this->as($this->orgUser)->postJson('/api/v1/groups', ['name' => 'Staff room', 'audience' => 'staff', 'member_ids' => [$this->applicantUser->id]])
            ->assertStatus(422)->assertJsonPath('errors.code', 'audience_mismatch');
        // A trainers group takes coaches and trainers, not participants
        $trainer = $this->trainer();
        $this->as($this->orgUser)->postJson('/api/v1/groups', ['name' => 'Trainers', 'audience' => 'trainers', 'member_ids' => [$trainer->id, $this->coach()->id]])->assertCreated();
        $this->as($this->orgUser)->postJson('/api/v1/groups', ['name' => 'Trainers 2', 'audience' => 'trainers', 'member_ids' => [$this->applicantUser->id]])->assertStatus(422);

        // Participants cannot be moderators
        $this->as($this->orgUser)->postJson('/api/v1/groups', ['name' => 'Mods', 'moderator_ids' => [$this->applicantUser->id]])
            ->assertStatus(422)->assertJsonPath('errors.code', 'moderator_not_allowed');
        $this->assertSame(1, MessageGroup::count());
    }

    public function test_the_people_list_shows_who_can_be_added_by_type(): void
    {
        $editor = $this->member('editor');
        $trainer = $this->trainer();
        $coach = $this->coach();
        $stranger = \App\Models\Auth\User::factory()->create(['user_type_id' => 1]);

        $items = collect($this->as($this->orgUser)->getJson('/api/v1/groups/people')->assertOk()->json('data.items'));
        $types = $items->pluck('type', 'id')->all();
        $this->assertSame('staff', $types[$editor->id]);
        $this->assertSame('trainer', $types[$trainer->id]);
        $this->assertSame('coach', $types[$coach->id]);
        $this->assertSame('participant', $types[$this->applicantUser->id]);
        $this->assertArrayNotHasKey($stranger->id, $types);

        $group = $this->group(['audience' => 'staff'], [$editor->id]);
        $ids = collect($this->as($this->orgUser)->getJson("/api/v1/groups/people?group_id={$group->id}")->json('data.items'))->pluck('id')->all();
        $this->assertNotContains($editor->id, $ids, 'already in');
        $this->assertNotContains($this->applicantUser->id, $ids, 'not staff');
        $this->assertSame([$trainer->id], collect($this->as($this->orgUser)->getJson('/api/v1/groups/people?type=trainer')->json('data.items'))->pluck('id')->all());
    }

    public function test_members_are_added_removed_and_roles_changed_with_the_safeguards(): void
    {
        $editor = $this->member('editor');
        $group = $this->group();
        $owner = MessageGroupMember::where('group_id', $group->id)->where('user_id', $this->orgUser->id)->first();

        $this->as($this->orgUser)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$this->applicantUser->id, $editor->id]])
            ->assertCreated()->assertJsonCount(2, 'data.items');
        // Adding again changes nothing
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$this->applicantUser->id]])->assertCreated()->assertJsonCount(0, 'data.items');

        $editorRow = MessageGroupMember::where('group_id', $group->id)->where('user_id', $editor->id)->first();
        $participantRow = MessageGroupMember::where('group_id', $group->id)->where('user_id', $this->applicantUser->id)->first();

        // Owners are staff; participants are never moderators or owners
        $this->as($this->orgUser)->patchJson("/api/v1/groups/{$group->id}/members/{$participantRow->id}", ['role' => 'owner'])->assertStatus(422)->assertJsonPath('errors.code', 'owner_staff_only');
        $this->as($this->orgUser)->patchJson("/api/v1/groups/{$group->id}/members/{$participantRow->id}", ['role' => 'moderator'])->assertStatus(422);
        // Nobody changes their own role; the last owner stays
        $this->as($this->orgUser)->patchJson("/api/v1/groups/{$group->id}/members/{$owner->id}", ['role' => 'member'])->assertForbidden()->assertJsonPath('errors.code', 'self_change');
        $this->as($editor)->patchJson("/api/v1/groups/{$group->id}/members/{$owner->id}", ['role' => 'member'])->assertStatus(422)->assertJsonPath('errors.code', 'last_owner');
        $this->as($editor)->deleteJson("/api/v1/groups/{$group->id}/members/{$owner->id}")->assertStatus(422)->assertJsonPath('errors.code', 'last_owner');

        $this->as($this->orgUser)->patchJson("/api/v1/groups/{$group->id}/members/{$editorRow->id}", ['role' => 'owner'])->assertOk()->assertJsonPath('data.role', 'owner');
        $audit = $this->auditRow('group_role_changed');
        $this->assertSame(['old' => 'member', 'new' => 'owner'], $audit->changes['role']);

        $this->as($this->orgUser)->deleteJson("/api/v1/groups/{$group->id}/members/{$participantRow->id}")->assertOk();
        $this->assertNotNull($participantRow->fresh()->left_at);
        $this->assertSame('removed', $participantRow->fresh()->left_reason);
        $this->assertSame(['old' => null, 'new' => 'removed'], $this->auditRow('group_member_removed')->changes['reason']);
        $this->assertCount(2, $this->noticesFor($this->applicantUser), 'added, then removed');
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}")->assertNotFound();
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Modules\Groups\Events\GroupActivity::class, fn ($e) => $e->kind === 'members_changed' && $e->groupId === $group->id);

        // Coming back reopens the same row
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$this->applicantUser->id]])->assertCreated();
        $this->assertNull($participantRow->fresh()->left_at);
        $this->assertSame(1, MessageGroupMember::where('group_id', $group->id)->where('user_id', $this->applicantUser->id)->count());
    }

    public function test_a_staff_owner_without_messaging_edit_still_manages_their_groups_members(): void
    {
        // A custom role that may create groups but not edit others'
        $creator = $this->member('viewer');
        $this->give($creator, $this->customRole(['messaging.view' => 'organization', 'messaging.create' => 'organization'], 'Group maker'));
        $mine = $this->group([], [], $creator->fresh());
        $theirs = $this->group();

        $this->as($creator->fresh())->postJson("/api/v1/groups/{$mine->id}/members", ['user_ids' => [$this->applicantUser->id]])->assertCreated();
        $this->as($creator->fresh())->postJson("/api/v1/groups/{$theirs->id}/members", ['user_ids' => [$this->applicantUser->id]])->assertForbidden();
        $this->as($creator->fresh())->patchJson("/api/v1/groups/{$mine->id}", ['name' => 'X'])->assertForbidden();
    }

    public function test_archive_restore_and_delete(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$group->id}/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->assertSame(['old' => 'active', 'new' => 'archived'], $this->auditRow('group_archived')->changes['status']);
        $this->say($group, $this->applicantUser, ['body' => 'Hi'])->assertStatus(422)->assertJsonPath('errors.code', 'group_archived');
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}/messages")->assertOk();
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$this->coach()->id]])->assertStatus(422);

        // The list shows active groups by default
        $this->assertCount(0, $this->as($this->orgUser)->getJson('/api/v1/groups')->json('data.items'));
        $this->assertCount(1, $this->as($this->orgUser)->getJson('/api/v1/groups?status=archived')->json('data.items'));

        $this->as($this->orgUser)->postJson("/api/v1/groups/{$group->id}/restore")->assertOk()->assertJsonPath('data.status', 'active');
        $this->say($group, $this->applicantUser, ['body' => 'Back'])->assertCreated();

        $this->as($this->orgUser)->deleteJson("/api/v1/groups/{$group->id}")->assertOk();
        $this->assertSoftDeleted('message_groups', ['id' => $group->id]);
        $this->assertSame(['old' => 2, 'new' => 0], $this->auditRow('group_deleted')->changes['members']);
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}")->assertNotFound();
        $this->as($this->orgUser)->getJson("/api/v1/groups/{$group->id}")->assertNotFound();
    }

    public function test_changing_the_audience_needs_everyone_to_fit(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $this->as($this->orgUser)->patchJson("/api/v1/groups/{$group->id}", ['audience' => 'staff'])->assertStatus(422)->assertJsonPath('errors.code', 'audience_mismatch');
        $this->as($this->orgUser)->patchJson("/api/v1/groups/{$group->id}", ['audience' => 'participants', 'posting' => 'moderators', 'name' => 'Announcements'])
            ->assertOk()->assertJsonPath('data.posting', 'moderators');
        $changes = $this->auditRow('group_updated')->changes;
        $this->assertSame(['old' => 'everyone', 'new' => 'moderators'], $changes['posting']);
        $this->assertSame('Announcements', $changes['name']['new']);
    }

    public function test_settings_retention_and_file_controls(): void
    {
        $this->as($this->orgUser)->getJson('/api/v1/groups/settings')->assertOk()
            ->assertJsonPath('data.retention_months', 24)
            ->assertJsonPath('data.auto_channels', true)
            ->assertJsonPath('data.allowed_kinds', ['image', 'video', 'document'])
            ->assertJsonPath('data.uploads_on', false);

        $this->as($this->orgUser)->patchJson('/api/v1/groups/settings', ['retention_months' => 5])->assertStatus(422);
        $this->as($this->orgUser)->patchJson('/api/v1/groups/settings', ['retention_months' => 61])->assertStatus(422);
        $this->as($this->orgUser)->patchJson('/api/v1/groups/settings', ['max_file_mb' => 51])->assertStatus(422);
        $this->as($this->orgUser)->patchJson('/api/v1/groups/settings', ['allowed_kinds' => ['exe']])->assertStatus(422);

        $this->as($this->orgUser)->patchJson('/api/v1/groups/settings', ['retention_months' => 6, 'max_file_mb' => 10, 'allowed_kinds' => ['image', 'document']])
            ->assertOk()->assertJsonPath('data.retention_months', 6)->assertJsonPath('data.allowed_kinds', ['image', 'document']);
        $this->assertSame(['old' => 24, 'new' => 6], $this->auditRow('group_retention_changed')->changes['retention_months']);
        $this->assertSame(['old' => 25, 'new' => 10], $this->auditRow('group_settings_changed')->changes['max_file_mb']);
        $this->assertSame(6, MessageGroupSettings::for((int) $this->organization->id)->retention_months);
    }

    public function test_a_role_given_for_one_program_sees_and_manages_only_its_groups(): void
    {
        $second = $this->secondProgram();
        // A Business Coach base role holds no messaging permission: everything comes from the program role
        $person = $this->member('internal_reviewer');
        $this->give($person, $this->customRole(['messaging.view' => 'assignment', 'messaging.edit' => 'assignment', 'messaging.create' => 'assignment'], 'Program comms'), 'programs', [$second->id]);
        $inScope = $this->group(['program_id' => $second->id]);
        $outOfScope = $this->group(['program_id' => $this->program->id]);
        $noProgram = $this->group();

        $ids = collect($this->as($person->fresh())->getJson('/api/v1/groups')->assertOk()->json('data.items'))->pluck('id')->all();
        $this->assertSame([$inScope->id], $ids);
        $this->as($person->fresh())->getJson("/api/v1/groups/{$outOfScope->id}")->assertForbidden();
        $this->as($person->fresh())->getJson("/api/v1/groups/{$noProgram->id}")->assertForbidden();
        $this->as($person->fresh())->patchJson("/api/v1/groups/{$inScope->id}", ['name' => 'Ok'])->assertOk();
        $this->as($person->fresh())->postJson('/api/v1/groups', ['name' => 'Elsewhere', 'program_id' => $this->program->id])->assertForbidden();
        $this->as($person->fresh())->postJson('/api/v1/groups', ['name' => 'Here', 'program_id' => $second->id])->assertCreated();
    }
}
