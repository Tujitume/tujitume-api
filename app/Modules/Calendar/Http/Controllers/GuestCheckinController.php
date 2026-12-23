<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Http\Resources\ApiResponseResource;
use App\Models\Organizations\Organization;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Services\SessionService;
use App\Modules\Calendar\Support\CheckinWindow;
use App\Support\ApiContract;
use Illuminate\Routing\Controller;

/**
 * The guest link (Q-03): a guest invitee without an account checks in with their personal link. It shows the session's
 * title, time and venue and the guest's own attendance, never files, other people or messages. Rate limited.
 */
class GuestCheckinController extends Controller
{
    public function __construct(private SessionService $sessions)
    {
    }

    /** GET calendar/guest-check-in/{token} */
    public function show(string $token)
    {
        [$session, $attendee] = $this->sessions->guestFromToken($token);

        return ApiResponseResource::success('Check-in.', $this->payload($session, $attendee));
    }

    /** POST calendar/guest-check-in/{token} */
    public function store(string $token)
    {
        [$session, $attendee] = $this->sessions->checkInGuest($token);

        return ApiResponseResource::success($attendee->status === 'late' ? 'Checked in (late).' : 'Checked in.', $this->payload($session->fresh(), $attendee->fresh()));
    }

    private function payload(CalendarSession $session, SessionAttendee $attendee): array
    {
        $window = CheckinWindow::for($session);
        $organization = Organization::find($session->organization_id);

        return [
            'session' => [
                'title' => $session->title,
                'organization' => $organization ? ($organization->display_name ?: $organization->name) : null,
                'status' => ApiContract::statusMeta('calendar_session', $session->status),
                'starts_at' => $session->starts_at->copy()->utc()->toIso8601String(),
                'ends_at' => $session->ends_at->copy()->utc()->toIso8601String(),
                'timezone' => $session->timezone,
                'format' => $session->format,
                'venue' => $session->isPhysical() ? ['name' => $session->venue_name, 'address' => $session->venue_address] : null,
            ],
            'guest' => ['name' => $attendee->name],
            'attendance' => ApiContract::statusMeta('calendar_attendance', $attendee->status),
            'checkin' => [
                'opens_at' => $window['opens']->toIso8601String(),
                'closes_at' => $window['closes']->toIso8601String(),
                'open_now' => $session->status === 'scheduled' && CheckinWindow::isOpen($session),
            ],
        ];
    }
}
