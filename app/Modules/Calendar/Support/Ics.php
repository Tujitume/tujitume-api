<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Calendar\Models\CalendarSession;

/**
 * Calendar files (RFC 5545) for a session: METHOD:REQUEST for an invitation or an update (SEQUENCE raised on every
 * change), METHOD:CANCEL when it is cancelled or the person was removed. They open in Google Calendar, Outlook and
 * phones (Q-18).
 */
final class Ics
{
    public const REQUEST = 'REQUEST';
    public const CANCEL = 'CANCEL';
    public const PUBLISH = 'PUBLISH';

    public static function forSession(CalendarSession $session, string $method = self::REQUEST, ?string $attendeeEmail = null, ?string $attendeeName = null): string
    {
        $cancelled = $method === self::CANCEL || $session->status === 'cancelled';
        $organizer = (string) config('mail.from.address', 'no-reply@tujitume.com');
        $organizerName = (string) config('mail.from.name', 'Tujitume');
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Tujitume//Program Calendar//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:'.$method,
            'BEGIN:VEVENT',
            'UID:'.$session->uid,
            'SEQUENCE:'.(int) $session->sequence,
            'DTSTAMP:'.gmdate('Ymd\THis\Z'),
            'DTSTART:'.$session->starts_at->copy()->utc()->format('Ymd\THis\Z'),
            'DTEND:'.$session->ends_at->copy()->utc()->format('Ymd\THis\Z'),
            'SUMMARY:'.self::text($session->title),
            'DESCRIPTION:'.self::text(self::description($session)),
            'STATUS:'.($cancelled ? 'CANCELLED' : 'CONFIRMED'),
            'TRANSP:OPAQUE',
            'ORGANIZER;CN='.self::param($organizerName).':mailto:'.$organizer,
        ];
        $location = self::location($session);
        if ($location !== '') {
            $lines[] = 'LOCATION:'.self::text($location);
        }
        if ($session->latitude !== null && $session->longitude !== null) {
            $lines[] = 'GEO:'.round((float) $session->latitude, 6).';'.round((float) $session->longitude, 6);
        }
        if ($session->isVirtual() && $session->virtual_url) {
            $lines[] = 'URL:'.self::text($session->virtual_url);
        }
        if ($attendeeEmail) {
            $lines[] = 'ATTENDEE;CN='.self::param($attendeeName ?: $attendeeEmail).';ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=FALSE:mailto:'.$attendeeEmail;
        }
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines))."\r\n";
    }

    public static function filename(CalendarSession $session): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($session->title)), '-');

        return ($slug !== '' ? substr($slug, 0, 60) : 'session').'.ics';
    }

    private static function description(CalendarSession $session): string
    {
        $parts = [];
        if ($session->instructions) {
            $parts[] = (string) $session->instructions;
        }
        if ($session->isVirtual() && $session->virtual_url) {
            $parts[] = 'Join: '.$session->virtual_url;
        }
        if ($session->virtual_notes) {
            $parts[] = (string) $session->virtual_notes;
        }
        if ($session->map_url) {
            $parts[] = 'Map: '.$session->map_url;
        }

        return implode("\n\n", $parts);
    }

    private static function location(CalendarSession $session): string
    {
        $place = array_filter([$session->venue_name, $session->venue_address]);
        if ($session->isPhysical() && $place) {
            return implode(', ', $place);
        }

        return $session->isVirtual() && $session->virtual_url ? (string) $session->virtual_url : '';
    }

    /** TEXT value escaping (RFC 5545 3.3.11) */
    private static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    private static function param(string $value): string
    {
        return '"'.str_replace(['"', "\r", "\n"], ["'", ' ', ' '], $value).'"';
    }

    /** Lines longer than 75 octets are folded (a CRLF and a space), never inside a UTF-8 character */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $current = '';
        $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($line);
        foreach ($chars as $char) {
            $limit = $out === '' ? 75 : 74;
            if (strlen($current) + strlen($char) > $limit) {
                $out .= ($out === '' ? '' : "\r\n ").$current;
                $current = '';
            }
            $current .= $char;
        }

        return $out.($out === '' ? '' : "\r\n ").$current;
    }
}
