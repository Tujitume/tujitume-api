<?php

namespace App\Modules\Trainers\Support;

use App\Service\Misc\ErrorLogService;
use Illuminate\Support\Carbon;

/**
 * The trainer's sessions and their attendance, read from the Calendar module (Phase 4) when it is installed:
 * App\Modules\Calendar\Support\SessionDirectory::forFacilitator($userId, $organizationId) and ::attendanceOf($sessionId).
 * Without it every answer is empty. The answers are normalized here, so the rest of this module never depends on the
 * Calendar module's shapes. Bound in the container: tests replace it with fixed sessions.
 */
class TrainerSessions
{
    public const DIRECTORY = 'App\\Modules\\Calendar\\Support\\SessionDirectory';

    public const SESSION_MODEL = 'App\\Modules\\Calendar\\Models\\CalendarSession';

    /** Statuses that mean "attended" in an attendance record (Calendar: expected, present, late, absent, excused) */
    private const ATTENDED = ['present', 'attended', 'late', 'checked_in'];

    /** Not counted at all */
    private const EXCUSED = ['excused'];

    public function available(): bool
    {
        return class_exists(self::DIRECTORY) && method_exists(self::DIRECTORY, 'forFacilitator');
    }

    /**
     * @return list<array{id:int, title:?string, starts_at:?string, ends_at:?string, status:?string, program_id:?int, cohort_id:?int, location:?string, delivered:bool}>
     */
    public function forFacilitator(int $userId, int $organizationId): array
    {
        if (! $this->available()) {
            return [];
        }
        try {
            $rows = call_user_func([self::DIRECTORY, 'forFacilitator'], $userId, $organizationId);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['trainers' => 'sessions']);

            return [];
        }
        $out = [];
        foreach ($rows ?? [] as $row) {
            $session = $this->normalize($row);
            if ($session && $session['status'] !== 'draft') {
                $out[] = $session;
            }
        }
        usort($out, fn ($a, $b) => strcmp((string) $a['starts_at'], (string) $b['starts_at']));

        return $out;
    }

    /** @return list<array{user_id:int, attended:bool, status:?string}> (excused people are left out) */
    public function attendanceOf(int $sessionId): array
    {
        if (! class_exists(self::DIRECTORY) || ! method_exists(self::DIRECTORY, 'attendanceOf')) {
            return [];
        }
        try {
            $rows = call_user_func([self::DIRECTORY, 'attendanceOf'], $sessionId);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['trainers' => 'attendance']);

            return [];
        }
        $out = [];
        foreach ($rows ?? [] as $key => $row) {
            if (is_scalar($row) && is_numeric($key)) {
                $row = ['user_id' => (int) $key, 'status' => (string) $row]; // the Calendar module answers user_id => status
            }
            $row = $this->toArray($row);
            $userId = (int) ($row['user_id'] ?? $row['participant_user_id'] ?? 0);
            if (! $userId) {
                continue;
            }
            $status = isset($row['status']) ? strtolower((string) $row['status']) : null;
            if (in_array($status, self::EXCUSED, true)) {
                continue;
            }
            $attended = array_key_exists('attended', $row) ? (bool) $row['attended']
                : ($status !== null && in_array($status, self::ATTENDED, true)) || ! empty($row['checked_in_at']);
            $out[] = ['user_id' => $userId, 'attended' => $attended, 'status' => $status];
        }

        return $out;
    }

    /**
     * One session (Calendar's CalendarSession, read only) with its organization and facilitator, or null.
     *
     * @return array{id:int, organization_id:int, facilitator_user_id:?int, title:?string, starts_at:?string, ends_at:?string, status:?string, program_id:?int, cohort_id:?int, location:?string, delivered:bool}|null
     */
    public function session(int $sessionId): ?array
    {
        if (! class_exists(self::SESSION_MODEL)) {
            return null;
        }
        try {
            $row = call_user_func([self::SESSION_MODEL, 'query'])->find($sessionId);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['trainers' => 'session']);

            return null;
        }
        if (! $row) {
            return null;
        }
        $session = $this->normalize($row);

        return $session ? $session + [
            'organization_id' => (int) $row->organization_id,
            'facilitator_user_id' => $row->facilitator_user_id ? (int) $row->facilitator_user_id : null,
        ] : null;
    }

    public function attended(int $sessionId, int $userId): bool
    {
        foreach ($this->attendanceOf($sessionId) as $row) {
            if ($row['user_id'] === $userId && $row['attended']) {
                return true;
            }
        }

        return false;
    }

    /** {attended, absent, total, rate} for a session (rate null when nobody was expected) */
    public function attendanceSummary(int $sessionId): array
    {
        $rows = $this->attendanceOf($sessionId);
        $attended = count(array_filter($rows, fn ($r) => $r['attended']));
        $total = count($rows);

        return ['attended' => $attended, 'absent' => $total - $attended, 'total' => $total, 'rate' => $total ? round($attended / $total, 4) : null];
    }

    private function normalize($row): ?array
    {
        $row = $this->toArray($row);
        $id = (int) ($row['id'] ?? $row['session_id'] ?? 0);
        if (! $id) {
            return null;
        }
        $starts = $this->time($row['starts_at'] ?? $row['start_at'] ?? null);
        $ends = $this->time($row['ends_at'] ?? $row['end_at'] ?? null);
        $status = isset($row['status']) ? (string) $row['status'] : null;
        $delivered = in_array($status, ['completed', 'held', 'done', 'delivered'], true)
            || ($status !== 'cancelled' && $ends !== null && Carbon::parse($ends)->isPast());

        return [
            'id' => $id,
            'title' => isset($row['title']) ? (string) $row['title'] : (isset($row['name']) ? (string) $row['name'] : null),
            'starts_at' => $starts,
            'ends_at' => $ends,
            'status' => $status,
            'program_id' => isset($row['program_id']) ? (int) $row['program_id'] : null,
            'cohort_id' => isset($row['cohort_id']) ? (int) $row['cohort_id'] : null,
            'location' => isset($row['location']) ? (string) $row['location'] : (isset($row['venue_name']) ? (string) $row['venue_name'] : (isset($row['venue']) ? (string) $row['venue'] : null)),
            'format' => isset($row['format']) ? (string) $row['format'] : null,
            'delivered' => $delivered,
        ];
    }

    private function toArray($row): array
    {
        if (is_array($row)) {
            return $row;
        }
        if (is_object($row) && method_exists($row, 'toArray')) {
            return (array) $row->toArray();
        }

        return is_object($row) ? get_object_vars($row) : [];
    }

    private function time($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->toISOString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
