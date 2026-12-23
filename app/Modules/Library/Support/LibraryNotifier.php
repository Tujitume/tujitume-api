<?php

namespace App\Modules\Library\Support;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Library\Models\LibraryItem;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailLink;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;

/**
 * The library's notices. A notice never fails the request: every send is wrapped and reported.
 *   - published (or newly shared while live): in-app to each person reached, on their own dashboard's Library page;
 *     required reading also by email;
 *   - an approval was rejected or returned: the submitter;
 *   - an uploaded file failed its virus scan: the uploader.
 */
final class LibraryNotifier
{
    /** The staff Library manager */
    public const MANAGER_ROUTE = 'dashboard.programOrg.library';

    /** The Library page of the person's own dashboard (null: their account has no library page) */
    public static function routeFor(User $user): ?string
    {
        switch ((int) $user->user_type_id) {
            case 1:
                return 'dashboard.entrepreneur.library';
            case 3:
                return 'dashboard.serviceProvider.library';
            case 6:
                return 'dashboard.businessCoach.library';
            case 4:
                // Organization staff, internal Business Coaches included (the business-coach area is for external coaches)
                return 'dashboard.programOrg.myLibrary';
        }

        return null;
    }

    /** @param list<int> $userIds */
    public static function shared(LibraryItem $item, array $userIds, ?int $fromUserId): void
    {
        $organization = (string) (Organization::whereKey($item->organization_id)->value('name') ?? '');
        $required = $item->required_reading || $item->requires_acknowledgement;
        foreach (array_chunk(array_values(array_unique($userIds)), (int) config('library_module.notify_chunk', 200)) as $chunk) {
            foreach (User::whereIn('id', $chunk)->get() as $user) {
                $route = self::routeFor($user);
                if (! $route) {
                    continue;
                }
                $text = $required
                    ? 'Required reading in your library: '.$item->title
                    : 'New in your library: '.$item->title;
                self::inApp((int) $user->id, $fromUserId, $text, $route);
                if ($required && $user->email) {
                    self::email($user, 'Required reading: '.$item->title, 'library.required_reading', [
                        'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: 'there',
                        'organization' => $organization,
                        'title' => $item->title,
                        'acknowledge' => (bool) $item->requires_acknowledgement,
                        'action_url' => EmailLink::url($route, $user),
                        'action_label' => 'Open the library',
                    ]);
                }
            }
        }
    }

    public static function decided(LibraryItem $item, ?int $submitterId, ?int $fromUserId, string $outcome, ?string $reason): void
    {
        if (! $submitterId) {
            return;
        }
        $text = ($outcome === 'rejected' ? 'Publishing was rejected: ' : 'Publishing was returned for changes: ').$item->title
            .($reason ? ' ('.\Illuminate\Support\Str::limit($reason, 200).')' : '');
        self::inApp($submitterId, $fromUserId, $text, self::MANAGER_ROUTE);
    }

    /** A change to a published item was rejected or returned (D-081): the live content stays */
    public static function changeDecided(LibraryItem $item, ?int $submitterId, ?int $fromUserId, string $outcome, ?string $reason): void
    {
        if (! $submitterId) {
            return;
        }
        $text = ($outcome === 'rejected' ? 'Your change was rejected: ' : 'Your change was returned for changes: ').$item->title
            .($reason ? ' ('.\Illuminate\Support\Str::limit($reason, 200).')' : '').'. The published version stays as it was.';
        self::inApp($submitterId, $fromUserId, $text, self::MANAGER_ROUTE);
    }

    public static function infected(LibraryItem $item, ?int $uploaderId): void
    {
        if ($uploaderId) {
            self::inApp($uploaderId, null, 'A file was blocked by the virus scan and not added to "'.$item->title.'".', self::MANAGER_ROUTE);
        }
    }

    private static function inApp(int $to, ?int $from, string $text, string $route): void
    {
        try {
            (new NotificationService())->create($to, $from, $text, $route, 'library');
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['library_notice' => $route]);
        }
    }

    private static function email(User $user, string $subject, string $view, array $data): void
    {
        try {
            app(EmailService::class)->send($subject, $view, $data, $user->email);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['library_email' => $view]);
        }
    }
}
