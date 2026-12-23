<?php

namespace App\Modules\Calendar\Services;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Calendar\Jobs\SendSessionMessages;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Support\CheckinToken;
use App\Modules\Calendar\Support\Ics;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailBrand;
use App\Service\Notification\EmailLink;
use App\Service\Notification\NotificationService;
use App\Service\Notification\RecipientUrl;
use Illuminate\Support\Facades\Mail;

/**
 * Tells the people a session concerns: in-app (with broadcast) for those with an account, and an email with the
 * calendar file (.ics) for everyone with an address. Sent by a queued job after the response, so a long list never
 * slows the request and a failed email never fails it.
 *
 * Kinds: invite (REQUEST), update (REQUEST, new SEQUENCE), cancel and removed (CANCEL), reminder (REQUEST).
 */
class SessionNotifier
{
    public const KINDS = ['invite', 'update', 'cancel', 'removed', 'reminder', 'facilitator'];

    /**
     * The people to tell: the given attendees (all of them by default) and the facilitator.
     *
     * @param  iterable<SessionAttendee>|null  $attendees
     * @return list<array{user_id: ?int, email: ?string, name: ?string, attendee_id: ?int, role: string}>
     */
    public function recipients(CalendarSession $session, ?iterable $attendees = null, bool $withFacilitator = true): array
    {
        $attendees ??= SessionAttendee::where('session_id', $session->id)->get();
        $out = [];
        $seen = [];
        foreach ($attendees as $attendee) {
            $key = $attendee->user_id ? 'u'.$attendee->user_id : 'e'.strtolower((string) $attendee->email);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['user_id' => $attendee->user_id ? (int) $attendee->user_id : null, 'email' => $attendee->email, 'name' => $attendee->name,
                'attendee_id' => (int) $attendee->id, 'role' => 'participant'];
        }
        if ($withFacilitator && $session->facilitator_user_id && ! isset($seen['u'.$session->facilitator_user_id])) {
            $facilitator = User::find($session->facilitator_user_id);
            if ($facilitator) {
                $out[] = ['user_id' => (int) $facilitator->id, 'email' => $facilitator->email, 'name' => AttendeeService::nameOf($facilitator),
                    'attendee_id' => null, 'role' => 'facilitator'];
            }
        }

        return $out;
    }

