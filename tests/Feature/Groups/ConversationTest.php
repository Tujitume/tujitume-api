<?php

namespace Tests\Feature\Groups;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Groups\Events\GroupActivity;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupMessage;
use Illuminate\Support\Facades\Event;

/**
 * Members in their groups (/api/v1/my/groups): participants, coaches, trainers and staff alike. Posting, threads,
 * mentions, pins, removal, edits, read receipts, search, mute, leave, announcement-only, live events, limits, and
 * "not found" for everyone who is not a live member.
 */
class ConversationTest extends GroupsTestCase
{
    public function test_members_post_and_read_and_outsiders_get_404(): void
    {
        $coach = $this->coach();
        $group = $this->group(['name' => 'Cohort A'], [$this->applicantUser->id, $coach->id]);

        $sent = $this->say($group, $this->applicantUser, ['body' => 'Hello everyone, see https://example.org/plan'])->assertCreated()
            ->assertJsonPath('data.body', 'Hello everyone, see https://example.org/plan')
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('data.author.id', $this->applicantUser->id);
        Event::assertDispatched(GroupActivity::class, fn ($e) => $e->kind === 'message_posted' && $e->messageId === $sent->json('data.id')
            && ! array_key_exists('body', $e->broadcastWith()) && $e->broadcastOn()->name === 'private-group.'.$group->id);

        $list = $this->as($coach)->getJson('/api/v1/my/groups')->assertOk();
        $this->assertSame($group->id, $list->json('data.items.0.id'));
        $this->assertSame(1, $list->json('data.items.0.my.unread_count'));
        $this->assertSame('coach', $list->json('data.items.0.my.member_type'));
        $this->assertSame('Hello everyone, see https://example.org/plan', $list->json('data.items.0.last_message.preview'));

        $this->as($coach)->getJson("/api/v1/my/groups/{$group->id}")->assertOk()->assertJsonCount(3, 'data.members');
        $this->as($coach)->getJson("/api/v1/my/groups/{$group->id}/messages")->assertOk()->assertJsonCount(1, 'data.items');

        // Not a member: not found, whoever they are
        $other = $this->participant();
        $this->as($other)->getJson("/api/v1/my/groups/{$group->id}")->assertNotFound();
        $this->say($group, $other, ['body' => 'Let me in'])->assertNotFound();
        $this->as($this->member('editor'))->getJson("/api/v1/my/groups/{$group->id}/messages")->assertNotFound();
    }

    public function test_guests_get_401(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $this->getJson("/api/v1/my/groups/{$group->id}")->assertUnauthorized();
        $this->getJson('/api/v1/my/groups')->assertUnauthorized();
    }

