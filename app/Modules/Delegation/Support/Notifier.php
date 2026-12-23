<?php

namespace App\Modules\Delegation\Support;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Delegation\Models\Delegation;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;

/** Tells the two people of a delegation what happened (in-app, and an email for a new request). Never fails the request. */
final class Notifier
{
    public const ROUTE = 'dashboard.programOrg.delegations';

    public static function requested(Delegation $delegation): void
    {
        $from = $delegation->from;
        $to = $delegation->to;
        if (! $from || ! $to) {
            return;
        }
        $what = $delegation->isTemporary()
            ? 'to cover for them from '.$delegation->starts_at?->toFormattedDateString().' to '.$delegation->ends_at?->toFormattedDateString()
            : 'as a permanent handover';
        self::notify((int) $to->id, (int) $from->id, self::name($from).' asked you to take over some of their responsibilities '.$what.'. Open Delegations to accept or reject.');

        if ($to->email) {
            try {
                $organization = Organization::find($delegation->organization_id);
                app(EmailService::class)->send(self::name($from).' asked you to take over their work', 'delegation.request', [
                    'name' => self::name($to),
                    'from' => self::name($from),
                    'organization' => $organization?->name ?: ($organization?->display_name ?: 'your organization'),
                    'temporary' => $delegation->isTemporary(),
                    'starts' => $delegation->starts_at?->toFormattedDateString(),
                    'ends' => $delegation->ends_at?->toFormattedDateString(),
                    'roles' => $delegation->roles->pluck('role_name')->filter()->values()->all(),
                    'approvals' => (bool) $delegation->include_approvals,
                ], $to->email);
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['delegation_email' => $delegation->id]);
            }
        }
    }

    public static function toDelegator(Delegation $delegation, string $text, ?int $fromUserId = null): void
    {
        self::notify((int) $delegation->from_user_id, $fromUserId ?? (int) $delegation->to_user_id, $text);
    }

    public static function toRecipient(Delegation $delegation, string $text, ?int $fromUserId = null): void
    {
        self::notify((int) $delegation->to_user_id, $fromUserId ?? (int) $delegation->from_user_id, $text);
    }

    private static function notify(int $to, int $from, string $text): void
    {
        try {
            (new NotificationService())->create($to, $from, $text, self::ROUTE, 'organization');
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['delegation_notice' => $to]);
        }
    }

    public static function name(?User $user): string
    {
        if (! $user) {
            return 'Someone';
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
