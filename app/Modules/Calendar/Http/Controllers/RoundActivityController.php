<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Services\AttendeeService;
use App\Modules\Calendar\Support\ActivityTypes;
use App\Modules\Calendar\Support\CoachLimit;
use App\Modules\Calendar\Support\RoundActivity;
use App\Modules\Calendar\Support\SessionPayload;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A round's activity type (guide section 4): an application form (today's rounds), or a meeting, training, interview...
 * The question engine still attaches (an interview scorecard, a post-training feedback form). Publishing and finalizing
 * a round are unchanged (PHASE4_DESIGN.md section 9, G3-4.1).
 */
class RoundActivityController extends CalendarController
{
    /** GET calendar/rounds/{round}/activity */
    public function show(Request $request, $round)
    {
        $round = $this->round($request, $round, 'rounds.view');

        return $this->ok('Round activity.', $this->payload($request, $round));
    }

    /** PUT calendar/rounds/{round}/activity {activity_type}: round configuration (rounds.configure, Phase 10A) */
    public function update(Request $request, $round)
    {
        $round = $this->round($request, $round, 'rounds.configure');
        $data = $request->validate(['activity_type' => ['required', Rule::in(ActivityTypes::ROUND)]]);
        $old = RoundActivity::typeOf($round);
        if ($old !== $data['activity_type']) {
            ProgramRound::whereKey($round->id)->update(['activity_type' => $data['activity_type']]);
            AccessAudit::log($this->organizationId($request), $request->user(), 'round_activity_changed', 'program_round', (int) $round->id,
                $round->round_name ?: 'Round '.$round->round_number, ['activity_type' => ['old' => $old, 'new' => $data['activity_type']]]);
        }

        return $this->ok('Round activity saved.', $this->payload($request, $round->fresh()));
    }

    private function round(Request $request, $id, string $permission): ProgramRound
    {
        $organizationId = $this->organizationId($request);
        $round = is_numeric($id) ? ProgramRound::find((int) $id) : null;
        if (! $round || ! app(AttendeeService::class)->programInOrganization($round->program_id, $organizationId)) {
            throw new AccessRefused('Round not found.', 'not_found', 404);
        }
        if (! AccessEngine::can($request->user(), $permission, $round)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }

        return $round;
    }

    private function payload(Request $request, ProgramRound $round): array
    {
        $type = RoundActivity::typeOf($round);
        $query = CalendarSession::where('organization_id', $this->organizationId($request))->where('round_id', $round->id)->orderBy('starts_at');
        if (CoachLimit::applies($request->user())) {
            CoachLimit::scope($query, $request->user()); // a Business Coach sees only their own sessions of the round
        }
        $sessions = $query->get();
        $questions = RoundCustomQuestion::where('round_id', $round->id)->where('question_type', '!=', 'knockout')->count();

        return [
            'round_id' => (int) $round->id,
            'program_id' => (int) $round->program_id,
            'activity_type' => $type,
            'types' => ActivityTypes::ROUND,
            'has_sessions' => ActivityTypes::hasSessions($type),
            'questions' => $questions,
            // Publishing a round still needs at least one question (a scorecard or feedback form for a meeting round)
            'publish_needs_questions' => $questions === 0,
            'sessions' => SessionPayload::list($sessions),
        ];
    }
}