    /** Queue the messages (after the response when the queue is sync) */
    public function send(CalendarSession $session, string $kind, array $recipients, array $extra = []): void
    {
        if ($recipients === []) {
            return;
        }
        try {
            // A sync queue sends after the response (tests send at once: terminating callbacks there run again on every request)
            config('queue.default') === 'sync' && ! app()->runningUnitTests()
                ? SendSessionMessages::dispatchAfterResponse((int) $session->id, $kind, $recipients, $extra)
                : SendSessionMessages::dispatch((int) $session->id, $kind, $recipients, $extra);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['calendar_notice' => $kind, 'session' => $session->id]);
        }
    }

    /** Runs in the job: one in-app notice and one email per recipient; a failure is reported and the rest go on */
    public function deliver(CalendarSession $session, string $kind, array $recipients, array $extra = []): int
    {
        $sent = 0;
        $organization = Organization::find($session->organization_id);
        $brand = EmailBrand::forOrganization($organization);
        $method = in_array($kind, ['cancel', 'removed'], true) ? Ics::CANCEL : Ics::REQUEST;
        foreach ($recipients as $recipient) {
            try {
                $user = $recipient['user_id'] ? User::find($recipient['user_id']) : null;
                $link = $this->linkFor($user, $session, $recipient['role'] ?? 'participant');
                if ($user) {
                    (new NotificationService())->create($user->id, $session->created_by ?: $user->id, $this->text($session, $kind, $recipient['role'] ?? 'participant', $extra), $link, 'calendar');
                }
                $email = $recipient['email'] ?? $user?->email;
                if ($email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $this->mail($session, $kind, $method, $email, $recipient, $user, $link, $brand, $organization, $extra);
                }
                $sent++;
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['calendar_notice' => $kind, 'session' => $session->id]);
            }
        }

        return $sent;
    }

    /** A notice to one staff member (no email): "this session is full", with a link to the session */
    public function staffNotice(CalendarSession $session, int $userId, string $text): void
    {
        try {
            (new NotificationService())->create($userId, $userId, $text, 'dashboard.programOrg.calendarSession::'.$session->id, 'calendar');
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['calendar_notice' => 'staff', 'session' => $session->id]);
        }
    }

    /** Where the in-app notice and the email's button go, by who reads it */
    public function linkFor(?User $user, CalendarSession $session, string $role): string
    {
        $type = (int) ($user?->user_type_id ?? 0);
        if ($type === 4) {
            return $role === 'facilitator' || ! $this->canSeeStaffCalendar($user)
                ? 'dashboard.programOrg.mySessions'
                : 'dashboard.programOrg.calendarSession::'.$session->id;
        }
        if ($type === 3) {
            return 'dashboard.serviceProvider.mySessions';
        }

        return 'dashboard.entrepreneur.mySessions';
    }

    private function canSeeStaffCalendar(User $user): bool
    {
        try {
            return \App\Modules\Access\AccessEngine::holds($user, 'calendar.view');
        } catch (\Throwable) {
            return false;
        }
    }

    public function text(CalendarSession $session, string $kind, string $role, array $extra = []): string
    {
        $when = $this->when($session);
        $title = $session->title;

        return match ($kind) {
            'invite' => $role === 'facilitator' ? "You are facilitating \"{$title}\" on {$when}." : "You are invited to \"{$title}\" on {$when}.",
            'facilitator' => "You are facilitating \"{$title}\" on {$when}.",
            'update' => ! empty($extra['rescheduled']) ? "\"{$title}\" has moved to {$when}." : "\"{$title}\" on {$when} was updated.",
            'cancel' => "\"{$title}\" on {$when} was cancelled.",
            'removed' => "You are no longer invited to \"{$title}\" on {$when}.",
            'reminder' => "Reminder: \"{$title}\" starts on {$when}.",
            default => "\"{$title}\" on {$when}.",
        };
    }

    /** "Mon 30 Dec 2026, 09:00 (Africa/Nairobi)": the time in the zone the session was set in */
    public function when(CalendarSession $session): string
    {
        return $session->starts_at->copy()->setTimezone($session->timezone ?: 'UTC')->format('D j M Y, H:i').' ('.$session->timezone.')';
    }

    private function mail(CalendarSession $session, string $kind, string $method, string $email, array $recipient, ?User $user, string $link, array $brand, ?Organization $organization, array $extra): void
    {
        $subjects = [
            'invite' => (($recipient['role'] ?? '') === 'facilitator' ? 'You are facilitating: ' : 'Invitation: ').$session->title,
            'facilitator' => 'You are facilitating: '.$session->title,
            'update' => (! empty($extra['rescheduled']) ? 'Rescheduled: ' : 'Updated: ').$session->title,
            'cancel' => 'Cancelled: '.$session->title,
            'removed' => 'No longer invited: '.$session->title,
            'reminder' => 'Reminder: '.$session->title,
        ];
        $guestLink = null;
        if (! $user && ! empty($recipient['attendee_id']) && $method === Ics::REQUEST && in_array($session->checkin_method, ['qr', 'both'], true)) {
            $attendee = SessionAttendee::find($recipient['attendee_id']);
            $guestLink = $attendee ? RecipientUrl::main().'/calendar/check-in/'.CheckinToken::forGuest($session, $attendee) : null;
        }
        $data = [
            'brand' => $brand,
            'kind' => $kind,
            'name' => $recipient['name'] ?: 'there',
            'organization' => $organization?->display_name ?: ($organization?->name ?: 'Tujitume'),
            'session' => $session,
            'when' => $this->when($session),
            'duration' => (int) $session->duration_minutes,
            'role' => $recipient['role'] ?? 'participant',
            'reason' => $extra['reason'] ?? null,
            'action_url' => $user ? EmailLink::url($link, $user) : null,
            'action_label' => 'Open my sessions',
            'guest_checkin_url' => $guestLink,
        ];
        $ics = Ics::forSession($session, $method, $email, $recipient['name'] ?? null);
        $fromName = ! empty($brand['custom']) ? $brand['name'] : null;
        Mail::send('calendar.session_message', $data, function ($message) use ($email, $subjects, $kind, $ics, $session, $method, $fromName) {
            $message->to($email)->subject($subjects[$kind] ?? $session->title);
            if ($fromName) {
                $message->from(config('mail.from.address'), $fromName);
            }
            $message->attachData($ics, Ics::filename($session), ['mime' => 'text/calendar; charset=UTF-8; method='.$method]);
        });
    }
}
