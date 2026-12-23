<?php

namespace App\Modules\Library\Services;

use App\Models\Auth\User;
use App\Modules\Library\Models\LibraryAcknowledgement;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryEvent;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Support\Audiences;
use Illuminate\Support\Facades\DB;

/**
 * Views and downloads of an item (kept 24 months, Q-06): totals, per audience (how many people it reaches, how many
 * opened, downloaded, acknowledged), the last 30 days, and who still has to read or acknowledge required reading.
 */
class AnalyticsService
{
    public function __construct(private ShareService $share)
    {
    }

    public function forItem(LibraryItem $item): array
    {
        $events = LibraryEvent::where('library_item_id', $item->id);
        $viewers = (clone $events)->where('event', 'view')->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $downloaders = (clone $events)->where('event', 'download')->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $opened = array_values(array_unique(array_merge($viewers, $downloaders)));
        $acknowledgers = LibraryAcknowledgement::where('library_item_id', $item->id)->where('version', '>=', (int) $item->ack_from_version)
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $reach = Audiences::reach($item);

        $byAudience = [];
        foreach (LibraryAudience::where('library_item_id', $item->id)->where('effect', 'include')->orderBy('id')->get() as $audience) {
            $members = array_values(array_intersect(Audiences::members($audience), $reach)); // without the people revoked
            $byAudience[] = [
                'audience_id' => (int) $audience->id,
                'type' => $audience->type,
                'target_id' => $audience->target_id,
                'target_name' => $this->share->targetName($audience),
                'people' => count($members),
                'opened' => count(array_intersect($members, $opened)),
                'downloaded' => count(array_intersect($members, $downloaders)),
                'acknowledged' => count(array_intersect($members, $acknowledgers)),
            ];
        }

        $byMatch = (clone $events)->selectRaw('audience, event, count(*) as c')->groupBy('audience', 'event')->get()
            ->groupBy('audience')->map(fn ($rows) => [
                'views' => (int) ($rows->firstWhere('event', 'view')->c ?? 0),
                'downloads' => (int) ($rows->firstWhere('event', 'download')->c ?? 0),
            ])->all();

        $since = now()->subDays(29)->startOfDay();
        $daily = (clone $events)->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, event, count(*) as c')->groupBy(DB::raw('DATE(created_at)'), 'event')->get();
        $days = [];
        for ($d = $since->copy(); $d->lte(now()); $d->addDay()) {
            $key = $d->toDateString();
            $days[] = [
                'date' => $key,
                'views' => (int) ($daily->first(fn ($r) => (string) $r->day === $key && $r->event === 'view')->c ?? 0),
                'downloads' => (int) ($daily->first(fn ($r) => (string) $r->day === $key && $r->event === 'download')->c ?? 0),
            ];
        }

        $required = $item->required_reading || $item->requires_acknowledgement;
        $done = $item->requires_acknowledgement ? $acknowledgers : $opened;
        $waitingIds = $required ? array_values(array_diff($reach, $done)) : [];
        $waiting = $waitingIds ? User::whereIn('id', array_slice($waitingIds, 0, 100))->get()->map(fn (User $u) => [
            'id' => (int) $u->id, 'name' => $this->share->personName((int) $u->id),
        ])->values()->all() : [];

        return [
            'totals' => [
                'people' => count($reach),
                'views' => (int) (clone $events)->where('event', 'view')->count(),
                'downloads' => (int) (clone $events)->where('event', 'download')->count(),
                'viewers' => count($viewers),
                'downloaders' => count($downloaders),
                'opened' => count(array_intersect($reach, $opened)),
                'acknowledged' => count(array_intersect($reach, $acknowledgers)),
            ],
            'by_audience' => $byAudience,
            'by_match' => (object) $byMatch,
            'daily' => $days,
            'waiting' => ['count' => count($waitingIds), 'people' => $waiting],
            'retention_months' => (int) config('library_module.events_retention_months', 24),
        ];
    }

    /** One row per person reached or who opened it: for the CSV export (names only, no contact details) */
    public function rows(LibraryItem $item): array
    {
        $reach = Audiences::reach($item);
        $stats = LibraryEvent::where('library_item_id', $item->id)
            ->selectRaw('user_id, event, count(*) as c, min(created_at) as first_at, max(created_at) as last_at')
            ->groupBy('user_id', 'event')->get()->groupBy('user_id');
        $acks = LibraryAcknowledgement::where('library_item_id', $item->id)->where('version', '>=', (int) $item->ack_from_version)
            ->get()->groupBy('user_id');
        $ids = array_values(array_unique(array_merge($reach, $stats->keys()->map(fn ($id) => (int) $id)->all())));
        $rows = [];
        foreach (User::whereIn('id', $ids)->get() as $user) {
            $mine = $stats->get($user->id, collect());
            $views = $mine->firstWhere('event', 'view');
            $downloads = $mine->firstWhere('event', 'download');
            $rows[] = [
                'name' => $this->share->personName((int) $user->id),
                'still_shared' => in_array((int) $user->id, $reach, true) ? 'yes' : 'no',
                'views' => (int) ($views->c ?? 0),
                'downloads' => (int) ($downloads->c ?? 0),
                'first_opened' => (string) ($mine->min('first_at') ?? ''),
                'last_opened' => (string) ($mine->max('last_at') ?? ''),
                'acknowledged_at' => (string) ($acks->get($user->id)?->max('acknowledged_at') ?? ''),
            ];
        }
        usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $rows;
    }
}
