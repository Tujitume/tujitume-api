<?php

namespace App\Modules\Surveys\Services;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\Modules;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Models\SurveyTarget;
use Illuminate\Support\Carbon;

/**
 * The scheduled work (surveys:run, every 15 minutes) and the reactions to other modules. Every step can run again
 * without doing anything twice: a survey opens or closes once (its status), a reminder is counted with a
 * compare-and-set on reminders_sent, the anonymous count is written once per new total.
 */
class SurveyRunner
{
    public function __construct(private SurveyService $surveys, private SurveyAudience $audience, private SurveyNotifier $notifier)
    {
    }

    /** @return array{opened:int, closed:int, added:int, reminded:int, logged:int} */
    public function run(): array
    {
        $stats = ['opened' => 0, 'closed' => 0, 'added' => 0, 'reminded' => 0, 'logged' => 0];
        if (! Modules::platformOn('surveys')) {
            return $stats;
        }
        $on = [];
        $isOn = function (Survey $s) use (&$on) {
            return $on[(int) $s->organization_id] ??= Modules::on('surveys', (int) $s->organization_id);
        };

        // 1. Open what is due: its date came (follow-ups counted from the anchor), or the program / cohort completed
        Survey::where('status', 'scheduled')->where('is_template', false)->orderBy('id')->each(function (Survey $survey) use (&$stats, $isOn) {
            if (! $isOn($survey)) {
                return;
            }
            if ($survey->trigger_type === 'follow_up' && ($opensAt = $this->surveys->followUpOpensAt($survey))) {
                if (! $survey->opens_at || ! $opensAt->equalTo($survey->opens_at)) {
                    $survey->forceFill(['opens_at' => $opensAt])->save();
                }
            }
            $due = $survey->trigger_type === 'program_completion' && ! $survey->opens_at
                ? $this->surveys->completionReached($survey)
                : ($survey->opens_at && $survey->opens_at->lte(now()));
            if (! $due) {
                return;
            }
            $result = $this->surveys->open($survey);
            AccessAudit::log((int) $survey->organization_id, null, 'survey_published', 'survey', (int) $survey->id, $survey->title, [
                'status' => ['old' => 'scheduled', 'new' => 'open'],
                'asked' => ['old' => null, 'new' => $result['added']],
            ]);
            $stats['opened']++;
            $stats['added'] += $result['added'];
        });

        // 2. Close what passed its closing time
        Survey::where('status', 'open')->whereNotNull('closes_at')->where('closes_at', '<=', now())->orderBy('id')->each(function (Survey $survey) use (&$stats, $isOn) {
            if ($isOn($survey)) {
                $this->surveys->close(null, $survey);
                $stats['closed']++;
            }
        });

        // 3. Newcomers to the audience (new participants of a program, new role holders) and 4. reminders
        Survey::where('status', 'open')->where('is_template', false)->orderBy('id')->each(function (Survey $survey) use (&$stats, $isOn) {
            if (! $isOn($survey)) {
                return;
            }
            $stats['added'] += $this->audience->refresh($survey)['added'];
            $stats['reminded'] += $this->remindDue($survey);
        });

        // 5. Anonymous surveys: the number of responses, never who or when
        Survey::where('anonymous', true)->whereColumn('responses_count', '>', 'responses_logged')->orderBy('id')->each(function (Survey $survey) use (&$stats) {
            $logged = (int) $survey->responses_logged;
            $count = (int) $survey->responses_count;
            if (Survey::whereKey($survey->id)->where('responses_logged', $logged)->update(['responses_logged' => $count]) === 1) {
                AccessAudit::log((int) $survey->organization_id, null, 'survey_response_submitted', 'survey', (int) $survey->id, $survey->title, [
                    'responses' => ['old' => $logged, 'new' => $count],
                ]);
                $stats['logged']++;
            }
        });

        return $stats;
    }

