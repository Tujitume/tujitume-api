<?php

namespace App\Service\Pending\Scenarios\Surveys;

use App\Modules\Access\Modules;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Services\SurveyNotifier;
use App\Modules\Surveys\Services\SurveyResponder;
use App\Service\Pending\Scenario;
use Illuminate\Support\Facades\Schema;

/**
 * Program surveys (Phase 8, A7): required surveys sent to the person that they can still answer. Only while the
 * surveys module is on (platform switch here; each organization's switch per survey).
 */
class SurveysToAnswer extends Scenario
{
    public function key(): string
    {
        return 'surveys.to_answer';
    }

    public function userTypes(): ?array
    {
        return [1, 3, 4, 6];
    }

    public function collect(): array
    {
        if (! Modules::platformOn('surveys') || ! Schema::hasTable('survey_participants')) {
            return [];
        }
        $responder = app(SurveyResponder::class);
        $waiting = collect($responder->participations($this->user))
            ->filter(fn (SurveyParticipant $p) => $p->survey->participation === 'required' && $responder->state($p) === 'open')
            ->values();
        if ($waiting->isEmpty()) {
            return [];
        }

        return [[
            'group' => 'programs',
            'count' => $waiting->count(),
            'items' => $waiting->take(self::MAX_ITEMS)->map(fn (SurveyParticipant $p) => $this->item(
                'surveys.to_answer',
                $p->survey->title,
                'A survey you are asked to answer.',
                SurveyNotifier::openLink($this->user, $p),
                $p->id,
                $this->date($p->due_at ?? $p->survey->closes_at),
                null,
                $p->invited_at,
            ))->values()->all(),
        ]];
    }
}
