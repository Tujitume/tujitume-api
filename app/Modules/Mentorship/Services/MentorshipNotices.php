<?php

namespace App\Modules\Mentorship\Services;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Models\ReviewerOrder;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Features;
use App\Modules\Mentorship\Support\MentorshipModule;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailLink;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;
use App\Service\Organization\OrganizationPermission;
use App\Service\Program\ProgramTeam;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Who hears about a mentorship milestone (in-app, and an email with the same link). A notice never fails the work that
 * sent it. Links are route names of the app (src/routes/r.js): the applicant's deal room plan, the owner's funding and
 * mentorship setup, the coach's Mentorship page.
 */
class MentorshipNotices
{
    public const TYPE = 'mentorship';

    // ── Links ────────────────────────────────────────────────────────────────────────────────────────────

    public static function applicantLink(ProgramMilestone $milestone): string
    {
        return 'dashboard.entrepreneur.programsDealroom.detail::'.$milestone->app_id.'::plan#milestone-'.$milestone->sequence_order;
    }

    public static function ownerLink(ProgramMilestone|ProgramApplication $record): string
    {
        $applicationId = $record instanceof ProgramMilestone ? $record->app_id : $record->id;
        $hash = $record instanceof ProgramMilestone ? '#milestone-'.$record->sequence_order : '';

        return 'dashboard.programOrg.programDealroomDetail::'.$applicationId.'::funding-setup'.$hash;
    }

    public static function coachLink(?ProgramMilestone $milestone = null): string
    {
        return 'dashboard.businessCoach.mentorship'.($milestone ? '?milestone=@'.$milestone->id : '');
    }

    /** Where a coach sets their Office Hours: the coach area, or an organization member's own page */
    public static function officeHoursLink(User $coach): string
    {
        return (int) $coach->user_type_id === 4 && OrganizationPermission::roleOf($coach) !== 'internal_reviewer'
            ? 'dashboard.programOrg.officeHours'
            : 'dashboard.businessCoach.officeHours';
    }

    // ── Events ───────────────────────────────────────────────────────────────────────────────────────────

    /** The milestone became the current one: the applicant books, the coach is told who they coach */
    public function opened(ProgramMilestone $milestone): void
    {
        if (! MentorshipModule::on($milestone)) {
            return;
        }
        $program = $this->programTitle($milestone);
        $coach = $this->coach($milestone);
        $this->tell($milestone->application?->user, 'Mentorship milestone open',
            "Milestone {$milestone->sequence_order} of {$program} is open: book your {$milestone->sessions_required} session(s)".($coach ? ' with '.MentorshipModule::personName($coach) : '').'.',
            self::applicantLink($milestone), 'Book sessions');
        if ($coach) {
            $this->tell($coach, 'New mentorship to lead',
                'You coach '.$this->business($milestone)." in {$program}: {$milestone->sessions_required} session(s) of {$milestone->session_minutes} minutes. They book in your Office Hours.",
                self::coachLink($milestone), 'Open Mentorship');
            $this->remindCoachWithoutHours($milestone);
        }
    }

    public function completionSubmitted(ProgramMilestone $milestone): void
    {
        $text = $this->business($milestone)." answered the completion questions of mentorship milestone {$milestone->sequence_order}. Approve it or send it back.";
        foreach ($this->deciders($milestone) as $person) {
            $this->tell($person, 'Mentorship ready for review', $text, self::ownerLink($milestone), 'Review');
        }
    }

    public function completionApproved(ProgramMilestone $milestone, ?ProgramMilestone $next): void
    {
        $this->tell($milestone->application?->user, 'Mentorship milestone approved',
            "Mentorship milestone {$milestone->sequence_order} of ".$this->programTitle($milestone).' is approved.'.($next ? " Milestone {$next->sequence_order} is next." : ''),
            self::applicantLink($milestone), 'Open your plan');
        if ($coach = $this->coach($milestone)) {
            $this->tell($coach, 'Mentorship completed', 'The mentorship of '.$this->business($milestone).' in '.$this->programTitle($milestone).' is approved. Thank you.',
                self::coachLink($milestone), 'Open Mentorship');
        }
    }

