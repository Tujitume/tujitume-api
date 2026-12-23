<?php

namespace Tests\Feature\Access;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleProfileField;
use App\Modules\Access\Models\MemberProfileValue;
use App\Modules\Access\SystemRoles;

/**
 * Phase 10A: every member's biography and expertise, and the profile fields each role defines (a system role's per
 * organization). Values are rows, one per list item. A required field shows as "to complete" and never blocks.
 */
class MemberProfileTest extends AccessTestCase
{
    private AccessRole $trainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trainer = $this->customRole(['calendar.view' => 'organization'], 'Trainer');
    }

    private function field(array $data, ?AccessRole $role = null)
    {
        return $this->as($this->orgUser)->postJson('/api/v1/access/roles/'.($role ?? $this->trainer)->id.'/profile-fields', $data);
    }

    /** Trainer: topics (list, required), level (choice), summary (long text), phone (text) */
    private function trainerFields(): void
    {
        $this->field(['label' => 'Expertise topics', 'type' => 'list', 'required' => true])->assertCreated();
        $this->field(['label' => 'Level', 'key' => 'level', 'type' => 'select', 'options' => ['Junior', 'Senior', 'Senior']])->assertCreated();
        $this->field(['label' => 'Summary', 'type' => 'long_text'])->assertCreated();
        $this->field(['label' => 'Office phone', 'type' => 'text'])->assertCreated();
    }

    // ── Field definitions ──────────────────────────────────────────────────────────────────────────────

    public function test_the_owner_defines_fields_on_a_custom_role_and_it_is_audited(): void
    {
        $field = $this->field(['label' => 'Expertise topics', 'type' => 'list', 'required' => true])->assertCreated()
            ->assertJsonPath('data.key', 'expertise_topics')->assertJsonPath('data.type', 'list')
            ->assertJsonPath('data.required', true)->assertJsonPath('data.options', [])->json('data');
        $this->field(['label' => 'Level', 'type' => 'select', 'options' => [' Junior ', 'Senior', 'Senior', '']])->assertCreated()
            ->assertJsonPath('data.options', ['Junior', 'Senior'])->assertJsonPath('data.sort', $field['sort'] + 1);

        $this->getJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields")->assertOk()
            ->assertJsonPath('data.items.0.key', 'expertise_topics')->assertJsonPath('data.items.1.key', 'level');
        $this->getJson("/api/v1/access/roles/{$this->trainer->id}")->assertOk()->assertJsonCount(2, 'data.profile_fields');

        $log = OrganizationAuditLog::where('action', 'profile_field_created')->firstOrFail();
        $this->assertSame('access_role', $log->subject_type);
        $this->assertSame('Trainer', $log->subject_label);
        $this->assertStringContainsString('Expertise topics (expertise_topics, list, required)', $log->changes['field']['new']);
    }

    public function test_field_input_is_checked(): void
    {
        $this->field([])->assertUnprocessable()->assertJsonValidationErrors(['label', 'type']);
        $this->field(['label' => 'X', 'type' => 'date'])->assertUnprocessable()->assertJsonValidationErrors(['type']);
        $this->field(['label' => 'Level', 'type' => 'select'])->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
        $this->field(['label' => 'Level', 'type' => 'select', 'options' => array_map(fn ($i) => "O{$i}", range(1, 31))])->assertUnprocessable();
        $this->field(['label' => 'Bad key', 'key' => 'Bad Key!', 'type' => 'text'])->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
        $this->field(['label' => 'Topics', 'type' => 'list'])->assertCreated();
        $this->field(['label' => 'Topics', 'type' => 'text'])->assertUnprocessable()->assertJsonPath('errors.code', 'key_taken');

        $id = AccessRoleProfileField::where('key', 'topics')->value('id');
        $this->patchJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields/{$id}", ['key' => 'other'])
            ->assertUnprocessable()->assertJsonValidationErrors(['key']);

        for ($i = 2; $i <= 20; $i++) {
            AccessRoleProfileField::create(['organization_id' => $this->organization->id, 'access_role_id' => $this->trainer->id, 'key' => "f{$i}", 'label' => "F{$i}", 'type' => 'text']);
        }
        $this->field(['label' => 'One more', 'type' => 'text'])->assertUnprocessable()->assertJsonPath('errors.code', 'limit');
    }

    public function test_fields_are_changed_reordered_and_removed_and_values_come_back_with_their_key(): void
    {
        $this->trainerFields();
        $member = $this->member('viewer');
        $this->give($member, $this->trainer);
        $this->as($member)->patchJson('/api/v1/access/me/profile', ['fields' => [
            ['role_id' => $this->trainer->id, 'key' => 'expertise_topics', 'value' => ['Bookkeeping', 'Marketing']],
        ]])->assertOk();

        $topics = AccessRoleProfileField::where('key', 'expertise_topics')->firstOrFail();
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields/{$topics->id}", ['label' => 'Topics I teach', 'required' => false])
            ->assertOk()->assertJsonPath('data.label', 'Topics I teach')->assertJsonPath('data.required', false)->assertJsonPath('data.key', 'expertise_topics');
        $this->assertTrue(OrganizationAuditLog::where('action', 'profile_field_updated')->exists());

        $ids = AccessRoleProfileField::where('access_role_id', $this->trainer->id)->orderBy('sort')->pluck('id')->all();
        $reversed = array_reverse($ids);
        $this->putJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields/order", ['ids' => $reversed])->assertOk()
            ->assertJsonPath('data.items.0.id', $reversed[0])->assertJsonPath('data.items.3.id', $reversed[3]);
        $this->putJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields/order", ['ids' => [$ids[0]]])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');

        // Removed: the answers stay, hidden
        $this->deleteJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields/{$topics->id}")->assertOk();
        $this->assertSame(2, MemberProfileValue::where('user_id', $member->id)->where('field_key', 'expertise_topics')->count());
        $this->assertSame([], collect($this->as($member)->getJson('/api/v1/access/me/profile')->json('data.role_fields.0.fields'))->where('key', 'expertise_topics')->values()->all());
        $this->assertTrue(OrganizationAuditLog::where('action', 'profile_field_deleted')->exists());

        // The key comes back: so do the answers
        $this->field(['label' => 'Expertise topics', 'key' => 'expertise_topics', 'type' => 'list'])->assertCreated();
        $back = collect($this->as($member)->getJson('/api/v1/access/me/profile')->json('data.role_fields.0.fields'))->firstWhere('key', 'expertise_topics');
        $this->assertSame(['Bookkeeping', 'Marketing'], $back['value']);
    }

    public function test_a_system_roles_fields_belong_to_each_organization(): void
    {
        $editor = $this->systemRole(SystemRoles::EDITOR);
        $this->field(['label' => 'Desk', 'type' => 'text'], $editor)->assertCreated()->assertJsonPath('data.role_id', $editor->id);
        $this->assertSame((int) $this->organization->id, (int) AccessRoleProfileField::where('key', 'desk')->value('organization_id'));

        [$otherOwner] = $this->otherOrganization();
        $this->as($otherOwner)->getJson("/api/v1/access/roles/{$editor->id}/profile-fields")->assertOk()->assertJsonCount(0, 'data.items');
        $this->as($otherOwner)->getJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields")->assertNotFound();
        $this->as($otherOwner)->postJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields", ['label' => 'X', 'type' => 'text'])->assertNotFound();
        $id = AccessRoleProfileField::where('key', 'desk')->value('id');
        $this->as($otherOwner)->patchJson("/api/v1/access/roles/{$editor->id}/profile-fields/{$id}", ['label' => 'Mine'])->assertNotFound();
        $this->as($otherOwner)->deleteJson("/api/v1/access/roles/{$editor->id}/profile-fields/{$id}")->assertNotFound();

        // Editors of this organization fill it in
        $writer = $this->member('editor');
        $fields = $this->as($writer)->getJson('/api/v1/access/me/profile')->assertOk()->json('data.role_fields');
        $this->assertSame('editor', $fields[0]['role']['key']);
        $this->assertSame('desk', $fields[0]['fields'][0]['key']);
    }

    public function test_fields_need_roles_view_to_read_and_roles_edit_to_change(): void
    {
        $this->getJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields")->assertUnauthorized();
        $this->as($this->member('editor'))->getJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields")->assertForbidden();

        $reader = $this->member('viewer');
        $this->give($reader, $this->customRole(['roles.view' => 'organization'], 'Role Reader'));
        $this->as($reader)->getJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields")->assertOk();
        $this->as($reader)->postJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields", ['label' => 'X', 'type' => 'text'])->assertForbidden();

        // Only the owner and Super Admins change anything about the Super Admin role, its fields included
        $superAdmin = $this->systemRole(SystemRoles::SUPER_ADMIN);
        $this->as($this->admin())->postJson("/api/v1/access/roles/{$superAdmin->id}/profile-fields", ['label' => 'X', 'type' => 'text'])
            ->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');
        $this->as($this->member('super_admin'))->postJson("/api/v1/access/roles/{$superAdmin->id}/profile-fields", ['label' => 'X', 'type' => 'text'])->assertCreated();

        $this->engineOff();
        $this->as($this->orgUser)->getJson("/api/v1/access/roles/{$this->trainer->id}/profile-fields")->assertNotFound();
        $this->getJson('/api/v1/access/me/profile')->assertNotFound();
    }

    // ── Values ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_member_fills_in_their_own_profile(): void
    {
        $this->trainerFields();
        $member = $this->member('viewer');
        $this->give($member, $this->trainer);

        $profile = $this->as($member)->getJson('/api/v1/access/me/profile')->assertOk()
            ->assertJsonPath('data.biography', null)->assertJsonPath('data.expertise', [])
            ->assertJsonPath('data.profile_complete', false)->json('data');
        // Only roles with fields are listed (the Viewer base role has none here)
        $this->assertSame(['trainer'], array_column(array_column($profile['role_fields'], 'role'), 'key'));
        $this->assertSame([['role_id' => $this->trainer->id, 'role_name' => 'Trainer', 'key' => 'expertise_topics', 'label' => 'Expertise topics']], $profile['to_complete']);

        $saved = $this->patchJson('/api/v1/access/me/profile', [
            'biography' => '  Ten years teaching small businesses.  ',
            'expertise' => ['Finance', 'finance', ' ', 'Agriculture'],
            'fields' => [
                ['role_id' => $this->trainer->id, 'key' => 'expertise_topics', 'value' => ['Bookkeeping', ' Marketing ', 'bookkeeping', '']],
                ['role_id' => $this->trainer->id, 'key' => 'level', 'value' => 'Senior'],
                ['role_id' => $this->trainer->id, 'key' => 'summary', 'value' => 'I run workshops.'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.biography', 'Ten years teaching small businesses.')
            ->assertJsonPath('data.expertise', ['Finance', 'Agriculture'])
            ->assertJsonPath('data.profile_complete', true)->assertJsonPath('data.to_complete', [])->json('data');
        $fields = collect($saved['role_fields'])->firstWhere('role.id', $this->trainer->id)['fields'];
        $this->assertSame(['Bookkeeping', 'Marketing'], collect($fields)->firstWhere('key', 'expertise_topics')['value']);
        $this->assertSame('Senior', collect($fields)->firstWhere('key', 'level')['value']);
        $this->assertNull(collect($fields)->firstWhere('key', 'office_phone')['value']);

        // One row per list item, in order
        $rows = MemberProfileValue::where('user_id', $member->id)->where('access_role_id', $this->trainer->id)->where('field_key', 'expertise_topics')->orderBy('sort')->pluck('value')->all();
        $this->assertSame(['Bookkeeping', 'Marketing'], $rows);
        $this->assertSame(2, MemberProfileValue::where('user_id', $member->id)->whereNull('access_role_id')->where('field_key', 'expertise')->count());

        $log = OrganizationAuditLog::where('action', 'profile_updated')->where('subject_id', $member->id)->firstOrFail();
        $this->assertSame((int) $member->id, (int) $log->actor_user_id);
        $this->assertSame('Finance, Agriculture', $log->changes['expertise']['new']);
        $this->assertSame('Bookkeeping, Marketing', $log->changes['Trainer: Expertise topics']['new']);
        // Their own change: nobody is notified
        $this->assertDatabaseMissing('notifications', ['receiver_id' => $member->id, 'link' => 'dashboard.programOrg.settings']);

        // An empty value clears a field; a required field empty again is "to complete" (and never blocks)
        $this->patchJson('/api/v1/access/me/profile', ['fields' => [['role_id' => $this->trainer->id, 'key' => 'expertise_topics', 'value' => []]]])
            ->assertOk()->assertJsonPath('data.profile_complete', false)->assertJsonPath('data.to_complete.0.key', 'expertise_topics');
        $this->assertTrue(\App\Modules\Access\AccessEngine::holds($member->fresh(), 'calendar.view'));
    }

    public function test_values_are_checked_by_the_field_type(): void
    {
        $this->trainerFields();
        $member = $this->member('viewer');
        $this->give($member, $this->trainer);
        $this->as($member);
        $send = fn (string $key, $value) => $this->patchJson('/api/v1/access/me/profile', ['fields' => [['role_id' => $this->trainer->id, 'key' => $key, 'value' => $value]]]);

        $send('level', 'Expert')->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
        $send('expertise_topics', 'Bookkeeping')->assertUnprocessable();
        $send('expertise_topics', array_map(fn ($i) => "Topic {$i}", range(1, 31)))->assertUnprocessable();
        $send('expertise_topics', [str_repeat('a', 121)])->assertUnprocessable();
        $send('office_phone', str_repeat('1', 501))->assertUnprocessable();
        $send('summary', str_repeat('a', 5001))->assertUnprocessable();
        $send('summary', ['not', 'text'])->assertUnprocessable();
        $send('unknown', 'x')->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');

        $this->patchJson('/api/v1/access/me/profile', ['biography' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors(['biography']);
        $this->patchJson('/api/v1/access/me/profile', ['expertise' => array_map(fn ($i) => "Tag {$i}", range(1, 21))])->assertUnprocessable()->assertJsonValidationErrors(['expertise']);
        $this->patchJson('/api/v1/access/me/profile', ['expertise' => [str_repeat('a', 61)]])->assertUnprocessable();

        // A field of a role the member does not hold (or an inactive one) is not on their profile
        $other = $this->customRole(['calendar.view' => 'organization'], 'Coach Lead');
        AccessRoleProfileField::create(['organization_id' => $this->organization->id, 'access_role_id' => $other->id, 'key' => 'region', 'label' => 'Region', 'type' => 'text']);
        $this->patchJson('/api/v1/access/me/profile', ['fields' => [['role_id' => $other->id, 'key' => 'region', 'value' => 'Coast']]])->assertUnprocessable();
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$this->trainer->id}/status", ['status' => 'inactive'])->assertOk();
        $this->as($member)->getJson('/api/v1/access/me/profile')->assertOk()->assertJsonPath('data.role_fields', [])->assertJsonPath('data.profile_complete', true);
        $send('level', 'Senior')->assertUnprocessable();
        $this->assertSame(0, MemberProfileValue::where('user_id', $member->id)->count());
    }

    public function test_team_edit_changes_someone_elses_profile_and_they_are_told(): void
    {
        $this->trainerFields();
        $member = $this->member('viewer');
        $this->give($member, $this->trainer);

        // Without team.edit: their own profile only, through access/me/profile
        $this->as($member)->patchJson("/api/v1/access/members/{$member->id}/profile", ['biography' => 'Me'])->assertForbidden();
        $this->as($this->member('editor'))->patchJson("/api/v1/access/members/{$member->id}/profile", ['biography' => 'Not mine'])->assertForbidden();

        $this->as($this->orgUser)->patchJson("/api/v1/access/members/{$member->id}/profile", [
            'job_title' => 'Lead trainer', 'biography' => 'Trains farmers.', 'expertise' => ['Dairy'],
            'fields' => [['role_id' => $this->trainer->id, 'key' => 'expertise_topics', 'value' => ['Dairy farming']]],
        ])->assertOk()->assertJsonPath('data.job_title', 'Lead trainer')->assertJsonPath('data.biography', 'Trains farmers.')
            ->assertJsonPath('data.expertise', ['Dairy'])->assertJsonPath('data.profile_complete', true);

        $this->assertDatabaseHas('notifications', ['receiver_id' => $member->id, 'customer_id' => $this->orgUser->id, 'link' => 'dashboard.programOrg.settings']);
        $log = OrganizationAuditLog::where('action', 'profile_updated')->where('subject_id', $member->id)->firstOrFail();
        $this->assertSame(['old' => null, 'new' => 'Lead trainer'], $log->changes['job_title']);
        $this->assertSame(['old' => null, 'new' => 'Trains farmers.'], $log->changes['biography']);

        $this->getJson("/api/v1/access/members/{$member->id}/profile")->assertOk()
            ->assertJsonPath('data.biography', 'Trains farmers.')->assertJsonPath('data.role_fields.0.role.key', 'trainer');

        // The Team list shows a short line and how much is left to complete
        $row = collect($this->getJson('/api/v1/organizations/team-members')->assertOk()->json('users'))->firstWhere('id', $member->id);
        $this->assertSame(['biography' => 'Trains farmers.', 'expertise' => ['Dairy'], 'to_complete' => 0], $row['access']['profile']);
        $incomplete = $this->member('viewer');
        $this->give($incomplete, $this->trainer);
        $row = collect($this->getJson('/api/v1/organizations/team-members')->assertOk()->json('users'))->firstWhere('id', $incomplete->id);
        $this->assertSame(1, $row['access']['profile']['to_complete']);
    }

    public function test_another_organizations_member_is_not_found_and_an_ended_member_has_no_profile_to_edit(): void
    {
        [, $otherOrganization] = $this->otherOrganization();
        $stranger = $this->member('editor', 'active', $otherOrganization);
        $this->as($this->orgUser)->getJson("/api/v1/access/members/{$stranger->id}/profile")->assertNotFound();
        $this->patchJson("/api/v1/access/members/{$stranger->id}/profile", ['biography' => 'x'])->assertNotFound();
        $this->assertSame(0, MemberProfileValue::count() + \App\Modules\Access\Models\MemberProfile::count());

        $ended = $this->member('viewer', 'revoked');
        $this->patchJson("/api/v1/access/members/{$ended->id}/profile", ['biography' => 'x'])->assertNotFound();
        // Their own: refused like every staff route once their access has ended
        $this->as($ended)->patchJson('/api/v1/access/me/profile', ['biography' => 'x'])->assertForbidden();
        $this->assertSame(0, \App\Modules\Access\Models\MemberProfile::count());
    }

    public function test_the_owner_has_a_profile_as_a_super_admin(): void
    {
        $superAdmin = $this->systemRole(SystemRoles::SUPER_ADMIN);
        $this->field(['label' => 'Board seat', 'type' => 'text', 'required' => true], $superAdmin)->assertCreated();
        $this->as($this->orgUser)->getJson('/api/v1/access/me/profile')->assertOk()
            ->assertJsonPath('data.role_fields.0.role.key', 'super_admin')->assertJsonPath('data.to_complete.0.key', 'board_seat');
        $this->patchJson('/api/v1/access/me/profile', ['fields' => [['role_id' => $superAdmin->id, 'key' => 'board_seat', 'value' => 'Chair']]])
            ->assertOk()->assertJsonPath('data.profile_complete', true);
    }
}
