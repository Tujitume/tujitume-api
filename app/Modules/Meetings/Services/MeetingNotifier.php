<?php

namespace App\Modules\Meetings\Services;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Modules\Meetings\Support\Linkables;
use App\Modules\Meetings\Support\MeetingsModule;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;
use Illuminate\Support\Collection;

/**
 * Notices (in the app, with live push) and emails about meetings. Kinds:
 *   invited    a pending invitation (today's text, unchanged)
 *   booked     a booking that needs no answer (linked sessions, site visits)
 *   accepted, declined   an invitee answered (today's text, unchanged)
 *   reminder   24 hours and 1 hour before the start
 *   changed    the time, length, place or details changed
 *   cancelled  cancelled (today's text; the reason is added when one was given)
 *   missed     the host marked the person as missed
 * One email view (resources/views/meeting_update.blade.php). Every notice is best effort: it never fails the action.
 * The link of every notice is "meeting" (the app opens the person's Meetings page), as today.
 */
class MeetingNotifier
{
    public const KINDS = ['invited', 'booked', 'accepted', 'declined', 'reminder', 'changed', 'cancelled', 'missed'];

    private function notices(): NotificationService
    {
        return new NotificationService();
    }

    private function notice(int $to, int $from, string $text, array $context = []): void
    {
        try {
            $this->notices()->create($to, $from, $text, 'meeting', 'meeting');
        } catch (\Throwable $e) {
            ErrorLogService::report($e, $context);
        }
    }

    /** A new meeting's rows were saved */
    public function booked(Collection $rows, User $host, User $bookedBy): void
    {
        if ($rows->isEmpty()) {
            return;
        }
        $first = $rows->first();
        $hostName = MeetingsModule::name($host);
        $clients = User::whereIn('id', $rows->pluck('client_id')->all())->get()->keyBy('id');

        if ($first->status !== 'accepted') {
            foreach ($rows as $row) {
                $client = $clients->get((int) $row->client_id);
                if (! $client) {
                    continue;
                }
                $when = MeetingsModule::when($row, $client);
                $this->notice($client->id, $host->id,
                    "New meeting invitation\n{$hostName} invited you to \"{$row->title}\" on {$when}. Accept or decline it in Meetings.",
                    ['meeting_id' => $row->id]);
                $this->email($row, $client, $host, 'invited');
            }
            $count = $rows->count();
            $this->notice($host->id, $host->id,
                "Meeting scheduled\n\"{$first->title}\" was sent to {$count} ".($count === 1 ? 'person' : 'people').'. You will be told when they respond.',
                ['host_id' => $host->id]);

            return;
        }

        // Booked without an answer needed: everyone but the person who booked it is told
        $bookerName = MeetingsModule::name($bookedBy);
        $people = collect([$host])->merge($clients->values())->unique('id');
        foreach ($people as $person) {
            $row = (int) $person->id === (int) $host->id ? $first : ($rows->firstWhere('client_id', $person->id) ?? $first);
            $when = MeetingsModule::when($row, $person);
            if ((int) $person->id === (int) $bookedBy->id) {
                $this->notice($person->id, $bookedBy->id, "Meeting booked\n\"{$row->title}\" on {$when} is in your Meetings.", ['meeting_id' => $row->id]);
                continue;
            }
            $this->notice($person->id, $bookedBy->id, "Meeting booked\n{$bookerName} booked \"{$row->title}\" with you on {$when}.", ['meeting_id' => $row->id]);
            $this->email($row, $person, $bookedBy, 'booked');
        }
    }

    /** An invitee accepted or declined (today's notice and email to the host) */
    public function answered(Meeting $row, User $by, string $response): void
    {
        $host = User::find($row->host_id);
        if (! $host) {
            return;
        }
        $name = MeetingsModule::name($by);
        $verb = $response === 'accepted' ? 'accepted' : 'declined';
        $this->notice($host->id, $by->id, "Meeting {$verb}\n{$name} {$verb} \"{$row->title}\" on ".MeetingsModule::when($row, $host).'.', ['meeting_id' => $row->id]);
        $this->email($row, $host, $by, $response);
    }

    /**
     * The meeting changed. Everyone in it but the person who changed it is told (people who declined or were cancelled
     * are left alone).
     */
    public function changed(Collection $rows, User $by): void
    {
        foreach ($this->people($rows, $by) as [$person, $row]) {
            $when = MeetingsModule::when($row, $person);
            $this->notice($person->id, $by->id,
                "Meeting changed\n".MeetingsModule::name($by)." changed \"{$row->title}\". It is now on {$when}.",
                ['meeting_id' => $row->id]);
            $this->email($row, $person, $by, 'changed');
        }
    }

    /**
     * Rows were cancelled. $wasLive: the rows that were still pending or accepted before (someone who had already
     * declined does not hear about it again).
     */
    public function cancelled(Collection $rows, User $by, ?string $reason, Collection $wasLive): void
    {
        $name = MeetingsModule::name($by);
        $suffix = $reason !== null && trim($reason) !== '' ? ' Reason: '.trim($reason) : '';
        $told = [];
        foreach ($rows as $row) {
            $targets = [];
            if ((int) $by->id !== (int) $row->client_id && $wasLive->contains((int) $row->id)) {
                $targets[] = (int) $row->client_id;
            }
            if ((int) $by->id !== (int) $row->host_id) {
                $targets[] = (int) $row->host_id;
            }
            foreach ($targets as $id) {
                if (isset($told[$id])) {
                    continue;
                }
                $told[$id] = true;
                $person = User::find($id);
                if (! $person) {
                    continue;
                }
                $this->notice($person->id, $by->id,
                    "Meeting cancelled\n{$name} cancelled \"{$row->title}\" on ".MeetingsModule::when($row, $person).'.'.$suffix,
                    ['meeting_id' => $row->id]);
                $this->email($row, $person, $by, 'cancelled', $reason);
            }
        }
    }

