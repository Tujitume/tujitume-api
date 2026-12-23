<?php

namespace App\Modules\Meetings\Support;

use App\Models\Communication\Meeting;
use Illuminate\Support\Collection;

/**
 * A calendar file (RFC 5545) for one meeting: its real length, place (address or link, map pin as GEO) and sequence,
 * so a changed meeting updates the event already in the person's calendar. One UID per meeting (its group_key).
 */
final class MeetingIcs
{
    public static function build(Collection $rows, ?Meeting $mine = null): string
    {
        /** @var Meeting $first */
        $first = $mine ?? $rows->first();
        $attributes = $first->getAttributes();
        $start = MeetingsModule::startsAt($first) ?? now()->utc();
        $end = $start->copy()->addMinutes(MeetingsModule::durationOf($first));
        $cancelled = $mine
            ? in_array($mine->status, ['cancelled', 'declined'], true)
            : $rows->every(fn (Meeting $row) => in_array($row->status, ['cancelled', 'declined'], true));
        $inPerson = ($attributes['place_type'] ?? 'online') === 'in_person';
        $link = trim((string) ($attributes['link'] ?? ''));
        $uid = ($attributes['group_key'] ?? null) ?: 'meeting-'.$first->id;

        $description = [];
        if (! empty($attributes['description'])) {
            $description[] = (string) $attributes['description'];
        }
        if (! $inPerson && $link !== '') {
            $description[] = 'Join: '.$link;
        }
        $map = $inPerson ? MeetingsModule::mapUrl($attributes['location_lat'] ?? null, $attributes['location_lng'] ?? null) : null;
        if ($map) {
            $description[] = 'Map: '.$map;
        }

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Tujitume//Meetings//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:'.$uid.'@tujitume',
            'SEQUENCE:'.(int) ($attributes['sequence'] ?? 0),
            'DTSTAMP:'.gmdate('Ymd\THis\Z'),
            'DTSTART:'.$start->copy()->utc()->format('Ymd\THis\Z'),
            'DTEND:'.$end->copy()->utc()->format('Ymd\THis\Z'),
            'SUMMARY:'.self::text((string) ($attributes['title'] ?? 'Meeting')),
            'STATUS:'.($cancelled ? 'CANCELLED' : 'CONFIRMED'),
            'TRANSP:OPAQUE',
            'ORGANIZER;CN='.self::param((string) ($attributes['host_name'] ?? 'Tujitume')).':mailto:'.config('mail.from.address', 'no-reply@tujitume.com'),
        ];
        if ($description) {
            $lines[] = 'DESCRIPTION:'.self::text(implode("\n\n", $description));
        }
        $location = $inPerson ? trim((string) ($attributes['location_address'] ?? '')) : $link;
        if ($location !== '') {
            $lines[] = 'LOCATION:'.self::text($location);
        }
        if ($inPerson && isset($attributes['location_lat'], $attributes['location_lng']) && $attributes['location_lat'] !== null && $attributes['location_lng'] !== null) {
            $lines[] = 'GEO:'.round((float) $attributes['location_lat'], 6).';'.round((float) $attributes['location_lng'], 6);
        }
        if (! $inPerson && $link !== '') {
            $lines[] = 'URL:'.self::text($link);
        }
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines))."\r\n";
    }

    public static function filename(Meeting $meeting): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $meeting->title)), '-');

        return ($slug !== '' ? substr($slug, 0, 60) : 'meeting').'.ics';
    }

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
