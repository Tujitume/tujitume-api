<?php

namespace Tests\Feature\Groups;

use App\Models\Auth\OrganizationUserRole;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Groups\Listeners\GroupListeners;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupSettings;

/**
 * Program and cohort channels follow cohort membership (CohortMembershipChanged), sync is idempotent, and access
 * removal is automatic: leaving a cohort, or a team membership ending (AccessChanged), takes the person out, and the
 * read-time check closes the gap before any event.
 */
class ChannelsAndAccessTest extends GroupsTestCase
{
    public function test_joining_a_cohort_adds_the_person_to_its_channel_and_the_programs(): void
    {
        $cohort = $this->cohort(['name' => 'Cohort Nairobi 2027']);
        $this->joinCohort($cohort, $this->applicantUser);

        $cohortChannel = MessageGroup::where('channel_key', 'cohort:'.$cohort->id)->firstOrFail();
        $programChannel = MessageGroup::where('channel_key', 'program:'.$this->program->id)->firstOrFail();
        $this->assertSame(['cohort', 'Cohort Nairobi 2027', (int) $cohort->id], [$cohortChannel->kind, $cohortChannel->name, (int) $cohortChannel->cohort_id]);
        $this->assertSame('program', $programChannel->kind);

        $items = collect($this->as($this->applicantUser)->getJson('/api/v1/my/groups')->assertOk()->json('data.items'));
        $this->assertEqualsCanonicalizing([$cohortChannel->id, $programChannel->id], $items->pluck('id')->all());
        $this->assertFalse($items->firstWhere('id', $cohortChannel->id)['my']['can_leave']);
        $this->say($cohortChannel, $this->applicantUser, ['body' => 'Hi cohort'])->assertCreated();
        $this->as($this->applicantUser)->postJson("/api/v1/my/groups/{$cohortChannel->id}/leave")->assertStatus(422)->assertJsonPath('errors.code', 'channel_locked');

        $this->assertSame(['old' => null, 'new' => 'program'], $this->auditRow('group_member_added')->changes['source']);
        // Joining again changes nothing
        $this->joinCohort($cohort, $this->applicantUser);
        $this->assertSame(2, MessageGroupMember::where('user_id', $this->applicantUser->id)->count());
    }