    /** Reminders that are due on the survey's schedule (days after being asked); each one goes once */
    public function remindDue(Survey $survey): int
    {
        $days = array_values(array_filter(array_map('intval', (array) ($survey->reminder_days ?? [])), fn ($d) => $d > 0));
        if (! $days) {
            return 0;
        }
        sort($days);
        $sent = 0;
        SurveyParticipant::where('survey_id', $survey->id)->whereIn('status', ['pending', 'in_progress'])
            ->where('reminders_sent', '<', count($days))->orderBy('id')
            ->each(function (SurveyParticipant $p) use ($survey, $days, &$sent) {
                if ($p->due_at && $p->due_at->isPast()) {
                    return;
                }
                $asked = $p->invited_at ?? $p->created_at;
                $dueCount = count(array_filter($days, fn ($d) => Carbon::parse($asked)->addDays($d)->lte(now())));
                if ($dueCount <= $p->reminders_sent) {
                    return;
                }
                $claimed = SurveyParticipant::whereKey($p->id)->where('reminders_sent', $p->reminders_sent)
                    ->update(['reminders_sent' => $dueCount, 'last_reminded_at' => now()]);
                if ($claimed === 1) {
                    $this->notifier->reminder($survey, $p);
                    $sent++;
                }
            });
        if ($sent) {
            AccessAudit::log((int) $survey->organization_id, null, 'survey_reminder_sent', 'survey', (int) $survey->id, $survey->title, [
                'reminders' => ['old' => null, 'new' => $sent],
            ]);
        }

        return $sent;
    }

    /** "Remind now" from the survey page: everyone who has not answered and was not reminded in the last day */
    public function remindNow(User $actor, Survey $survey): int
    {
        $sent = 0;
        SurveyParticipant::where('survey_id', $survey->id)->whereIn('status', ['pending', 'in_progress'])->orderBy('id')
            ->each(function (SurveyParticipant $p) use ($survey, &$sent) {
                if (($p->due_at && $p->due_at->isPast()) || ($p->last_reminded_at && $p->last_reminded_at->gt(now()->subDay()))) {
                    return;
                }
                $claimed = SurveyParticipant::whereKey($p->id)->where('reminders_sent', $p->reminders_sent)
                    ->update(['reminders_sent' => min(255, $p->reminders_sent + 1), 'last_reminded_at' => now()]);
                if ($claimed === 1) {
                    $this->notifier->reminder($survey, $p);
                    $sent++;
                }
            });
        AccessAudit::log((int) $survey->organization_id, $actor, 'survey_reminder_sent', 'survey', (int) $survey->id, $survey->title, [
            'reminders' => ['old' => null, 'new' => $sent],
        ]);

        return $sent;
    }

    /** A participant joined or left a cohort: surveys sent to that cohort ask them, or stop asking them (if unanswered) */
    public function cohortChanged(int $organizationId, int $cohortId): void
    {
        if (! Modules::on('surveys', $organizationId)) {
            return;
        }
        $surveyIds = SurveyTarget::where('target_type', 'cohort')->where('target_id', $cohortId)->pluck('survey_id');
        Survey::whereIn('id', $surveyIds)->where('organization_id', $organizationId)->where('status', 'open')->each(fn (Survey $s) => $this->audience->refresh($s));
    }

    /**
     * A training session ended (Calendar): session feedback surveys of that session, or of any session of the program
     * (or of the organization when the survey has no program), ask the people who attended.
     */
    public function sessionCompleted(int $organizationId, ?int $programId, int $sessionId, array $attendeeUserIds): int
    {
        if (! Modules::on('surveys', $organizationId) || ! $attendeeUserIds) {
            return 0;
        }
        $added = 0;
        Survey::where('organization_id', $organizationId)->where('trigger_type', 'after_session')->where('is_template', false)
            ->whereIn('status', ['open', 'scheduled'])
            ->where(fn ($q) => $q->where('trigger_session_id', $sessionId)
                ->orWhere(fn ($any) => $any->whereNull('trigger_session_id')->where(fn ($p) => $programId ? $p->where('program_id', $programId) : $p->whereNull('program_id'))))
            ->orderBy('id')->each(function (Survey $survey) use ($sessionId, $attendeeUserIds, &$added) {
                if ($survey->status === 'scheduled') {
                    if ($survey->opens_at && $survey->opens_at->isFuture()) {
                        return;
                    }
                    $this->surveys->open($survey);
                    $survey = $survey->fresh();
                }
                $added += $this->audience->addSessionAttendees($survey, $sessionId, $attendeeUserIds);
            });

        return $added;
    }
}
