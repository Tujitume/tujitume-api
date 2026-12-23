<?php

namespace Tests\Feature\Calendar;

use App\Models\Programs\Rounds\ProgramRound;
use App\Modules\Calendar\Support\RoundActivity;

/**
 * A round's activity type (guide section 4): every existing round is an application form, the field appears in the
 * existing round responses only while the module is on, and it is set through the module's endpoint (rounds.edit).
 */
class RoundActivityTest extends CalendarTestCase
{
    public function test_existing_rounds_are_application_forms_and_the_field_shows_only_while_the_module_is_on(): void
    {
        $this->assertSame('application_form', ProgramRound::find($this->round->id)->getAttributes()['activity_type']);

        $this->moduleOff('calendar');
        RoundActivity::forget();
        $off = $this->as($this->orgUser)->getJson("/api/v1/programs/rounds/{$this->round->id}")->assertOk()->json('data');
        $this->assertArrayNotHasKey('activity_type', $off, 'module off: the round response is exactly as before');
        $this->assertArrayNotHasKey('activity_type', ProgramRound::find($this->round->id)->toArray());

        $this->moduleOn('calendar');
        RoundActivity::forget();
        $this->getJson("/api/v1/programs/rounds/{$this->round->id}")->assertOk()->assertJsonPath('data.activity_type', 'application_form');
    }

    public function test_the_activity_type_is_set_with_rounds_edit_and_audited(): void
    {
        $this->as($this->orgUser)->getJson("/api/v1/calendar/rounds/{$this->round->id}/activity")->assertOk()
            ->assertJsonPath('data.activity_type', 'application_form')->assertJsonPath('data.has_sessions', false)->assertJsonCount(14, 'data.types');

        $this->putJson("/api/v1/calendar/rounds/{$this->round->id}/activity", ['activity_type' => 'teleport'])->assertUnprocessable()->assertJsonValidationErrors(['activity_type']);
        $this->putJson("/api/v1/calendar/rounds/{$this->round->id}/activity", ['activity_type' => 'interview'])->assertOk()
            ->assertJsonPath('data.activity_type', 'interview')->assertJsonPath('data.has_sessions', true)->assertJsonPath('data.publish_needs_questions', true);
        $log = $this->auditRow('round_activity_changed');
        $this->assertSame('program_round', $log->subject_type);
        $this->assertSame(['old' => 'application_form', 'new' => 'interview'], $log->changes['activity_type']);

        // A session linked to the round shows on its activity page
        $session = $this->createSession(['title' => 'Interviews day 1', 'activity_type' => 'interview', 'round_id' => $this->round->id, 'program_id' => null]);
        $this->assertSame((int) $this->program->id, (int) $session->program_id, 'the round places the session in its program');
        $this->getJson("/api/v1/calendar/rounds/{$this->round->id}/activity")->assertOk()->assertJsonPath('data.sessions.0.id', $session->id);

        // Today's round endpoints keep working and gain the field
        $this->getJson("/api/v1/programs/rounds/{$this->round->id}")->assertOk()->assertJsonPath('data.activity_type', 'interview');

        $this->as($this->member('viewer'))->getJson("/api/v1/calendar/rounds/{$this->round->id}/activity")->assertOk();
        $this->putJson("/api/v1/calendar/rounds/{$this->round->id}/activity", ['activity_type' => 'training'])->assertForbidden();
        $this->as($this->member('editor'))->putJson("/api/v1/calendar/rounds/{$this->round->id}/activity", ['activity_type' => 'training'])->assertOk();

        [$otherOwner, $otherOrg] = $this->otherOrganization();
        $this->moduleOn('calendar', $otherOrg);
        $this->as($otherOwner)->getJson("/api/v1/calendar/rounds/{$this->round->id}/activity")->assertNotFound();
        $this->putJson("/api/v1/calendar/rounds/{$this->round->id}/activity", ['activity_type' => 'workshop'])->assertNotFound();
        $this->assertSame('training', ProgramRound::find($this->round->id)->getAttributes()['activity_type']);
    }

    public function test_the_old_round_update_endpoint_cannot_set_the_type(): void
    {
        $this->as($this->orgUser)->putJson("/api/v1/calendar/rounds/{$this->round->id}/activity", ['activity_type' => 'workshop'])->assertOk();
        $this->patchJson("/api/v1/programs/rounds/{$this->round->id}", ['round_name' => $this->round->round_name ?: 'Round 1', 'activity_type' => 'pitch_session']);
        $this->assertSame('workshop', ProgramRound::find($this->round->id)->getAttributes()['activity_type']);
    }
}
