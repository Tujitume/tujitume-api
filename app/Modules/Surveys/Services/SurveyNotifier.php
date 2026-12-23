<?php

namespace App\Modules\Surveys\Services;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailLink;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;
use App\Service\Organization\OrganizationPermission;

/**
 * Tells respondents: a survey for them (in-app, and an email when taking part is required) and reminders to people who
 * have not answered (in-app and email). A notice never fails the work that sent it.
 */
class SurveyNotifier
{
    /** The respondent's "My surveys" page, by account type (src/routes/r.js in the app) */
    public static function linkFor(?User $user): string
    {
        return match ((int) ($user?->user_type_id)) {
            1 => 'dashboard.entrepreneur.surveys',
            3 => 'dashboard.serviceProvider.surveys',
            // Business Coaches (external, and internal ones of an organization) work in the coach dashboard
            4 => OrganizationPermission::roleOf($user) === 'internal_reviewer' ? 'dashboard.businessCoach.surveys' : 'dashboard.programOrg.mySurveys',
            6, 7 => 'dashboard.businessCoach.surveys',
            default => 'dashboard',
        };
    }

    public function invited(Survey $survey, SurveyParticipant $participant): void
    {
        $user = User::find($participant->user_id);
        if (! $user) {
            return;
        }
        $organization = (string) Organization::whereKey($survey->organization_id)->value('name');
        $this->inApp($user, $survey, $participant, 'A new survey for you: "'.$survey->title.'"'.($organization !== '' ? ' from '.$organization : '').'.', 'survey_invited');
        if ($survey->participation === 'required') {
            $this->email($user, $survey, $participant, 'surveys.invite', 'A survey for you: '.$survey->title, $organization);
        }
    }

    public function reminder(Survey $survey, SurveyParticipant $participant): void
    {
        $user = User::find($participant->user_id);
        if (! $user) {
            return;
        }
        $organization = (string) Organization::whereKey($survey->organization_id)->value('name');
        $this->inApp($user, $survey, $participant, 'Reminder: please answer the survey "'.$survey->title.'".', 'survey_reminder');
        $this->email($user, $survey, $participant, 'surveys.reminder', 'Reminder: '.$survey->title, $organization);
    }

    /** The link that opens this survey's form on the person's "My surveys" page (the app encodes the @id) */
    public static function openLink(User $user, SurveyParticipant $participant): string
    {
        return self::linkFor($user).'?survey=@'.$participant->id;
    }

    private function inApp(User $user, Survey $survey, SurveyParticipant $participant, string $text, string $type): void
    {
        try {
            (new NotificationService())->create($user->id, $survey->created_by ?: $user->id, $text, self::openLink($user, $participant), $type);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['survey_id' => $survey->id, 'notice' => $type]);
        }
    }

    private function email(User $user, Survey $survey, SurveyParticipant $participant, string $view, string $subject, string $organization): void
    {
        if (! $user->email) {
            return;
        }
        try {
            app(EmailService::class)->send($subject, $view, [
                'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: 'there',
                'survey' => $survey->title,
                'organization' => $organization ?: 'Tujitume',
                'due' => $participant->due_at?->format('d M Y'),
                'required' => $survey->participation === 'required',
                'anonymous' => (bool) $survey->anonymous,
                'action_url' => EmailLink::url(self::openLink($user, $participant), $user),
                'action_label' => 'Open the survey',
            ], $user->email);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['survey_id' => $survey->id, 'notice' => $view]);
        }
    }
}
