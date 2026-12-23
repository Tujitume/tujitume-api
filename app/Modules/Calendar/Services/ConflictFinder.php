<?php

namespace App\Modules\Calendar\Services;

use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionParticipant;
use Carbon\CarbonInterface;

/**
 * Clashes with the organization's other open sessions (draft or scheduled) at an overlapping time: the same
 * facilitator, the same venue (physical or hybrid sessions, name compared without case and spaces) or a shared cohort.
 * They warn; the person may save anyway with a reason (audited).
 */
class ConflictFinder
{
    /**
     * @param  array{starts_at: CarbonInterface, ends_at: CarbonInterface, facilitator_user_id: ?int, format: string, venue_name: ?string, cohort_ids: list<int>}  $plan
     * @return list<array{type: string, session_id: int, title: string, starts_at: string, ends_at: string, detail: string}>
     */
    public function find(int $organizationId, array $plan, ?int $ignoreSessionId = null): array
    {
        $overlapping = CalendarSession::where('organization_id', $organizationId)
            ->whereIn('status', ['draft', 'scheduled'])
            ->when($ignoreSessionId, fn ($q) => $q->where('id', '!=', $ignoreSessionId))
            ->where('starts_at', '<', $plan['ends_at']->copy()->utc())
            ->where('ends_at', '>', $plan['starts_at']->copy()->utc())
            ->orderBy('starts_at')->limit(200)->get();
        if ($overlapping->isEmpty()) {
            return [];
        }

        $venue = $this->venueKey($plan['venue_name'] ?? null);
        $physical = in_array($plan['format'] ?? 'physical', ['physical', 'hybrid'], true);
        $cohorts = array_map('intval', $plan['cohort_ids'] ?? []);
        $sessionCohorts = $cohorts ? SessionParticipant::whereIn('session_id', $overlapping->pluck('id'))->where('kind', 'cohort')
            ->whereIn('cohort_id', $cohorts)->get(['session_id', 'cohort_id'])->groupBy('session_id') : collect();

        $conflicts = [];
        foreach ($overlapping as $other) {
            $base = [
                'session_id' => (int) $other->id,
                'title' => (string) $other->title,
                'starts_at' => $other->starts_at->copy()->utc()->toIso8601String(),
                'ends_at' => $other->ends_at->copy()->utc()->toIso8601String(),
            ];
            if (! empty($plan['facilitator_user_id']) && (int) $other->facilitator_user_id === (int) $plan['facilitator_user_id']) {
                $conflicts[] = $base + ['type' => 'facilitator', 'detail' => 'The facilitator is already booked for this time.'];
            }
            if ($physical && $venue !== '' && $other->isPhysical() && $this->venueKey($other->venue_name) === $venue) {
                $conflicts[] = $base + ['type' => 'venue', 'detail' => 'The venue is already booked for this time.'];
            }
            if ($sessionCohorts->has($other->id)) {
                $conflicts[] = $base + [
                    'type' => 'cohort',
                    'detail' => 'A cohort invited here is already invited to this session.',
                    'cohort_ids' => $sessionCohorts[$other->id]->pluck('cohort_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
                ];
            }
        }

        return $conflicts;
    }

    private function venueKey(?string $venue): string
    {
        return (string) preg_replace('/\s+/', ' ', strtolower(trim((string) $venue)));
    }
}
