<?php

namespace App\Modules\Trainers\Services;

use App\Models\Programs\Program;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Models\TrainerRating;
use App\Modules\Trainers\Support\TrainerSessions;

/**
 * A trainer's performance history: sessions delivered (Calendar), attendance rate, average rating and deliverables on
 * time, in total and per program. Ratings are shown only from config('trainers_module.rating_min_group') (3) up, and
 * comments never with names.
 */
class TrainerPerformance
{
    public function __construct(private TrainerSessions $sessions)
    {
    }

    public static function minGroup(): int
    {
        return max(1, (int) config('trainers_module.rating_min_group', 3));
    }

    /** Sessions with their attendance summary (attended, absent, total, rate) */
    public function sessions(Trainer $trainer): array
    {
        if (! $trainer->user_id) {
            return [];
        }

        return array_map(fn ($s) => $s + ['attendance' => $this->sessions->attendanceSummary($s['id'])],
            $this->sessions->forFacilitator((int) $trainer->user_id, (int) $trainer->organization_id));
    }

    /** {count, average, distribution, comments}: the average, distribution and comments only from the minimum group */
    public function ratings(Trainer $trainer, ?int $programId = null, bool $withComments = true): array
    {
        $rows = TrainerRating::where('trainer_id', $trainer->id)->when($programId, fn ($q) => $q->where('program_id', $programId))
            ->orderByDesc('id')->get(['rating', 'comment', 'created_at']);
        $count = $rows->count();
        $shown = $count >= self::minGroup();
        $distribution = [];
        for ($star = 5; $star >= 1; $star--) {
            $distribution[(string) $star] = $shown ? $rows->where('rating', $star)->count() : null;
        }

        return [
            'count' => $count,
            'average' => $shown ? round((float) $rows->avg('rating'), 2) : null,
            'distribution' => $distribution,
            'shown_from' => self::minGroup(),
            // Without names, newest first
            'comments' => $shown && $withComments
                ? $rows->filter(fn ($r) => $r->comment)->take(50)->map(fn ($r) => ['rating' => (int) $r->rating, 'comment' => $r->comment, 'created_at' => $r->created_at?->toISOString()])->values()->all()
                : [],
        ];
    }

    public function summary(Trainer $trainer, bool $withComments = false): array
    {
        $sessions = $this->sessions($trainer);
        $delivered = array_values(array_filter($sessions, fn ($s) => $s['delivered'] && $s['status'] !== 'cancelled'));
        $upcoming = array_values(array_filter($sessions, fn ($s) => ! $s['delivered'] && $s['status'] !== 'cancelled'));
        $deliverables = TrainerDeliverable::where('trainer_id', $trainer->id)->get();

        $programIds = array_values(array_unique(array_filter(array_merge(
            array_column($sessions, 'program_id'),
            $deliverables->pluck('program_id')->filter()->map(fn ($id) => (int) $id)->all(),
            TrainerRating::where('trainer_id', $trainer->id)->whereNotNull('program_id')->pluck('program_id')->map(fn ($id) => (int) $id)->all(),
            $trainer->assignments()->pluck('program_id')->map(fn ($id) => (int) $id)->all(),
        ))));
        $titles = Program::whereIn('id', $programIds)->pluck('program_title', 'id');

        $byProgram = [];
        foreach ($programIds as $programId) {
            $programSessions = array_values(array_filter($delivered, fn ($s) => $s['program_id'] === $programId));
            $ratings = $this->ratings($trainer, $programId, false);
            $byProgram[] = [
                'program' => ['id' => $programId, 'title' => $titles[$programId] ?? null],
                'sessions_delivered' => count($programSessions),
                'attendance_rate' => $this->attendanceRate($programSessions),
                'rating_count' => $ratings['count'],
                'average_rating' => $ratings['average'],
                'deliverables' => $this->deliverableStats($deliverables->where('program_id', $programId)),
            ];
        }

        $ratings = $this->ratings($trainer, null, $withComments);

        return [
            'sessions_delivered' => count($delivered),
            'sessions_upcoming' => count($upcoming),
            'attendance_rate' => $this->attendanceRate($delivered),
            'ratings' => $ratings,
            'deliverables' => $this->deliverableStats($deliverables),
            'by_program' => $byProgram,
            'calendar_connected' => $this->sessions->available(),
        ];
    }

    private function attendanceRate(array $sessions): ?float
    {
        $attended = 0;
        $total = 0;
        foreach ($sessions as $session) {
            $summary = $session['attendance'] ?? ['attended' => 0, 'total' => 0];
            $attended += $summary['attended'];
            $total += $summary['total'];
        }

        return $total ? round($attended / $total, 4) : null;
    }

    private function deliverableStats($deliverables): array
    {
        $accepted = $deliverables->where('status', 'accepted');
        $onTime = $accepted->filter(fn (TrainerDeliverable $d) => $d->onTime() === true)->count();
        $today = now()->startOfDay();
        $overdue = $deliverables->filter(fn (TrainerDeliverable $d) => in_array($d->status, ['pending', 'returned'], true) && $d->due_on && $d->due_on->lt($today))->count();

        return [
            'total' => $deliverables->count(),
            'accepted' => $accepted->count(),
            'on_time' => $onTime,
            'late' => $accepted->count() - $onTime,
            'overdue' => $overdue,
            'waiting_review' => $deliverables->where('status', 'submitted')->count(),
            'on_time_rate' => $accepted->count() ? round($onTime / $accepted->count(), 4) : null,
        ];
    }
}
