<?php

namespace App\Modules\Meetings\Support;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Modules\Meetings\Exceptions\MeetingException;
use Illuminate\Support\Collection;

/**
 * One meeting as the app shows it, from the viewer's side: its time, length and place, the people in it (with each
 * person's answer and attendance), the linked record, and what the viewer may do (actions).
 */
final class MeetingPayload
{
    /** Old rows were saved as "active"; that means the invitation has not been answered yet */
    public static function responseOf(Meeting $row): string
    {
        return in_array($row->status, ['accepted', 'declined', 'cancelled'], true) ? $row->status : 'pending';
    }

    public static function live(Meeting $row): bool
    {
        return ! in_array($row->status, ['cancelled', 'declined'], true);
    }

    public static function for(Collection $rows, User $viewer): array
    {
        /** @var Meeting $first */
        $first = $rows->first();
        $isHost = MeetingAccess::isHost($viewer, $rows);
        $mine = MeetingAccess::rowOf($viewer, $rows);
        $base = $mine ?? $first;
        $a = $base->getAttributes();
        $start = MeetingsModule::startsAt($base);
        $end = MeetingsModule::endsAt($base);
        $inPerson = ($a['place_type'] ?? 'online') === 'in_person';
        $anyLive = $rows->contains(fn (Meeting $row) => self::live($row));
        $started = $start && ! $start->isFuture();
        $organizationId = isset($a['organization_id']) ? (int) $a['organization_id'] : null;
        $participant = MeetingAccess::isParticipant($viewer, $rows);

        $attendees = $rows->map(fn (Meeting $row) => [
            'row_id' => (int) $row->id,
            'user_id' => (int) $row->client_id,
            'name' => $row->client_name,
            'response' => self::responseOf($row),
            'attendance' => $row->getAttributes()['attendance'] ?? null,
            'attendance_note' => $isHost || (int) $row->client_id === (int) $viewer->id ? ($row->getAttributes()['attendance_note'] ?? null) : null,
            'cancelled_by_host' => $row->status === 'cancelled' && isset($row->getAttributes()['cancelled_by']) && (int) $row->getAttributes()['cancelled_by'] === (int) $row->host_id,
            'is_me' => (int) $row->client_id === (int) $viewer->id,
        ])->values()->all();

        $teamOk = function (string $permission) use ($viewer, $organizationId, $a) {
            try {
                MeetingAccess::checkTeamLevel($viewer, $organizationId, $permission, isset($a['program_id']) ? (int) $a['program_id'] : null);

                return true;
            } catch (MeetingException $e) {
                return false;
            }
        };
        $hostCanEdit = $isHost && $anyLive && $teamOk('meetings.edit');

        $linkedOpen = $participant || MeetingAccess::canView($viewer, $rows);

        return [
            'id' => (int) $base->id,
            'group_key' => $a['group_key'] ?? null,
            'title' => $a['title'] ?? null,
            'description' => $a['description'] ?? null,
            'date' => $a['date'] ?? null,
            'time' => $a['time'] ?? null,
            'timezone' => $a['timezone'] ?? null,
            'starts_at' => $start?->toIso8601String(),
            'ends_at' => $end?->toIso8601String(),
            'duration_minutes' => MeetingsModule::durationOf($base),
            'place_type' => $inPerson ? 'in_person' : 'online',
            'link' => $inPerson ? '' : (string) ($a['link'] ?? ''),
            'location_address' => $inPerson ? ($a['location_address'] ?? null) : null,
            'location_lat' => $inPerson && isset($a['location_lat']) ? (float) $a['location_lat'] : null,
            'location_lng' => $inPerson && isset($a['location_lng']) ? (float) $a['location_lng'] : null,
            'map_url' => $inPerson ? MeetingsModule::mapUrl($a['location_lat'] ?? null, $a['location_lng'] ?? null) : null,
            'host' => ['id' => (int) $first->host_id, 'name' => $first->host_name],
            'booked_by' => isset($a['booked_by']) ? (int) $a['booked_by'] : null,
            'is_host' => $isHost,
            'my_response' => $mine ? self::responseOf($mine) : null,
            'my_attendance' => $mine ? ($mine->getAttributes()['attendance'] ?? null) : null,
            'status' => $isHost || ! $mine ? ($anyLive ? 'active' : 'cancelled') : self::responseOf($mine),
            'cancel_reason' => $base->status === 'cancelled' ? ($a['cancel_reason'] ?? null) : null,
            'attendees' => $attendees,
            'linked' => Linkables::describe($a['linkable_type'] ?? null, isset($a['linkable_id']) ? (int) $a['linkable_id'] : null, $viewer, $linkedOpen),
            'organization_id' => $organizationId,
            'program_id' => isset($a['program_id']) ? (int) $a['program_id'] : null,
            'application_id' => isset($a['application_id']) ? (int) $a['application_id'] : null,
            'sequence' => (int) ($a['sequence'] ?? 0),
            'bucket' => ! $anyLive || ($mine && ! self::live($mine)) ? 'cancelled' : ($start && $start->isFuture() ? 'upcoming' : 'past'),
            'actions' => [
                'change' => $hostCanEdit,
                'cancel' => $hostCanEdit || ($mine !== null && self::live($mine)),
                'respond' => $mine !== null && $mine->status !== 'cancelled',
                'mark_attendance' => $isHost && $started && $anyLive,
                'share' => $participant && $anyLive,
                'calendar' => $participant,
            ],
        ];
    }
}
