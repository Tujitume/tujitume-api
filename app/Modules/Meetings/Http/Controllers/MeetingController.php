<?php

namespace App\Modules\Meetings\Http\Controllers;

use App\Http\Resources\ApiResponseResource;
use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Modules\Meetings\Exceptions\MeetingException;
use App\Modules\Meetings\Services\MeetingService;
use App\Modules\Meetings\Support\Linkables;
use App\Modules\Meetings\Support\MeetingAccess;
use App\Modules\Meetings\Support\MeetingCards;
use App\Modules\Meetings\Support\MeetingIcs;
use App\Modules\Meetings\Support\MeetingPayload;
use App\Modules\Meetings\Support\MeetingsModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;

/**
 * The shared Meetings routes added in Phase 10B (routes/api/meetings.php). Behind the meetings platform switch.
 * A meeting is found by any of its rows' ids; only its participants (and people who may see its linked record) know
 * it exists: everyone else gets 404.
 */
class MeetingController extends Controller
{
    public function __construct(private MeetingService $meetings)
    {
    }

    /** @return array{0: Meeting, 1: Collection} the row and every row of its meeting */
    private function load(Request $request, $id): array
    {
        if (! MeetingsModule::ready()) {
            throw new MeetingException('not_found');
        }
        $meeting = is_numeric($id) ? Meeting::find((int) $id) : null;
        if (! $meeting) {
            throw new MeetingException('not_found');
        }
        $rows = $this->meetings->rowsOf($meeting);
        if (! MeetingAccess::canView($request->user(), $rows)) {
            throw new MeetingException('not_found');
        }

        return [$meeting, $rows];
    }

    private function ok(string $message, $data = null, int $status = 200): JsonResponse
    {
        return ApiResponseResource::success($message, $data, $status);
    }

    /** GET meetings/{meeting}: the meeting from the viewer's side */
    public function show(Request $request, $meeting)
    {
        [, $rows] = $this->load($request, $meeting);

        return $this->ok('Meeting.', MeetingPayload::for($rows, $request->user()));
    }

    /** PATCH meetings/{meeting}: the host moves or edits the whole meeting */
    public function update(Request $request, $meeting)
    {
        [$row, $rows] = $this->load($request, $meeting);
        $user = $request->user();
        if (! MeetingAccess::isHost($user, $rows)) {
            throw new MeetingException('not_allowed', 'Only the host can change this meeting.');
        }
        $attributes = $row->getAttributes();
        MeetingAccess::checkTeamLevel($user, isset($attributes['organization_id']) ? (int) $attributes['organization_id'] : null, 'meetings.edit', isset($attributes['program_id']) ? (int) $attributes['program_id'] : null);

        $data = $request->validate([
            'date' => 'sometimes|date_format:Y-m-d',
            'time' => 'sometimes|date_format:H:i',
            'timezone' => 'sometimes|nullable|string|timezone:all',
            'duration_minutes' => 'sometimes|integer|in:30,60,90,120',
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|nullable|string|max:1000',
            'place_type' => 'sometimes|in:online,in_person',
            'link' => 'sometimes|nullable|url|max:200',
            'location_address' => 'sometimes|nullable|string|max:500',
            'location_lat' => 'sometimes|nullable|numeric|between:-90,90',
            'location_lng' => 'sometimes|nullable|numeric|between:-180,180',
        ]);
        $fresh = $this->meetings->change($row, $data, $user);

        return $this->ok('Meeting changed. Everyone in it has been told.', MeetingPayload::for($fresh, $user));
    }

    /** POST meetings/{meeting}/attendance: the host marks this person's row attended or missed, after the start */
    public function attendance(Request $request, $meeting)
    {
        [$row, $rows] = $this->load($request, $meeting);
        $data = $request->validate([
            'attendance' => 'required|in:attended,missed',
            'note' => 'nullable|string|max:500',
        ]);
        $this->meetings->markAttendance($row, $request->user(), $data['attendance'], $data['note'] ?? null);

        return $this->ok($data['attendance'] === 'missed' ? 'Marked as missed. They have been told.' : 'Marked as attended.',
            MeetingPayload::for($this->meetings->rowsOf($row), $request->user()));
    }

    /** GET meetings/{meeting}/ics: a calendar file with the real length, place and sequence */
    public function ics(Request $request, $meeting)
    {
        [$row, $rows] = $this->load($request, $meeting);
        $mine = MeetingAccess::rowOf($request->user(), $rows);

        return response(MeetingIcs::build($rows, $mine), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.MeetingIcs::filename($row).'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** POST meetings/{meeting}/share {to_id}: posts the meeting card in the chat with another person in the meeting */
    public function share(Request $request, $meeting)
    {
        [$row] = $this->load($request, $meeting);
        $data = $request->validate(['to_id' => 'required|integer|exists:users,id']);
        $message = MeetingCards::post($request->user(), $row, (int) $data['to_id']);
        $to = User::find((int) $data['to_id']);

        return $this->ok('Shared in the chat with '.(MeetingsModule::name($to) ?: 'them').'.', [
            'message_id' => (int) $message->id,
            'to_id' => (int) $message->to_id,
            'type' => $message->type,
            'meeting_id' => (int) $message->meeting_id,
        ], 201);
    }

    /** GET meetings/linked/{type}/{id}: the meetings of a record, for people who may see the record */
    public function linked(Request $request, string $type, $id)
    {
        $id = (int) $id;
        $anchors = Linkables::anchors($type, $id);
        if (! MeetingsModule::ready() || $anchors === null || ! MeetingsModule::onFor($anchors['organization_id'])) {
            throw new MeetingException('not_found', 'Not found.');
        }
        $user = $request->user();
        $rows = $this->meetings->forLinkable($type, $id);
        $mayView = Linkables::canView($user, $type, $id);
        $items = [];
        foreach ($rows->groupBy(fn (Meeting $row) => $row->getAttributes()['group_key'] ?: 'row:'.$row->id) as $group) {
            if ($mayView || MeetingAccess::isParticipant($user, $group)) {
                $items[] = MeetingPayload::for($group->values(), $user);
            }
        }
        if (! $mayView && ! $items) {
            throw new MeetingException('not_found', 'Not found.');
        }

        return $this->ok('Meetings.', [
            'linked' => Linkables::describe($type, $id, $user, true),
            'items' => $items,
        ]);
    }
}