    public function completionSentBack(ProgramMilestone $milestone, string $reason): void
    {
        $this->tell($milestone->application?->user, 'Mentorship answers sent back',
            "Your answers for mentorship milestone {$milestone->sequence_order} were sent back: ".substr($reason, 0, 300).' Update them and send them again.',
            self::applicantLink($milestone), 'Update answers');
    }

    /** The coach marked the last needed session attended: the applicant answers the completion questions */
    public function sessionsDone(ProgramMilestone $milestone): void
    {
        $this->tell($milestone->application?->user, 'Mentorship sessions done',
            "You attended all {$milestone->sessions_required} session(s) of mentorship milestone {$milestone->sequence_order} of ".$this->programTitle($milestone).'. Answer the completion questions to finish it.',
            self::applicantLink($milestone), 'Answer questions');
    }

    /** The coach or the number of sessions changed after activation */
    public function changed(ProgramMilestone $milestone, array $old, array $changes, int $cancelled): void
    {
        $program = $this->programTitle($milestone);
        $newCoach = $this->coach($milestone);
        $parts = [];
        if (isset($changes['coach_user_id'])) {
            $parts[] = 'your coach is now '.(MentorshipModule::personName($newCoach) ?: 'a new coach');
        }
        if (isset($changes['sessions_required'])) {
            $parts[] = "it now has {$changes['sessions_required']} session(s)";
        }
        $this->tell($milestone->application?->user, 'Mentorship milestone changed',
            "Mentorship milestone {$milestone->sequence_order} of {$program} changed: ".implode(' and ', $parts).'.'
            .($cancelled > 0 ? " {$cancelled} booked session(s) were cancelled: book them again." : ''),
            self::applicantLink($milestone), 'Book sessions');

        if (isset($changes['coach_user_id'])) {
            if ($newCoach) {
                $this->tell($newCoach, 'New mentorship to lead', 'You now coach '.$this->business($milestone)." in {$program}. Attended sessions stay counted; they book the rest in your Office Hours.",
                    self::coachLink($milestone), 'Open Mentorship');
                $this->remindCoachWithoutHours($milestone);
            }
            $oldCoach = ! empty($old['coach_user_id']) ? User::find($old['coach_user_id']) : null;
            if ($oldCoach) {
                $this->tell($oldCoach, 'Mentorship handed over', 'Another coach now leads the mentorship of '.$this->business($milestone)." in {$program}."
                    .($cancelled > 0 ? ' Your future sessions with them were cancelled.' : ''), self::coachLink(), 'Open Mentorship');
            }
        } elseif ($newCoach) {
            $this->tell($newCoach, 'Mentorship changed', 'The mentorship of '.$this->business($milestone)." in {$program} now has {$milestone->sessions_required} session(s).",
                self::coachLink($milestone), 'Open Mentorship');
        }
    }

    /** After the target date an unfinished milestone is late: the owner team and the applicant are told once */
    public function late(ProgramMilestone $milestone): void
    {
        $date = substr((string) $milestone->estimated_completion_date, 0, 10);
        $this->tell($milestone->application?->user, 'Mentorship milestone late',
            "Mentorship milestone {$milestone->sequence_order} of ".$this->programTitle($milestone)." passed its target date ({$date}). Book and attend the remaining sessions.",
            self::applicantLink($milestone), 'Open your plan');
        foreach ($this->team($milestone) as $person) {
            $this->tell($person, 'Mentorship milestone late', 'Mentorship milestone '.$milestone->sequence_order.' of '.$this->business($milestone)." passed its target date ({$date}).",
                self::ownerLink($milestone), 'Open');
        }
    }

