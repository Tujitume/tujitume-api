<?php

namespace App\Modules\Trainers\Support;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Trainers\Models\Trainer;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailBrand;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;
use App\Service\Notification\RecipientUrl;

/**
 * Notices of the trainers module: in-app (with broadcast) and email. A notice never fails the request, and never
 * carries a contract amount or a rating comment.
 */
final class TrainerNotices
{
    /** Frontend route names (src/routes/r.js) */
    public const STAFF_PAGE = 'dashboard.programOrg.trainers';

    public const EXTERNAL_PAGE = 'dashboard.serviceProvider.trainerWork';

    public const INTERNAL_PAGE = 'dashboard.programOrg.myTrainerWork';

    /** Tell the trainer (in-app, and by email when $email) */
    public static function toTrainer(Trainer $trainer, ?User $from, string $title, string $body, bool $email = false): void
    {
        $user = $trainer->user;
        if (! $user) {
            return;
        }
        try {
            $page = $trainer->kind === 'external' ? self::EXTERNAL_PAGE : self::INTERNAL_PAGE;
            (new NotificationService())->create($user->id, $from?->id, $title."\n".$body, $page, 'program');
            if ($email && $user->email) {
                // An internal trainer's dashboard address carries their organization's slug: open their dashboard
                $path = $trainer->kind === 'external' ? 'dashboard/service-provider/trainer-work' : 'dashboard';
                app(EmailService::class)->send($title, 'trainers.notice', [
                    'brand' => self::brand($trainer->organization_id),
                    'title' => $title,
                    'body' => $body,
                    'name' => $user->first_name ?: ($user->display_name ?: 'there'),
                    'label' => 'Open my trainer page',
                    'url' => RecipientUrl::url($path, $user),
                ], $user->email);
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['trainers' => 'notice', 'trainer_id' => $trainer->id]);
        }
    }

    /** Tell a staff member (in-app) */
    public static function toStaff(?int $userId, ?User $from, string $title, string $body): void
    {
        if (! $userId) {
            return;
        }
        try {
            (new NotificationService())->create($userId, $from?->id, $title."\n".$body, self::STAFF_PAGE, 'program');
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['trainers' => 'staff_notice']);
        }
    }

    /** The invitation email (with the token link) and, for an existing account, an in-app notice */
    public static function invitation(Trainer $trainer, User $inviter, string $token, ?User $account): void
    {
        try {
            $organization = self::organizationName($trainer->organization_id);
            $title = $organization.' invited you to be a trainer';
            $url = RecipientUrl::url('dashboard/service-provider/trainer-work?invite='.$token, $account ?? $trainer->invite_email);
            app(EmailService::class)->send($title, 'trainers.invitation', [
                'brand' => self::brand($trainer->organization_id),
                'title' => $title,
                'name' => $account?->first_name ?: ($trainer->invite_name ?: 'there'),
                'inviter' => self::name($inviter),
                'organization' => $organization,
                'email' => $trainer->invite_email,
                'hasAccount' => $account !== null,
                'url' => $url,
                'expires' => $trainer->invite_expires_at?->format('d/m/Y'),
            ], $trainer->invite_email);
            if ($account) {
                (new NotificationService())->create($account->id, $inviter->id,
                    $title."\nOpen your trainer page to accept or decline.", self::EXTERNAL_PAGE, 'program');
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['trainers' => 'invitation', 'trainer_id' => $trainer->id]);
        }
    }

    public static function organizationName(?int $organizationId): string
    {
        $organization = $organizationId ? Organization::find($organizationId) : null;

        return (string) ($organization?->display_name ?: ($organization?->name ?: 'An organization'));
    }

    public static function name(?User $user): string
    {
        if (! $user) {
            return 'Tujitume';
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: (string) ($user->display_name ?: $user->email);
    }

    private static function brand(?int $organizationId): array
    {
        try {
            return EmailBrand::forOrganization($organizationId ? Organization::find($organizationId) : null);
        } catch (\Throwable $e) {
            return EmailBrand::defaults();
        }
    }
}