    /** A reminder before the start ("in 24 hours" or "in 1 hour") */
    public function reminder(Meeting $row, User $person, string $which): void
    {
        $when = MeetingsModule::when($row, $person);
        $lead = $which === 'day' ? 'tomorrow' : 'in about an hour';
        $this->notice($person->id, (int) $row->host_id,
            "Meeting reminder\n\"{$row->title}\" starts {$lead}, on {$when}.",
            ['meeting_id' => $row->id]);
        $host = User::find($row->host_id) ?? $person;
        $this->email($row, $person, $host, 'reminder', null, $which);
    }

    /** The host marked someone as missed */
    public function missed(Meeting $row, User $host): void
    {
        $client = User::find($row->client_id);
        if (! $client) {
            return;
        }
        $this->notice($client->id, $host->id,
            "Marked as missed\n".MeetingsModule::name($host)." marked you as missed for \"{$row->title}\" on ".MeetingsModule::when($row, $client).'.',
            ['meeting_id' => $row->id]);
        $this->email($row, $client, $host, 'missed');
    }

    /** [[User, Meeting row]] of the live participants other than $by */
    private function people(Collection $rows, User $by): array
    {
        $out = [];
        $live = $rows->filter(fn (Meeting $row) => ! in_array($row->status, ['cancelled', 'declined'], true));
        $first = $live->first() ?? $rows->first();
        if ($first && (int) $first->host_id !== (int) $by->id && ($host = User::find($first->host_id))) {
            $out[] = [$host, $first];
        }
        foreach ($live as $row) {
            if ((int) $row->client_id === (int) $by->id) {
                continue;
            }
            $client = User::find($row->client_id);
            if ($client) {
                $out[] = [$client, $row];
            }
        }

        return $out;
    }

    /**
     * Emails a person about a meeting. Best effort, it never fails the action. While the switch is off the data is
     * exactly today's (invited, cancelled, accepted, declined).
     */
    public function email(Meeting $meeting, ?User $recipient, User $actor, string $kind, ?string $reason = null, ?string $which = null): void
    {
        try {
            if (! $recipient || ! $recipient->email) {
                return;
            }

            $actorName = MeetingsModule::name($actor) ?: 'Someone';
            [$title, $body] = match ($kind) {
                'cancelled' => ["{$actorName} cancelled your meeting", "{$actorName} has cancelled the meeting below."],
                'accepted' => ["{$actorName} accepted your meeting", "{$actorName} accepted your invitation to the meeting below."],
                'declined' => ["{$actorName} declined your meeting", "{$actorName} cannot join the meeting below. You can message them to agree a new time."],
                'booked' => ["{$actorName} booked a meeting with you", "{$actorName} booked the meeting below with you. It is in your Meetings."],
                'changed' => ["{$actorName} changed your meeting", "{$actorName} changed the meeting below. Please check the new details."],
                'reminder' => [$which === 'day' ? 'Your meeting is tomorrow' : 'Your meeting starts soon', $which === 'day' ? 'A reminder: the meeting below is tomorrow.' : 'A reminder: the meeting below starts in about an hour.'],
                'missed' => ["{$actorName} marked you as missed", "{$actorName} marked you as missed for the meeting below. You can message them to agree a new time."],
                default => ["{$actorName} scheduled a meeting with you", "{$actorName} invited you to the meeting below. Please accept or decline it in Meetings."],
            };

            $data = [
                'title' => $title,
                'body' => $body,
                'recipientName' => $recipient->first_name ?: ($recipient->display_name ?: 'there'),
                'meeting_title' => $meeting->title,
                'when' => MeetingsModule::when($meeting, $recipient),
                'otherName' => $actorName,
                'description' => $meeting->description,
                'kind' => $kind,
                'cancelled' => $kind === 'cancelled',
                'joinUrl' => $meeting->link,
            ];

            if (MeetingsModule::active()) {
                $attributes = $meeting->getAttributes();
                $inPerson = ($attributes['place_type'] ?? 'online') === 'in_person';
                $data['length'] = MeetingsModule::lengthLabel(MeetingsModule::durationOf($meeting));
                $data['inPerson'] = $inPerson;
                $data['address'] = $inPerson ? ($attributes['location_address'] ?? null) : null;
                $data['mapUrl'] = $inPerson ? MeetingsModule::mapUrl($attributes['location_lat'] ?? null, $attributes['location_lng'] ?? null) : null;
                $data['reason'] = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
                $linked = Linkables::describe($attributes['linkable_type'] ?? null, isset($attributes['linkable_id']) ? (int) $attributes['linkable_id'] : null, $recipient, true);
                $data['linkedTitle'] = $linked['title'] ?? null;
                if ($inPerson) {
                    $data['joinUrl'] = '';
                }
            }

            (new EmailService())->send($title, 'meeting_update', $data, $recipient->email);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['meeting_id' => $meeting->id]);
        }
    }
}
