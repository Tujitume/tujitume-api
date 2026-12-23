<?php

namespace App\Modules\Calendar\Services;

use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use Illuminate\Database\Eloquent\Builder;

/**
 * Attendance reports: per session (invited, each status, the attendance rate) and per person (sessions expected,
 * attended, percent), for the sessions a filtered query gives. Cancelled and draft sessions do not count.
 */
class ReportService
{
    public const MAX_SESSIONS = 500;

    public function attendance(Builder $sessions): array
    {
        $list = (clone $sessions)->whereIn('status', ['scheduled', 'completed'])->orderBy('starts_at')->limit(self::MAX_SESSIONS)->get();
        $attendees = SessionAttendee::whereIn('session_id', $list->pluck('id'))->get();
        $bySession = $attendees->groupBy('session_id');

        $rows = [];
        $totals = array_fill_keys(SessionAttendee::STATUSES, 0);
        foreach ($list as $session) {
            $mine = $bySession[$session->id] ?? collect();
            $counts = array_fill_keys(SessionAttendee::STATUSES, 0);
            foreach ($mine as $a) {
                $counts[$a->status] = ($counts[$a->status] ?? 0) + 1;
                $totals[$a->status] = ($totals[$a->status] ?? 0) + 1;
            }
            $attended = $mine->filter(fn (SessionAttendee $a) => $a->attended((string) $session->completion_rule))->count();
            $marked = $mine->count() - $counts['expected'];
            $rows[] = [
                'id' => (int) $session->id,
                'title' => $session->title,
                'activity_type' => $session->activity_type,
                'status' => \App\Support\ApiContract::statusMeta('calendar_session', $session->status),
                'starts_at' => $session->starts_at->copy()->utc()->toIso8601String(),
                'program_id' => $session->program_id ? (int) $session->program_id : null,
                'invited' => $mine->count(),
                'counts' => $counts,
                'attended' => $attended,
                'rate' => $marked > 0 ? round($attended * 100 / $mine->count(), 1) : null,
            ];
        }

        $rules = $list->pluck('completion_rule', 'id');
        $people = [];
        foreach ($attendees as $a) {
            $key = $a->identity();
            $people[$key] ??= ['user_id' => $a->user_id ? (int) $a->user_id : null, 'name' => $a->name, 'expected' => 0, 'attended' => 0, 'excused' => 0, 'absent' => 0];
            $session = $list->firstWhere('id', $a->session_id);
            if ($session && $session->status === 'completed') {
                $people[$key]['expected']++;
                $people[$key]['attended'] += $a->attended((string) ($rules[$a->session_id] ?? 'attended')) ? 1 : 0;
                $people[$key]['excused'] += $a->status === 'excused' ? 1 : 0;
                $people[$key]['absent'] += $a->status === 'absent' ? 1 : 0;
            }
        }
        $people = array_values(array_map(fn ($p) => $p + ['percent' => $p['expected'] ? round($p['attended'] * 100 / $p['expected'], 1) : null], $people));
        usort($people, fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']));

        $completed = $list->where('status', 'completed');
        $expectedInCompleted = $attendees->whereIn('session_id', $completed->pluck('id'))->count();
        $attendedInCompleted = $attendees->whereIn('session_id', $completed->pluck('id'))->filter(fn (SessionAttendee $a) => $a->attended((string) ($rules[$a->session_id] ?? 'attended')))->count();

        return [
            'sessions' => $rows,
            'people' => $people,
            'totals' => $totals + [
                'sessions' => $list->count(),
                'completed_sessions' => $completed->count(),
                'invited' => $attendees->count(),
                'rate' => $expectedInCompleted ? round($attendedInCompleted * 100 / $expectedInCompleted, 1) : null,
            ],
            'truncated' => $list->count() >= self::MAX_SESSIONS,
        ];
    }

    /** One CSV row per person per session (personal data: the export is audited by the controller) */
    public function csv(Builder $sessions): array
    {
        $list = (clone $sessions)->whereIn('status', ['scheduled', 'completed'])->orderBy('starts_at')->limit(self::MAX_SESSIONS)->get()->keyBy('id');
        $lines = [['Session', 'Type', 'Starts (UTC)', 'Time zone', 'Session status', 'Name', 'Email', 'Invited as', 'Attendance', 'Checked in (UTC)', 'Method', 'Note']];
        SessionAttendee::whereIn('session_id', $list->keys())->orderBy('session_id')->orderBy('name')->each(function (SessionAttendee $a) use (&$lines, $list) {
            $s = $list[$a->session_id];
            $lines[] = [$s->title, $s->activity_type, $s->starts_at->copy()->utc()->format('Y-m-d H:i'), $s->timezone, $s->status, $a->name, $a->email,
                $a->source, $a->status, $a->checked_in_at?->copy()->utc()->format('Y-m-d H:i'), $a->checkin_method, $a->note];
        });

        $out = fopen('php://temp', 'r+');
        foreach ($lines as $line) {
            fputcsv($out, array_map(fn ($v) => $this->safe($v), $line));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return ['csv' => (string) $csv, 'rows' => count($lines) - 1, 'sessions' => $list->count()];
    }

    /** A cell that starts with = + - @ would run as a formula in a spreadsheet: prefix it */
    private function safe($value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