    /** A coach with no Office Hours: the applicant cannot book. Reminded at most once a day. */
    public function remindCoachWithoutHours(ProgramMilestone $milestone): bool
    {
        $coach = $this->coach($milestone);
        if (! $coach) {
            return false;
        }
        $hasHours = app(MentorshipService::class)->coachHasOfficeHours((int) $coach->id);
        if ($hasHours !== false) {
            return false;
        }
        if (! Cache::add('mentorship:office-hours-reminder:'.$coach->id.':'.now()->toDateString(), 1, now()->endOfDay())) {
            return false;
        }
        $this->tell($coach, 'Set your Office Hours',
            $this->business($milestone).' needs to book mentorship sessions with you, but you have no Office Hours yet. Set them so they can book.',
            self::officeHoursLink($coach), 'Set Office Hours');

        return true;
    }

    public function choiceOffered(ProgramApplication $application): void
    {
        $this->tell($application->user, 'Choose your award', 'For '.($application->program?->program_title ?: 'your program').', choose funding or mentorship in your plan.',
            'dashboard.entrepreneur.programsDealroom.detail::'.$application->id.'::plan', 'Open your plan');
    }

    public function choiceMade(ProgramApplication $application, string $choice): void
    {
        $who = $application->startup_name ?: 'The applicant';
        $text = "{$who} chose ".($choice === 'mentorship' ? 'mentorship' : 'funding').' for '.($application->program?->program_title ?: 'the program').'.'
            .($application->planning_mode !== 'hybrid' ? ' The plan is back with you to activate.' : '');
        foreach (ProgramTeam::members($application->program) as $person) {
            $this->tell($person, 'Award chosen', $text, self::ownerLink($application), 'Open the plan');
        }
    }

    public function coachPaymentStarted(ReviewerOrder $order): void
    {
        $this->tell($order->reviewer, 'Mentorship payment sent', 'Your mentorship fee of '.$order->currency.' '.number_format((float) $order->fee_amount, 2).' is on its way.',
            'dashboard.businessCoach.orders', 'Open Orders');
    }

    // ── People ───────────────────────────────────────────────────────────────────────────────────────────

    /** The program team (the owner and the team members on its programs) */
    private function team(ProgramMilestone $milestone): Collection
    {
        return ProgramTeam::members($milestone->application?->program);
    }

    /** The team members who may approve (with the engine on, mentorship.approve on this program) */
    private function deciders(ProgramMilestone $milestone): Collection
    {
        $team = $this->team($milestone);
        $organizationId = MentorshipModule::organizationOf($milestone);
        if (! $organizationId || ! Features::on($organizationId)) {
            return $team;
        }
        $owner = (int) Organization::whereKey($organizationId)->value('owner_user_id');
        $deciders = $team->filter(function (User $person) use ($milestone, $owner) {
            try {
                return (int) $person->id === $owner || AccessEngine::can($person, 'mentorship.approve', $milestone);
            } catch (\Throwable) {
                return false;
            }
        })->values();

        return $deciders->isNotEmpty() ? $deciders : $team;
    }

    private function coach(ProgramMilestone $milestone): ?User
    {
        return $milestone->coach_user_id ? User::find($milestone->coach_user_id) : null;
    }

    private function business(ProgramMilestone $milestone): string
    {
        $application = $milestone->application;

        return (string) ($application?->startup_name ?: ($application?->contact_person_name ?: 'The applicant'));
    }

    private function programTitle(ProgramMilestone $milestone): string
    {
        return (string) ($milestone->application?->program?->program_title ?: 'your program');
    }

    /** In-app (with the bell headline) and an email with the same link */
    private function tell(?User $user, string $title, string $text, string $link, string $action): void
    {
        if (! $user) {
            return;
        }
        try {
            (new NotificationService())->create($user->id, auth()->id() ?: $user->id, $title."\n".$text, $link, self::TYPE);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['mentorship_notice' => $title, 'user_id' => $user->id]);
        }
        if (! $user->email) {
            return;
        }
        try {
            app(EmailService::class)->send($title, 'mentorship.notice', [
                'name' => MentorshipModule::personName($user) ?: 'there',
                'title' => $title,
                'text' => $text,
                'action_url' => EmailLink::url($link, $user),
                'action_label' => $action,
            ], $user->email);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['mentorship_email' => $title, 'user_id' => $user->id]);
        }
    }
}
