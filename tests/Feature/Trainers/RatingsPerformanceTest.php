<?php

namespace Tests\Feature\Trainers;

use App\Models\Auth\User;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Models\TrainerRating;
use App\Modules\Trainers\Support\TrainerSessions;
use Illuminate\Support\Facades\DB;

/**
 * Participants rate the trainers of sessions they attended; staff see counts always and the average and comments
 * (never names) only from 3 ratings up; performance history; the session schedule read from the Calendar module;
 * the deliverable reminders.
 */
class RatingsPerformanceTest extends TrainersTestCase
{
    private function participant(): User
    {
        return User::factory()->create(['user_type_id' => 1]);
    }

    public function test_only_participants_who_attended_rate_once_per_session(): void
    {
        $trainer = $this->externalTrainer();
        $present = $this->participant();
        $absent = $this->participant();
        $this->sessions = [501 => ['facilitator' => (int) $trainer->user_id, 'attendance' => [$present->id => 'present', $absent->id => 'absent'], 'program_id' => (int) $this->program->id]];

        $this->as($present)->getJson('/api/v1/my/trainer-ratings?session_id=501')->assertOk()
            ->assertJsonPath('data.trainers.0.id', (int) $trainer->id)->assertJsonPath('data.trainers.0.my_rating', null);
        $this->as($present)->postJson('/api/v1/my/trainer-ratings', ['session_id' => 501, 'trainer_id' => $trainer->id, 'rating' => 4, 'comment' => 'Clear examples'])
            ->assertCreated()->assertJsonPath('data.rating', 4);
        $this->assertSame(['old' => null, 'new' => 4], $this->auditChanges('trainer_rated')['rating']);
        $this->assertStringNotContainsString('Clear examples', (string) $this->auditRow('trainer_rated')->changes, 'the comment is never audited');

        // Again: the rating changes, no second row
        $this->as($present)->postJson('/api/v1/my/trainer-ratings', ['session_id' => 501, 'trainer_id' => $trainer->id, 'rating' => 5])->assertOk();
        $this->assertSame(1, TrainerRating::count());
        $this->assertSame(5, (int) TrainerRating::value('rating'));
        $this->as($present)->getJson('/api/v1/my/trainer-ratings')->assertJsonPath('data.items.0.rating', 5);

        $this->as($absent)->postJson('/api/v1/my/trainer-ratings', ['session_id' => 501, 'trainer_id' => $trainer->id, 'rating' => 1])
            ->assertForbidden()->assertJsonPath('errors.code', 'not_attended');
        $this->as($absent)->getJson('/api/v1/my/trainer-ratings?session_id=501')->assertForbidden();
        $this->as($present)->postJson('/api/v1/my/trainer-ratings', ['session_id' => 999, 'trainer_id' => $trainer->id, 'rating' => 3])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_facilitator');
        $this->as($present)->postJson('/api/v1/my/trainer-ratings', ['session_id' => 501, 'trainer_id' => $trainer->id, 'rating' => 6])
            ->assertStatus(422)->assertJsonValidationErrors(['rating']);
        $this->as($present)->getJson('/api/v1/my/trainer-ratings?session_id=999')->assertNotFound();

        // The module off for the organization: not found
        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'trainers', false, null);
        $this->as($present)->postJson('/api/v1/my/trainer-ratings', ['session_id' => 501, 'trainer_id' => $trainer->id, 'rating' => 2])->assertNotFound();
    }

    public function test_staff_see_the_average_and_anonymous_comments_only_from_three_ratings(): void
    {
        $trainer = $this->externalTrainer();
        $people = [$this->participant(), $this->participant(), $this->participant()];
        $attendance = [];
        foreach ($people as $p) {
            $attendance[$p->id] = 'present';
        }
        $this->sessions = [601 => ['facilitator' => (int) $trainer->user_id, 'attendance' => $attendance, 'program_id' => (int) $this->program->id]];
        $url = "/api/v1/trainers/{$trainer->id}/ratings";

        $this->as($people[0])->postJson('/api/v1/my/trainer-ratings', ['session_id' => 601, 'trainer_id' => $trainer->id, 'rating' => 5, 'comment' => 'Great'])->assertCreated();
        $this->as($people[1])->postJson('/api/v1/my/trainer-ratings', ['session_id' => 601, 'trainer_id' => $trainer->id, 'rating' => 3])->assertCreated();
        $this->as($this->member('viewer'))->getJson($url)->assertOk()
            ->assertJsonPath('data.count', 2)->assertJsonPath('data.average', null)->assertJsonPath('data.comments', [])->assertJsonPath('data.distribution.5', null);
        $this->assertNull($this->as($this->orgUser)->getJson('/api/v1/trainers')->json('data.items.0.average_rating'));

        $this->as($people[2])->postJson('/api/v1/my/trainer-ratings', ['session_id' => 601, 'trainer_id' => $trainer->id, 'rating' => 4, 'comment' => 'Useful'])->assertCreated();
        $data = $this->as($this->member('viewer'))->getJson($url)->assertOk()->json('data');
        $this->assertSame(3, $data['count']);
        $this->assertEquals(4.0, $data['average']);
        $this->assertSame(['Useful', 'Great'], array_column($data['comments'], 'comment'));
        $this->assertSame(1, $data['distribution']['5']);
        $json = json_encode($data);
        foreach ($people as $p) {
            $this->assertStringNotContainsString('"rater_user_id"', $json);
            $this->assertStringNotContainsString((string) $p->email, $json);
        }
        $this->assertEquals(4.0, $this->as($this->orgUser)->getJson('/api/v1/trainers')->json('data.items.0.average_rating'));

        // A trainer cannot rate themselves
        $this->as($trainer->user)->postJson('/api/v1/my/trainer-ratings', ['session_id' => 601, 'trainer_id' => $trainer->id, 'rating' => 5])
            ->assertStatus(422)->assertJsonPath('errors.code', 'self_rating');
    }

    public function test_performance_history_and_the_session_schedule(): void
    {
        $trainer = $this->externalTrainer();
        $a = $this->participant();
        $b = $this->participant();
        $this->sessions = [
            701 => ['facilitator' => (int) $trainer->user_id, 'attendance' => [$a->id => 'present', $b->id => 'absent'], 'program_id' => (int) $this->program->id],
            702 => ['facilitator' => (int) $trainer->user_id, 'attendance' => [$a->id => 'late', $b->id => 'present'], 'program_id' => (int) $this->program->id],
            703 => ['facilitator' => (int) $trainer->user_id, 'attendance' => [], 'status' => 'scheduled', 'program_id' => (int) $this->program->id],
        ];
        TrainerDeliverable::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'title' => 'On time',
            'due_on' => now()->toDateString(), 'status' => 'accepted', 'submitted_at' => now()->subDay()]);
        TrainerDeliverable::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'title' => 'Late',
            'due_on' => now()->subDays(5)->toDateString(), 'status' => 'accepted', 'submitted_at' => now()->subDay()]);
        TrainerDeliverable::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'title' => 'Overdue',
            'due_on' => now()->subDays(2)->toDateString(), 'status' => 'pending']);

        $sessions = $this->as($this->orgUser)->getJson("/api/v1/trainers/{$trainer->id}/sessions")->assertOk()->json('data.items');
        $this->assertCount(3, $sessions);
        $this->assertSame(['attended' => 1, 'absent' => 1, 'total' => 2, 'rate' => 0.5], $sessions[0]['attendance']);

        $p = $this->as($this->member('viewer'))->getJson("/api/v1/trainers/{$trainer->id}/performance")->assertOk()->json('data');
        $this->assertSame(2, $p['sessions_delivered']);
        $this->assertSame(1, $p['sessions_upcoming']);
        $this->assertEquals(0.75, $p['attendance_rate']);
        $this->assertSame(['total' => 3, 'accepted' => 2, 'on_time' => 1, 'late' => 1, 'overdue' => 1, 'waiting_review' => 0, 'on_time_rate' => 0.5], $p['deliverables']);
        $this->assertSame((int) $this->program->id, $p['by_program'][0]['program']['id']);
        $this->assertSame(2, $p['by_program'][0]['sessions_delivered']);

        // The trainer sees their own schedule and performance (never comments)
        $mine = $this->as($trainer->user)->getJson("/api/v1/my/trainer/{$trainer->id}")->assertOk()->json('data');
        $this->assertCount(3, $mine['sessions']);
        $this->assertSame([], $mine['performance']['ratings']['comments']);
    }

    public function test_the_calendar_adapter_reads_the_calendar_modules_sessions_and_attendance(): void
    {
        if (! class_exists(TrainerSessions::DIRECTORY) || ! \Illuminate\Support\Facades\Schema::hasTable('calendar_sessions')) {
            $this->markTestSkipped('The Calendar module is not installed.');
        }
        $trainer = $this->externalTrainer();
        $a = $this->participant();
        $b = $this->participant();
        $row = fn (array $over) => array_merge([
            'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'activity_type' => 'training', 'title' => 'Bookkeeping',
            'starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(3)->addHours(2), 'duration_minutes' => 120, 'timezone' => 'Africa/Nairobi',
            'facilitator_kind' => 'provider', 'facilitator_user_id' => $trainer->user_id, 'status' => 'completed', 'uid' => uniqid('s', true),
            'checkin_nonce' => 'n', 'created_at' => now(), 'updated_at' => now(),
        ], $over);
        $held = DB::table('calendar_sessions')->insertGetId($row([]));
        DB::table('calendar_sessions')->insertGetId($row(['status' => 'draft', 'title' => 'Not published']));
        foreach ([[$a->id, 'present'], [$b->id, 'absent']] as [$userId, $status]) {
            DB::table('calendar_session_attendees')->insert(['session_id' => $held, 'organization_id' => $this->organization->id, 'user_id' => $userId,
                'source' => 'user', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }

        $real = new TrainerSessions();
        $sessions = $real->forFacilitator((int) $trainer->user_id, (int) $this->organization->id);
        $this->assertSame(['Bookkeeping'], array_column($sessions, 'title'), 'drafts are left out');
        $this->assertTrue($sessions[0]['delivered']);
        $this->assertSame(['attended' => 1, 'absent' => 1, 'total' => 2, 'rate' => 0.5], $real->attendanceSummary($held));
        $this->assertTrue($real->attended($held, (int) $a->id));
        $this->assertFalse($real->attended($held, (int) $b->id));
        $this->assertSame((int) $trainer->user_id, $real->session($held)['facilitator_user_id']);
    }

    public function test_deliverable_reminders_go_once(): void
    {
        $trainer = $this->externalTrainer();
        $soon = TrainerDeliverable::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'title' => 'Report',
            'due_on' => now()->addDay()->toDateString(), 'status' => 'pending']);
        TrainerDeliverable::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'title' => 'Later',
            'due_on' => now()->addDays(10)->toDateString(), 'status' => 'pending']);
        TrainerDeliverable::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'title' => 'Done',
            'due_on' => now()->addDay()->toDateString(), 'status' => 'accepted']);

        $this->artisan('trainers:deliverable-reminders')->expectsOutput('Reminders sent: 1')->assertExitCode(0);
        $this->artisan('trainers:deliverable-reminders')->expectsOutput('Reminders sent: 0')->assertExitCode(0);
        $this->assertNotNull($soon->fresh()->reminded_at);
        $this->assertSame(1, DB::table('notifications')->where('receiver_id', $trainer->user_id)->where('text', 'like', 'Reminder:%')->count());

        $this->moduleOff('trainers');
        $this->artisan('trainers:deliverable-reminders')->expectsOutput('The trainers module is off.')->assertExitCode(0);
    }
}