    public function test_leaving_the_cohort_removes_the_channels_and_the_read_check_closes_the_gap(): void
    {
        $a = $this->cohort();
        $b = $this->cohort();
        $this->joinCohort($a, $this->applicantUser);
        $this->joinCohort($b, $this->applicantUser);
        $channelA = MessageGroup::where('channel_key', 'cohort:'.$a->id)->first();
        $programChannel = MessageGroup::where('channel_key', 'program:'.$this->program->id)->first();

        // Left cohort A, before the event arrives: the read check already says no
        $this->leaveCohort($a, $this->applicantUser, false);
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$channelA->id}")->assertNotFound();
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$programChannel->id}")->assertOk(); // still in cohort B

        // The event closes the row, and the program channel stays (cohort B)
        $this->leaveCohort($a, $this->applicantUser);
        $row = MessageGroupMember::where('group_id', $channelA->id)->where('user_id', $this->applicantUser->id)->first();
        $this->assertSame('left_cohort', $row->left_reason);
        $this->assertNull(MessageGroupMember::where('group_id', $programChannel->id)->where('user_id', $this->applicantUser->id)->first()->left_at);

        // Out of the last cohort of the program: out of the program channel too
        $this->leaveCohort($b, $this->applicantUser);
        $this->assertNotNull(MessageGroupMember::where('group_id', $programChannel->id)->where('user_id', $this->applicantUser->id)->first()->left_at);
        $this->assertSame([], $this->as($this->applicantUser)->getJson('/api/v1/my/groups')->json('data.items'));
        $this->assertSame(['old' => null, 'new' => 'left_cohort'], $this->auditRow('group_member_removed')->changes['reason']);
    }

    public function test_channels_are_made_only_when_the_module_and_automatic_channels_are_on(): void
    {
        MessageGroupSettings::create(['organization_id' => $this->organization->id, 'auto_channels' => false]);
        $cohort = $this->cohort();
        $this->joinCohort($cohort, $this->applicantUser);
        $this->assertSame(0, MessageGroup::count());
        $this->as($this->orgUser)->postJson('/api/v1/groups/channels/sync')->assertStatus(422)->assertJsonPath('errors.code', 'auto_channels_off');

        MessageGroupSettings::where('organization_id', $this->organization->id)->update(['auto_channels' => true]);
        $this->moduleOff('groups');
        $this->joinCohort($cohort, $this->applicantUser);
        $this->assertSame(0, MessageGroup::count());
    }

    public function test_sync_creates_and_fills_channels_and_can_run_again(): void
    {
        $cohort = $this->cohort();
        $second = $this->participant();
        // Members joined while the module was off (no channel yet)
        $this->moduleOff('groups');
        $this->joinCohort($cohort, $this->applicantUser);
        $this->joinCohort($cohort, $second);
        $this->moduleOn('groups');

        $this->as($this->member('viewer'))->postJson('/api/v1/groups/channels/sync')->assertForbidden();
        $this->as($this->orgUser)->postJson('/api/v1/groups/channels/sync')->assertOk()
            ->assertJsonPath('data.channels_created', 2)->assertJsonPath('data.members_added', 4);
        $this->assertSame(['old' => null, 'new' => 4], $this->auditRow('group_channels_synced')->changes['members_added']);

        // Again: nothing to do
        $this->as($this->orgUser)->postJson('/api/v1/groups/channels/sync')->assertOk()
            ->assertJsonPath('data.channels_created', 0)->assertJsonPath('data.members_added', 0)->assertJsonPath('data.members_removed', 0);

        // Someone left while nobody listened: the sync (and the console command) tidies
        $this->leaveCohort($cohort, $second, false);
        $this->artisan('groups:sync-channels', ['--organization' => $this->organization->id])->assertSuccessful();
        $this->assertSame(2, MessageGroupMember::whereNull('left_at')->count());
    }

    public function test_staff_are_added_to_channels_by_hand_and_participants_only_through_cohorts(): void
    {
        $cohort = $this->cohort();
        $this->joinCohort($cohort, $this->applicantUser);
        $channel = MessageGroup::where('channel_key', 'cohort:'.$cohort->id)->first();
        $editor = $this->member('editor');
        $trainer = $this->trainer();

        $this->as($this->orgUser)->postJson("/api/v1/groups/{$channel->id}/members", ['user_ids' => [$this->participant()->id]])->assertStatus(422)->assertJsonPath('errors.code', 'channel_locked');
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$channel->id}/members", ['user_ids' => [$editor->id], 'role' => 'moderator'])->assertCreated();
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$channel->id}/members", ['user_ids' => [$trainer->id]])->assertStatus(422); // a participants channel
        $this->as($this->orgUser)->patchJson("/api/v1/groups/{$channel->id}", ['posting' => 'moderators'])->assertOk();
        $this->say($channel, $editor, ['body' => 'Session moved to Friday'])->assertCreated();
        $this->say($channel, $this->applicantUser, ['body' => 'Ok'])->assertForbidden();

        $participantRow = MessageGroupMember::where('group_id', $channel->id)->where('user_id', $this->applicantUser->id)->first();
        $this->as($this->orgUser)->deleteJson("/api/v1/groups/{$channel->id}/members/{$participantRow->id}")->assertStatus(422)->assertJsonPath('errors.code', 'channel_locked');
        $this->as($this->orgUser)->deleteJson("/api/v1/groups/{$channel->id}")->assertStatus(422)->assertJsonPath('errors.code', 'channel_locked');
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$channel->id}/archive")->assertOk();
    }

    public function test_a_deactivated_or_offboarded_staff_member_loses_staff_groups_at_once_and_by_the_event(): void
    {
        $editor = $this->member('editor');
        $group = $this->group(['audience' => 'staff', 'name' => 'Staff room'], [$editor->id]);
        $this->as($editor)->getJson("/api/v1/my/groups/{$group->id}")->assertOk();

        // The membership ends (deactivated): before any event, the read check already refuses
        OrganizationUserRole::where('user_id', $editor->id)->update(['status' => 'revoked']);
        $this->as($editor->fresh())->getJson("/api/v1/my/groups/{$group->id}")->assertStatus(403); // the gate: access deactivated
        $this->assertNull(\App\Modules\Groups\Support\GroupAccess::liveMembership($group, $editor->fresh()));

        // The access engine's event closes the row
        (new GroupListeners())->accessChanged(new AccessChanged((int) $editor->id, 2, true));
        $row = MessageGroupMember::where('group_id', $group->id)->where('user_id', $editor->id)->first();
        $this->assertSame('access_ended', $row->left_reason);
        $this->assertSame(['old' => null, 'new' => 'access_ended'], $this->auditRow('group_member_removed')->changes['reason']);

        // A role change that keeps the membership changes nothing
        $viewer = $this->member('viewer');
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$viewer->id]])->assertCreated();
        (new GroupListeners())->accessChanged(new AccessChanged((int) $viewer->id, 2, false));
        $this->assertNull(MessageGroupMember::where('group_id', $group->id)->where('user_id', $viewer->id)->first()->left_at);
    }

    public function test_a_group_whose_owner_loses_access_passes_to_the_longest_serving_moderator_else_the_organization_owner(): void
    {
        $owners = fn (MessageGroup $group) => MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->where('role', 'owner')->pluck('user_id')->all();

        // 1. Moderators: the longest-serving one (joined first, not the lowest id) becomes the owner
        $owner = $this->member('editor');
        [$newer, $older] = [$this->member('editor'), $this->member('editor')];
        $group = $this->group(['audience' => 'staff', 'name' => 'Ops'], [$newer->id, $older->id], $owner, [$newer->id, $older->id]);
        MessageGroupMember::where('group_id', $group->id)->where('user_id', $older->id)->update(['joined_at' => now()->subDay()]);
        OrganizationUserRole::where('user_id', $owner->id)->update(['status' => 'revoked']);
        (new GroupListeners())->accessChanged(new AccessChanged((int) $owner->id, 2, true));

        $this->assertSame([(int) $older->id], array_map('intval', $owners($group)));
        $audit = $this->auditRow('group_role_changed');
        $this->assertSame(['old' => 'moderator', 'new' => 'owner'], $audit->changes['role']);
        $this->assertSame(['old' => null, 'new' => 'owner_left'], $audit->changes['reason']);
        $this->assertStringContainsString('You are now an owner of the group "Ops"', $this->noticesFor($older)->last()->text);
        $this->as($older)->getJson("/api/v1/my/groups/{$group->id}")->assertOk()->assertJsonPath('data.my.role', 'owner');

        // 2. No moderator: the organization's owner is added as a member and made the owner
        $lone = $this->member('editor');
        $viewer = $this->member('viewer');
        $quiet = $this->group(['audience' => 'staff', 'name' => 'Quiet'], [$viewer->id], $lone);
        $this->assertNull(MessageGroupMember::where('group_id', $quiet->id)->where('user_id', $this->orgUser->id)->first());
        OrganizationUserRole::where('user_id', $lone->id)->update(['status' => 'revoked']);
        (new GroupListeners())->accessChanged(new AccessChanged((int) $lone->id, 2, true));

        $this->assertSame([(int) $this->orgUser->id], array_map('intval', $owners($quiet)));
        $row = MessageGroupMember::where('group_id', $quiet->id)->where('user_id', $this->orgUser->id)->first();
        $this->assertSame(['staff', 'manual'], [$row->member_type, $row->source]);
        $this->assertSame(['old' => null, 'new' => 'member'], $this->auditRow('group_member_added')->changes['member']);
        $this->assertSame(['old' => 'member', 'new' => 'owner'], $this->auditRow('group_role_changed')->changes['role']);
        $this->assertStringContainsString('You are now an owner of the group "Quiet"', $this->noticesFor($this->orgUser)->last()->text);

        // 3. No event at all (deactivated in bulk): the nightly sync repairs it
        $gone = $this->member('editor');
        $missed = $this->group(['audience' => 'staff', 'name' => 'Missed'], [$viewer->id], $gone);
        OrganizationUserRole::where('user_id', $gone->id)->update(['status' => 'revoked']);
        $this->artisan('groups:sync-channels', ['--organization' => $this->organization->id])->assertSuccessful();
        $this->assertSame([(int) $this->orgUser->id], array_map('intval', $owners($missed)));
        $this->assertSame('access_ended', MessageGroupMember::where('group_id', $missed->id)->where('user_id', $gone->id)->value('left_reason'));
        $this->assertSame(0, app(\App\Modules\Groups\Services\GroupService::class)->repairOwners((int) $this->organization->id)); // nothing left to fix

        // Leaving as the last live owner by hand is still refused
        $this->as($this->orgUser)->postJson("/api/v1/my/groups/{$missed->id}/leave")->assertStatus(422)->assertJsonPath('errors.code', 'last_owner');
    }

    public function test_the_access_changed_listener_is_registered(): void
    {
        $listeners = app('events')->getRawListeners()[AccessChanged::class] ?? [];
        $this->assertNotEmpty(array_filter($listeners, fn ($l) => is_array($l) && $l[0] === GroupListeners::class));
        $cohortListeners = app('events')->getRawListeners()[\App\Modules\Cohorts\Events\CohortMembershipChanged::class] ?? [];
        $this->assertNotEmpty(array_filter($cohortListeners, fn ($l) => is_array($l) && $l[0] === GroupListeners::class));
    }
}
