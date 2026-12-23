<?php

namespace Tests\Feature\Mentorship;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Modules\Mentorship\Support\MentorshipModule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Meetings\MeetingsTestCase;

/**
 * Mentorship milestones (Phase 10C): the meetings and mentorship modules on for the fixture organization, the
 * fixture application awarded (KES 10,000, locked plan), and a Business Coach (coach) who accepted the program's round.
 * Time is Monday 2027-01-04 08:00 UTC (MeetingsTestCase); the coach's Office Hours are set by officeHours().
 */
abstract class MentorshipTestCase extends MeetingsTestCase
{
    protected User $coach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->moduleOn('mentorship');
        MentorshipModule::forget();
        Cache::flush();
        $this->application->update(['status' => 'awarded', 'total_amount_requested' => 10000, 'planning_mode' => 'locked', 'funding_setup_status' => 'not_started']);
        $this->coach = $this->coachOf($this->program);
    }

    /** A person who accepted (or was invited to) one of the program's rounds as a Business Coach */
    protected function coachOf(Program $program, int $type = 6, string $status = 'accepted', string $kind = 'external'): User
    {
        $user = $this->person('Africa/Nairobi', $type);
        $round = ProgramRound::where('program_id', $program->id)->first()
            ?? ProgramRound::factory()->create(['program_id' => $program->id, 'round_number' => 1, 'status' => 'published']);
        RoundReviewer::create(['round_id' => $round->id, 'user_id' => $user->id, 'acceptance_status' => $status, 'reviewer_type' => $kind]);

        return $user;
    }

    protected function templatesUrl(?int $applicationId = null): string
    {
        return '/api/v1/programs/applications/'.($applicationId ?? $this->application->id).'/milestones/templates';
    }

    protected function mentorshipData(array $overrides = []): array
    {
        return array_merge([
            'milestone_type' => 'mentorship',
            'title' => 'Bookkeeping coaching',
            'description' => 'Sessions on keeping the books',
            'expected_outcomes' => 'Monthly books kept',
            'coach_user_id' => $this->coach->id,
            'sessions_required' => 2,
            'session_minutes' => 60,
            'session_format' => 'one_to_one',
            'session_place' => 'online',
            'completion_questions' => [
                ['question' => 'What did you learn?', 'type' => 'long_answer', 'required' => true],
                ['question' => 'One change you made', 'type' => 'short_answer', 'required' => false],
            ],
        ], $overrides);
    }

    protected function fundingData(array $overrides = []): array
    {
        return array_merge(['title' => 'Equipment', 'description' => 'Buy tools', 'amount' => 5000], $overrides);
    }

    protected function addMilestone(array $data, ?User $as = null): TestResponse
    {
        return $this->as($as ?? $this->orgUser)->postJson($this->templatesUrl(), $data);
    }

    protected function mentorship(array $overrides = []): ProgramMilestone
    {
        $id = $this->addMilestone($this->mentorshipData($overrides))->assertCreated()->json('data.id');

        return ProgramMilestone::findOrFail($id);
    }

    protected function funding(array $overrides = []): ProgramMilestone
    {
        $id = $this->addMilestone($this->fundingData($overrides))->assertCreated()->json('data.id');

        return ProgramMilestone::findOrFail($id);
    }

    protected function activate(?User $as = null): TestResponse
    {
        return $this->as($as ?? $this->orgUser)->postJson('/api/v1/programs/applications/'.$this->application->id.'/milestones/activate');
    }

    /** A past session of the milestone, already marked (attended or missed), hosted by $host (the coach by default) */
    protected function pastSession(ProgramMilestone $milestone, string $attendance = 'attended', ?User $host = null, string $date = '2027-01-01'): Meeting
    {
        $rows = app(\App\Modules\Meetings\Services\MeetingService::class)->book([
            'host' => $host ?? $this->coach, 'invitees' => [$this->applicantUser], 'booked_by' => $this->applicantUser,
            'date' => $date, 'time' => '10:00', 'timezone' => 'Africa/Nairobi', 'duration_minutes' => 60, 'title' => 'Mentorship session',
            'place_type' => 'online', 'link' => 'https://meet.example.com/coach', 'linkable_type' => MentorshipModule::LINKABLE,
            'linkable_id' => $milestone->id, 'status' => 'accepted', 'checks' => false, 'notify' => false,
        ]);
        $row = Meeting::findOrFail($rows->first()->id);
        if ($attendance !== 'none') {
            $row->forceFill(['attendance' => $attendance, 'attendance_marked_at' => now(), 'attendance_marked_by' => ($host ?? $this->coach)->id])->save();
        }

        return $row;
    }

    protected function book(User $host, array $invitees, array $data = []): Collection
    {
        return parent::book($host, $invitees, $data);
    }

    protected function bookSession(ProgramMilestone $milestone, array $data = [], ?User $as = null): TestResponse
    {
        return $this->as($as ?? $this->applicantUser)->postJson("/api/v1/my/mentorship/milestones/{$milestone->id}/sessions", $data + [
            'date' => '2027-01-05', 'time' => '10:00', 'timezone' => 'Africa/Nairobi',
        ]);
    }

    protected function audit(string $action): array
    {
        return DB::table('organization_audit_logs')->where('action', $action)->orderBy('id')->get()
            ->map(fn ($row) => (array) $row + ['changes_array' => json_decode((string) $row->changes, true)])->all();
    }
}
