<?php

namespace App\Modules\Cohorts\Jobs;

use App\Models\Auth\User;
use App\Modules\Cohorts\Models\Cohort;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The notices of a cohort change, sent after the change is committed: in-app (with its live push) and an email when
 * the person has one. A notice that fails is reported and never stops the others. No reasons, codes or personal
 * answers are put in a notice.
 *   participants  added, moved, removed       → their "My cohorts" page (dashboard.entrepreneur.cohorts)
 *   staff         given a role for a cohort   → Cohort Management (dashboard.programOrg.cohorts)
 */
class SendCohortNotices implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const PARTICIPANT_LINK = 'dashboard.entrepreneur.cohorts';

    public const STAFF_LINK = 'dashboard.programOrg.cohorts';

    public int $tries = 1;

    public int $timeout = 120;

    /** @param  list<array{to:int, from:int, text:string, link:string, subject:string, title:string}>  $notices */
    public function __construct(public array $notices)
    {
    }

    public static function participant(int $to, int $from, string $kind, Cohort $cohort, ?Cohort $previous = null): array
    {
        $program = $cohort->program?->program_title ?: 'the program';
        [$subject, $text] = match ($kind) {
            'moved' => ['You moved to '.$cohort->name, 'You moved from the cohort '.($previous?->name ?? '').' to '.$cohort->name.' in '.$program.'.'],
            'removed' => ['You left '.$cohort->name, 'You are no longer in the cohort '.$cohort->name.' of '.$program.'.'],
            default => ['You joined '.$cohort->name, 'You joined the cohort '.$cohort->name.' of '.$program.'. Open My cohorts to see its dates and team.'],
        };

        return ['to' => $to, 'from' => $from, 'text' => $text, 'link' => self::PARTICIPANT_LINK, 'subject' => $subject, 'title' => $subject];
    }

    public static function staff(int $to, int $from, string $actorName, string $roleName, Cohort $cohort): array
    {
        $program = $cohort->program?->program_title ?: 'the program';
        $text = $actorName.' gave you the role '.$roleName.' for the cohort '.$cohort->name.' of '.$program.'. Open Cohort Management to see it.';

        return ['to' => $to, 'from' => $from, 'text' => $text, 'link' => self::STAFF_LINK, 'subject' => 'You were given a cohort: '.$cohort->name, 'title' => 'You were given a cohort'];
    }

    public function handle(): void
    {
        foreach ($this->notices as $notice) {
            try {
                (new NotificationService())->create($notice['to'], $notice['from'], $notice['text'], $notice['link'], 'program');
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['cohort_notice' => $notice['to']]);
            }
            try {
                $person = User::find($notice['to']);
                if ($person?->email) {
                    app(EmailService::class)->send($notice['subject'], 'cohorts.notice', [
                        'name' => trim(($person->first_name ?? '').' '.($person->last_name ?? '')) ?: ($person->display_name ?: 'there'),
                        'title' => $notice['title'],
                        'text' => $notice['text'],
                    ], $person->email);
                }
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['cohort_notice_email' => $notice['to']]);
            }
        }
    }
}
