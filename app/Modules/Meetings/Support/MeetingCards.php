<?php

namespace App\Modules\Meetings\Support;

use App\Events\ChatNotification;
use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Models\Communication\Messages;
use App\Modules\Meetings\Exceptions\MeetingException;
use App\Modules\Meetings\Services\MeetingService;
use App\Service\Validation\ContactMasker;
use App\Service\Validation\SpamWordChecker;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A meeting card in a one-to-one chat (messages.type = meeting, messages.meeting_id). The card stores the meeting id
 * only; its text is a short fallback ("Meeting: <title>"), so the contact masker never touches a link. Only a
 * participant can post it, only to another participant of the same meeting, and only participants see the meeting
 * through a card (everyone else sees the fallback text).
 */
final class MeetingCards
{
    public const TYPE = 'meeting';

    /** Posts the card from $from to $toId. @throws MeetingException not_found | not_participant | cancelled */
    public static function post(User $from, Meeting $meeting, int $toId): Messages
    {
        if (! MeetingsModule::messagesReady()) {
            throw new MeetingException('not_found', 'Meeting cards are not available yet.', 404);
        }
        $rows = app(MeetingService::class)->rowsOf($meeting);
        if (! MeetingAccess::isParticipant($from, $rows)) {
            throw new MeetingException('not_found', 'Meeting not found.', 404);
        }
        $people = self::participantIds($rows);
        if ($toId === (int) $from->id || ! in_array($toId, $people, true)) {
            throw new MeetingException('not_participant', 'You can share a meeting only with someone in it.', 422);
        }
        if (! $rows->contains(fn (Meeting $row) => MeetingPayload::live($row))) {
            throw new MeetingException('cancelled');
        }

        // The recipient's own invitation when they are invited (so they answer it from the card), else the sender's
        $card = $rows->firstWhere('client_id', $toId) ?? $rows->firstWhere('client_id', (int) $from->id) ?? $rows->first();
        $text = app(SpamWordChecker::class)->censorText(ContactMasker::mask('Meeting: '.(string) $card->title));

        $message = Messages::create([
            'msg' => $text,
            'to_id' => $toId,
            'from_id' => (int) $from->id,
            'type' => self::TYPE,
            'meeting_id' => (int) $card->id,
        ] + (Schema::hasColumn('messages', 'sent_by_id') ? ['sent_by_id' => (int) $from->id] : []));

        try {
            event(new ChatNotification(['message' => 'Encrypted!', 'from_id' => (int) $from->id], $toId));
        } catch (\Throwable $e) {
            Log::warning('Chat broadcast failed: '.$e->getMessage());
        }

        return $message;
    }

    /** @return list<int> the host and every invited person */
    public static function participantIds(Collection $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[(int) $row->host_id] = true;
            $ids[(int) $row->client_id] = true;
        }

        return array_map('intval', array_keys($ids));
    }

    /**
     * Adds `meeting` (what the card shows) to the meeting messages of a chat page, for a viewer who is in the meeting.
     * While the switch is off the new columns are hidden, so the messages read exactly as before.
     */
    public static function present(Collection $messages, int $viewerId): Collection
    {
        if (! MeetingsModule::messagesReady()) {
            return $messages;
        }
        if (! MeetingsModule::active()) {
            return $messages->each(fn ($msg) => $msg->makeHidden(['type', 'meeting_id']));
        }
        $viewer = User::find($viewerId);
        $service = app(MeetingService::class);
        $cache = [];
        foreach ($messages as $msg) {
            if (($msg->type ?? 'text') !== self::TYPE || ! $msg->meeting_id) {
                continue;
            }
            $id = (int) $msg->meeting_id;
            if (! array_key_exists($id, $cache)) {
                $cache[$id] = null;
                $row = Meeting::find($id);
                if ($row && $viewer) {
                    $rows = $service->rowsOf($row);
                    if (MeetingAccess::isParticipant($viewer, $rows)) {
                        $cache[$id] = self::summary($rows, $viewer);
                    }
                }
            }
            $msg->meeting = $cache[$id];
        }

        return $messages;
    }

    /** What a card shows: title, time, length, place, Join, and the viewer's own invitation (to accept or decline) */
    public static function summary(Collection $rows, User $viewer): array
    {
        $full = MeetingPayload::for($rows, $viewer);
        $mine = MeetingAccess::rowOf($viewer, $rows);

        return [
            'id' => $full['id'],
            'title' => $full['title'],
            'date' => $full['date'],
            'time' => $full['time'],
            'timezone' => $full['timezone'],
            'starts_at' => $full['starts_at'],
            'ends_at' => $full['ends_at'],
            'duration_minutes' => $full['duration_minutes'],
            'place_type' => $full['place_type'],
            'link' => $full['link'],
            'location_address' => $full['location_address'],
            'map_url' => $full['map_url'],
            'host' => $full['host'],
            'is_host' => $full['is_host'],
            'status' => $full['status'],
            'my_response' => $full['my_response'],
            'my_row_id' => $mine ? (int) $mine->id : null,
            'can_respond' => $mine !== null && $mine->status !== 'cancelled' && $full['bucket'] === 'upcoming',
            'bucket' => $full['bucket'],
        ];
    }
}
