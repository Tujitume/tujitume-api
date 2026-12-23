<?php

namespace Tests\Feature\Groups;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupMessage;
use App\Modules\Groups\Models\MessageGroupSettings;
use App\Modules\Groups\Services\RetentionPurge;

/**
 * The retention policy (Q-06): messages are kept retention_months (default 24) after the later of their posting and
 * the program's end; removed bodies are wiped after 30 days; deleted groups purged after 30 days. Idempotent, audited
 * with counts only.
 */
class RetentionTest extends GroupsTestCase
{
    private function message(MessageGroup $group, string $body, string $age): MessageGroupMessage
    {
        $message = MessageGroupMessage::create(['group_id' => $group->id, 'organization_id' => $group->organization_id, 'user_id' => $this->orgUser->id, 'body' => $body]);
        $message->forceFill(['created_at' => now()->sub(\Carbon\CarbonInterval::make($age)), 'updated_at' => now()])->saveQuietly();

        return $message;
    }

    public function test_messages_older_than_the_retention_are_deleted_once(): void
    {
        $group = $this->group(['name' => 'Old talk']);
        $old = $this->message($group, 'From long ago', '25 months');
        $recent = $this->message($group, 'Last year', '11 months');

        $totals = app(RetentionPurge::class)->run();
        $this->assertSame(1, $totals['messages']);
        $this->assertNull(MessageGroupMessage::find($old->id));
        $this->assertNotNull(MessageGroupMessage::find($recent->id));
        $audit = OrganizationAuditLog::where('action', 'group_purged')->firstOrFail();
        $this->assertSame(['old' => null, 'new' => 1], $audit->changes['messages']);
        $this->assertStringNotContainsString('long ago', json_encode($audit->changes));

        // Again: nothing more, no new audit entry
        $this->assertSame(0, app(RetentionPurge::class)->run()['messages']);
        $this->assertSame(1, OrganizationAuditLog::where('action', 'group_purged')->count());
    }

    public function test_the_organization_chooses_6_to_60_months(): void
    {
        MessageGroupSettings::create(['organization_id' => $this->organization->id, 'retention_months' => 6]);
        $group = $this->group();
        $this->message($group, 'Seven months', '7 months');
        $this->message($group, 'Five months', '5 months');
        $this->artisan('groups:purge')->assertSuccessful();
        $this->assertSame(['Five months'], MessageGroupMessage::pluck('body')->all());
    }

    public function test_messages_of_a_running_program_wait_for_its_end(): void
    {
        $cohort = $this->cohort(['ends_on' => now()->subMonths(10)->toDateString()]);
        $group = $this->group(['program_id' => $this->program->id]);
        $this->message($group, 'Posted 30 months ago', '30 months');

        // The program (its last cohort) ended 10 months ago: kept until 24 months after that
        app(RetentionPurge::class)->run();
        $this->assertSame(1, MessageGroupMessage::count());

        // A cohort with no end date: the program has not ended
        $cohort->update(['ends_on' => null]);
        app(RetentionPurge::class)->run();
        $this->assertSame(1, MessageGroupMessage::count());

        $cohort->update(['ends_on' => now()->subMonths(25)->toDateString()]);
        app(RetentionPurge::class)->run();
        $this->assertSame(0, MessageGroupMessage::count());
    }

    public function test_removed_bodies_are_wiped_after_30_days_and_deleted_groups_purged(): void
    {
        $group = $this->group([], [$this->applicantUser->id]);
        $removed = $this->message($group, 'Rude words', '1 day');
        $removed->update(['removed_at' => now()->subDays(31), 'removed_by' => $this->orgUser->id]);
        $fresh = $this->message($group, 'Removed yesterday', '1 day');
        $fresh->update(['removed_at' => now()->subDay(), 'removed_by' => $this->orgUser->id]);

        $doomed = $this->group(['name' => 'Gone']);
        $this->message($doomed, 'In a deleted group', '1 day');
        $doomed->delete();
        $doomed->forceFill(['deleted_at' => now()->subDays(31)])->saveQuietly();

        $totals = app(RetentionPurge::class)->run();
        $this->assertSame(1, $totals['bodies_wiped']);
        $this->assertNull($removed->fresh()->body);
        $this->assertSame('Removed yesterday', $fresh->fresh()->body);
        $this->assertSame(1, $totals['groups']);
        $this->assertNull(MessageGroup::withTrashed()->find($doomed->id));
        $this->assertSame(0, MessageGroupMember::where('group_id', $doomed->id)->count());
        $this->assertSame(['old' => null, 'new' => 'group_deleted'], OrganizationAuditLog::where('action', 'group_purged')->where('subject_id', $doomed->id)->first()->changes['reason']);

        $again = app(RetentionPurge::class)->run();
        $this->assertSame([0, 0, 0], [$again['messages'], $again['bodies_wiped'], $again['groups']]);
    }

    public function test_the_purge_is_scheduled_daily(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e->command, 'groups:purge')));
        $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e->command, 'groups:sync-channels')));
    }
}