    public function test_threads_replies_and_reply_notices(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $root = $this->say($group, $this->applicantUser, ['body' => 'When is the next session?'])->json('data.id');
        $reply = $this->say($group, $this->orgUser, ['body' => 'Thursday at 10', 'parent_id' => $root])->assertCreated()->assertJsonPath('data.parent_id', $root)->json('data.id');
        // A reply to a reply joins the first message's thread
        $this->say($group, $this->applicantUser, ['body' => 'Thanks', 'parent_id' => $reply])->assertCreated()->assertJsonPath('data.parent_id', $root);

        $top = $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}/messages")->json('data.items');
        $this->assertCount(1, $top, 'replies stay in their thread');
        $this->assertSame(2, $top[0]['reply_count']);
        $thread = $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}/messages/{$root}/thread")->assertOk();
        $this->assertSame(['Thursday at 10', 'Thanks'], array_column($thread->json('data.replies'), 'body'));

        $this->assertStringContainsString('replied to your message', $this->noticesFor($this->applicantUser)->last()->text);
        $this->say($group, $this->orgUser, ['body' => 'x', 'parent_id' => 999999])->assertNotFound();
    }

    public function test_mentions_notify_live_members_only_even_when_muted(): void
    {
        $coach = $this->coach();
        $outsider = $this->participant();
        $group = $this->group([], [$this->applicantUser->id, $coach->id]);
        $this->as($coach)->patchJson("/api/v1/my/groups/{$group->id}/membership", ['muted' => true])->assertOk()->assertJsonPath('data.my.muted', true);

        $this->say($group, $this->applicantUser, ['body' => '@Coach please look', 'mentions' => [$coach->id, $outsider->id]])
            ->assertCreated()->assertJsonCount(1, 'data.mentions')->assertJsonPath('data.mentions.0.id', $coach->id);

        $notice = $this->noticesFor($coach)->last();
        $this->assertStringContainsString('mentioned you', $notice->text);
        $this->assertSame('dashboard.businessCoach.groups?group=@'.$group->id, $notice->link);
        $this->assertCount(0, $this->noticesFor($outsider));
    }

    public function test_announcement_only_groups_let_only_moderators_post_and_tell_unmuted_members(): void
    {
        $coach = $this->coach();
        $group = $this->group(['posting' => 'moderators', 'name' => 'News'], [$this->applicantUser->id, $coach->id]);
        $this->as($coach)->patchJson("/api/v1/my/groups/{$group->id}/membership", ['muted' => true, 'hours' => 24])->assertOk();

        $this->say($group, $this->applicantUser, ['body' => 'Can I post?'])->assertForbidden()->assertJsonPath('errors.code', 'announcement_only');
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}")->assertJsonPath('data.my.can_post', false);
        $this->say($group, $this->orgUser, ['body' => 'Applications close Friday'])->assertCreated();

        $this->assertStringContainsString('New announcement in "News"', $this->noticesFor($this->applicantUser)->last()->text);
        $this->assertCount(1, $this->noticesFor($coach), 'muted: only the "added" notice');
    }

    public function test_authors_edit_and_remove_their_messages_and_moderators_remove_and_pin_any(): void
    {
        $coach = $this->coach();
        $group = $this->group([], [$this->applicantUser->id], null, [$coach->id]);
        $id = $this->say($group, $this->applicantUser, ['body' => 'Frist draft'])->json('data.id');

        $this->as($this->applicantUser)->patchJson("/api/v1/my/groups/{$group->id}/messages/{$id}", ['body' => 'First draft'])->assertOk()
            ->assertJsonPath('data.body', 'First draft')->assertJsonPath('data.edited', true);
        $this->as($coach)->patchJson("/api/v1/my/groups/{$group->id}/messages/{$id}", ['body' => 'Hacked'])->assertForbidden();

        // Pins: owners and moderators only
        $this->as($this->applicantUser)->postJson("/api/v1/my/groups/{$group->id}/messages/{$id}/pin")->assertForbidden();
        $this->as($coach)->postJson("/api/v1/my/groups/{$group->id}/messages/{$id}/pin")->assertOk()->assertJsonPath('data.pinned', true);
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}")->assertJsonCount(1, 'data.pinned');
        $this->assertSame(['old' => false, 'new' => true], $this->auditRow('group_message_pinned')->changes['pinned']);
        $this->as($coach)->deleteJson("/api/v1/my/groups/{$group->id}/messages/{$id}/pin")->assertOk()->assertJsonPath('data.pinned', false);

        // A member cannot remove someone else's message; a moderator can
        $ownerMessage = $this->say($group, $this->orgUser, ['body' => 'Owner says'])->json('data.id');
        $this->as($this->applicantUser)->deleteJson("/api/v1/my/groups/{$group->id}/messages/{$ownerMessage}")->assertForbidden();
        $this->as($coach)->deleteJson("/api/v1/my/groups/{$group->id}/messages/{$id}")->assertOk()
            ->assertJsonPath('data.removed', true)->assertJsonPath('data.body', null)->assertJsonPath('data.removed_by_moderator', true);

        $audit = $this->auditRow('group_message_deleted');
        $this->assertSame('moderator', $audit->changes['by']['new']);
        $this->assertStringNotContainsString('First draft', json_encode($audit->changes), 'no message text in the audit');

        // Soft delete: the row stays, shown as removed
        $items = $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}/messages")->json('data.items');
        $removed = collect($items)->firstWhere('id', $id);
        $this->assertTrue($removed['removed']);
        $this->assertNull($removed['body']);
        $this->assertSame('First draft', MessageGroupMessage::find($id)->body, 'kept hidden until the purge wipes it');

        // The author removes their own
        $mine = $this->say($group, $this->applicantUser, ['body' => 'Oops'])->json('data.id');
        $this->as($this->applicantUser)->deleteJson("/api/v1/my/groups/{$group->id}/messages/{$mine}")->assertOk()->assertJsonPath('data.removed_by_moderator', false);
        Event::assertDispatched(GroupActivity::class, fn ($e) => $e->kind === 'message_removed' && $e->messageId === $mine);
    }

    public function test_staff_with_messaging_edit_moderate_the_groups_they_are_in(): void
    {
        $editor = $this->member('editor');
        $group = $this->group([], [$this->applicantUser->id, $editor->id]);
        $id = $this->say($group, $this->applicantUser, ['body' => 'Spam'])->json('data.id');
        $this->as($editor)->deleteJson("/api/v1/my/groups/{$group->id}/messages/{$id}")->assertOk();

        $viewer = $this->member('viewer');
        $this->as($this->orgUser)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$viewer->id]])->assertCreated();
        $other = $this->say($group, $this->applicantUser, ['body' => 'More'])->json('data.id');
        $this->as($viewer)->deleteJson("/api/v1/my/groups/{$group->id}/messages/{$other}")->assertForbidden();
    }

    public function test_read_receipts_unread_counts_and_who_read(): void
    {
        $coach = $this->coach();
        $group = $this->group([], [$this->applicantUser->id, $coach->id]);
        $id = $this->say($group, $this->applicantUser, ['body' => 'Report attached'])->json('data.id');

        $this->as($coach)->getJson('/api/v1/my/groups')->assertJsonPath('data.unread_total', 1);
        $this->as($coach)->postJson("/api/v1/my/groups/{$group->id}/read", ['message_id' => $id])->assertOk()->assertJsonPath('data.last_read_message_id', $id);
        $this->as($coach)->getJson('/api/v1/my/groups')->assertJsonPath('data.items.0.my.unread_count', 0);
        Event::assertDispatched(GroupActivity::class, fn ($e) => $e->kind === 'read' && $e->userId === $coach->id && $e->messageId === $id);

        $message = collect($this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}/messages")->json('data.items'))->firstWhere('id', $id);
        $this->assertSame(1, $message['read_count']);
        $reads = $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}/messages/{$id}/reads")->assertOk();
        $this->assertSame([$coach->id], array_column($reads->json('data.read'), 'id'));
        $this->assertSame(1, $reads->json('data.not_read_count'), 'the owner has not read it');
        // Only the author and moderators see who read
        $this->as($coach)->getJson("/api/v1/my/groups/{$group->id}/messages/{$id}/reads")->assertForbidden();
        $this->as($this->orgUser)->getJson("/api/v1/my/groups/{$group->id}/messages/{$id}/reads")->assertOk();

        // Reading never moves back
        $this->as($coach)->postJson("/api/v1/my/groups/{$group->id}/read", ['message_id' => 1])->assertJsonPath('data.last_read_message_id', $id);
    }

    public function test_search_finds_messages_only_in_my_live_groups(): void
    {
        $mine = $this->group(['name' => 'Mine'], [$this->applicantUser->id]);
        $notMine = $this->group(['name' => 'Not mine']);
        $this->say($mine, $this->orgUser, ['body' => 'The budget template is in the library'])->assertCreated();
        $this->say($notMine, $this->orgUser, ['body' => 'Secret budget talk'])->assertCreated();

        $hits = $this->as($this->applicantUser)->getJson('/api/v1/my/groups/search?q=budget')->assertOk()->json('data.items');
        $this->assertCount(1, $hits);
        $this->assertSame('Mine', $hits[0]['group']['name']);
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$mine->id}/messages?q=template")->assertJsonCount(1, 'data.items');
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$mine->id}/messages?q=nothing")->assertJsonCount(0, 'data.items');
        $this->as($this->applicantUser)->getJson('/api/v1/my/groups/search?q=b')->assertStatus(422);
    }

    public function test_mute_and_leave(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $this->as($this->applicantUser)->patchJson("/api/v1/my/groups/{$group->id}/membership", ['muted' => true, 'hours' => 8])->assertOk()->assertJsonPath('data.my.muted', true);
        $this->say($group, $this->orgUser, ['body' => 'Hello'])->assertCreated();
        $this->as($this->applicantUser)->getJson('/api/v1/my/groups')->assertJsonPath('data.unread_total', 0)->assertJsonPath('data.items.0.my.unread_count', 1);
        $this->as($this->applicantUser)->patchJson("/api/v1/my/groups/{$group->id}/membership", ['muted' => false])->assertJsonPath('data.my.muted', false);
        $this->as($this->applicantUser)->patchJson("/api/v1/my/groups/{$group->id}/membership", ['muted' => true, 'hours' => 5])->assertStatus(422);

        // The last owner cannot leave; a member can
        $this->as($this->orgUser)->postJson("/api/v1/my/groups/{$group->id}/leave")->assertStatus(422)->assertJsonPath('errors.code', 'last_owner');
        $this->as($this->applicantUser)->postJson("/api/v1/my/groups/{$group->id}/leave")->assertOk();
        $this->assertSame('left', MessageGroupMember::where('user_id', $this->applicantUser->id)->first()->left_reason);
        $this->as($this->applicantUser)->getJson("/api/v1/my/groups/{$group->id}")->assertNotFound();
    }

    public function test_limits_validation_and_typing(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $this->say($group, $this->applicantUser, ['body' => ''])->assertStatus(422)->assertJsonPath('errors.code', 'invalid');
        $this->say($group, $this->applicantUser, ['body' => '   '])->assertStatus(422);
        $this->say($group, $this->applicantUser, ['body' => str_repeat('a', 4001)])->assertStatus(422);
        $this->say($group, $this->applicantUser, ['body' => str_repeat('a', 4000)])->assertCreated();
        $this->say($group, $this->applicantUser, ['body' => 'x', 'attachment_ids' => [12345]])->assertNotFound();

        $this->as($this->applicantUser)->postJson("/api/v1/my/groups/{$group->id}/typing")->assertOk();
        Event::assertDispatched(GroupActivity::class, fn ($e) => $e->kind === 'typing' && $e->userId === $this->applicantUser->id);
    }

    public function test_posting_is_rate_limited(): void
    {
        config(['groups_module.posts_per_minute' => 3]);
        $group = $this->group([], [$this->applicantUser->id]);
        foreach (range(1, 3) as $i) {
            $this->say($group, $this->applicantUser, ['body' => "Message {$i}"])->assertCreated();
        }
        $this->say($group, $this->applicantUser, ['body' => 'One too many'])->assertStatus(429);
    }

    public function test_phone_numbers_and_emails_are_hidden_like_one_to_one_messages_except_in_staff_only_groups(): void
    {
        $text = 'Call me on +254 712 345 678 or mail jane.doe@example.com before the 12th';
        $group = $this->group(['name' => 'Cohort A'], [$this->applicantUser->id]);

        // Participants' groups: the same rule as one-to-one messages (one shared helper), on posting and editing
        $id = $this->say($group, $this->applicantUser, ['body' => $text])->assertCreated()
            ->assertJsonPath('data.body', 'Call me on *** or mail *** before the 12th')->json('data.id');
        $this->as($this->applicantUser)->postJson('/api/v1/messages', ['to_id' => $this->orgUser->id, 'msg' => $text]);
        $this->assertSame(\App\Models\Communication\Messages::where('from_id', $this->applicantUser->id)->latest('id')->value('msg'), MessageGroupMessage::find($id)->body);
        $this->as($this->applicantUser)->patchJson("/api/v1/my/groups/{$group->id}/messages/{$id}", ['body' => 'New number 0712345678'])->assertOk()
            ->assertJsonPath('data.body', 'New number ***');
        $this->as($this->orgUser)->getJson("/api/v1/my/groups/{$group->id}/messages?q=0712")->assertJsonCount(0, 'data.items'); // nothing to search for

        // A staff-only group (only the organization's team) keeps them
        $editor = $this->member('editor');
        $staff = $this->group(['audience' => 'staff', 'name' => 'Team'], [$editor->id]);
        $kept = $this->say($staff, $editor, ['body' => $text])->assertCreated()->assertJsonPath('data.body', $text)->json('data.id');

        // Opening it to others hides them in its history first; the audit keeps only the count
        $this->as($this->orgUser)->patchJson("/api/v1/groups/{$staff->id}", ['audience' => 'mixed'])->assertOk();
        $this->assertSame('Call me on *** or mail *** before the 12th', MessageGroupMessage::find($kept)->body);
        $this->assertSame(['old' => null, 'new' => 1], $this->auditRow('group_updated')->changes['contacts_hidden']);
        $this->assertStringNotContainsString('jane.doe', OrganizationAuditLog::all()->toJson());
        $this->say($staff, $editor, ['body' => 'jane.doe@example.com'])->assertJsonPath('data.body', '***');
    }

    public function test_no_message_text_reaches_the_audit_log_or_broadcasts(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $id = $this->say($group, $this->applicantUser, ['body' => 'My private phone story'])->json('data.id');
        $this->as($this->applicantUser)->deleteJson("/api/v1/my/groups/{$group->id}/messages/{$id}")->assertOk();

        $this->assertStringNotContainsString('phone story', OrganizationAuditLog::all()->toJson());
        Event::assertDispatched(GroupActivity::class, fn ($e) => ! str_contains(json_encode($e->broadcastWith()), 'phone story'));
        Event::assertNotDispatched(GroupActivity::class, fn ($e) => str_contains(json_encode($e->broadcastWith()), 'phone story'));
    }

    public function test_the_live_channel_is_authorized_by_membership(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        // routes/channels.php registers its channels on the broadcaster in use (the null one in tests)
        $broadcaster = app(\Illuminate\Broadcasting\BroadcastManager::class)->connection();
        require base_path('routes/channels.php');
        $authorize = function ($user) use ($group, $broadcaster) {
            $channels = (new \ReflectionProperty(\Illuminate\Broadcasting\Broadcasters\Broadcaster::class, 'channels'));
            $callback = $channels->getValue($broadcaster)['group.{groupId}'] ?? null;

            return $callback ? (bool) $callback($user, $group->id) : null;
        };
        $this->assertTrue($authorize($this->applicantUser));
        $this->assertFalse($authorize($this->participant()));
        $this->as($this->orgUser)->deleteJson("/api/v1/groups/{$group->id}/members/".MessageGroupMember::where('user_id', $this->applicantUser->id)->value('id'))->assertOk();
        $this->assertFalse($authorize($this->applicantUser->fresh()));
    }
}
