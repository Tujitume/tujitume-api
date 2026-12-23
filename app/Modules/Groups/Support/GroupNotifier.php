<?php

namespace App\Modules\Groups\Support;

use App\Models\Auth\User;
use App\Modules\Groups\Models\MessageGroup;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;
use Illuminate\Support\Str;

/**
 * Notices to the people a group change concerns, on their own dashboard's Groups page. Never fails the request, and
 * never carries a message's text except the first 140 characters of a mention to the person mentioned.
 */
final class GroupNotifier
{
    public const TYPE = 'groups';

    public static function notify(int $toUserId, ?int $fromUserId, string $text, MessageGroup $group): void
    {
        try {
            $to = User::find($toUserId);
            if (! $to) {
                return;
            }
            (new NotificationService())->create($toUserId, $fromUserId ?? 0, $text, GroupAccess::pageFor($to).'?group=@'.$group->id, self::TYPE);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['groups_notice' => $group->id]);
        }
    }

    public static function added(int $toUserId, ?User $by, MessageGroup $group): void
    {
        self::notify($toUserId, $by?->id, 'You were added to the group "'.$group->name.'".', $group);
    }

    public static function removed(int $toUserId, ?User $by, MessageGroup $group): void
    {
        self::notify($toUserId, $by?->id, 'You were removed from the group "'.$group->name.'".', $group);
    }

    /** In-app, and an email when the person's email notifications are on */
    public static function mentioned(int $toUserId, User $by, MessageGroup $group, ?string $body): void
    {
        $name = GroupAccess::personName($by);
        self::notify($toUserId, $by->id, $name.' mentioned you in "'.$group->name.'".', $group);
        try {
            $to = User::with('settings')->find($toUserId);
            if (! $to?->email || ! ($to->settings?->email_notifications ?? true)) {
                return;
            }
            app(EmailService::class)->send(
                $name.' mentioned you in '.$group->name,
                'groups.mention',
                [
                    'sender' => $name,
                    'group' => $group->name,
                    'excerpt' => Str::limit(trim((string) $body), 140),
                    'action_url' => \App\Service\Notification\EmailLink::url(GroupAccess::pageFor($to).'?group=@'.$group->id, $to),
                    'action_label' => 'Open the group',
                ],
                $to->email
            );
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['groups_mention_email' => $group->id]);
        }
    }

    public static function replied(int $toUserId, User $by, MessageGroup $group): void
    {
        self::notify($toUserId, $by->id, GroupAccess::personName($by).' replied to your message in "'.$group->name.'".', $group);
    }

    public static function announced(int $toUserId, User $by, MessageGroup $group): void
    {
        self::notify($toUserId, $by->id, 'New announcement in "'.$group->name.'".', $group);
    }

    /** Ownership moved to them because the group's last owner can no longer use it */
    public static function ownerNow(int $toUserId, MessageGroup $group): void
    {
        self::notify($toUserId, null, 'You are now an owner of the group "'.$group->name.'": its owner no longer has access.', $group);
    }

    public static function blocked(int $toUserId, MessageGroup $group, string $fileName): void
    {
        self::notify($toUserId, null, 'Your file "'.Str::limit($fileName, 80).'" was blocked by the virus check in "'.$group->name.'".', $group);
    }
}
