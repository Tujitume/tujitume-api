<?php

namespace App\Http\Controllers\Misc;

use App\Http\Controllers\Controller;
use App\Models\Business\Listing;
use App\Models\Services\Services;
use App\Models\Shared\Like;
use App\Support\ApiContract;
use App\Support\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The business site's lists (business.tujitume.com): businesses to invest in and services for businesses. Public, a
 * page at a time, filtered and counted on the database; a signed-in visitor also sees what they liked.
 *
 * GET marketplace/businesses and marketplace/services, all optional:
 *   search=words          every word in the name, description or location
 *   category=<slug>       "renewable-energy" (the address form of a category, see categorySlug())
 *   near=<lat>,<lng>      within ~160 km, nearest first (a place picked from the suggestions)
 *   place=words           a place typed but not picked: every word in the location
 *   ids=1,2,3             the businesses / services of an older search link
 *   filters[investment]=min~max, filters[turnover]=min~max (businesses), filters[price]=min~max (services)
 *   page, per_page, sort=-newest
 *   pins=1                also every match's map pin (id, name, lat, lng), not only this page's
 *
 * Only what a card shows is sent: never a business's or provider's registration, tax or identity details.
 */
class MarketplaceController extends Controller
{
    public const NEAR_KM = 160;

    public const MAX_IDS = 200;

    public const MAX_PINS = 500;

    private const BUSINESS_FIELDS = [
        'id', 'name', 'category', 'image', 'details', 'location', 'lat', 'lng', 'investment_needed', 'amount_collected',
        'invest_count', 'share', 'y_turnover', 'stage', 'rating', 'rating_count', 'created_at',
    ];

    private const SERVICE_FIELDS = [
        'id', 'user_id', 'name', 'image', 'price', 'category', 'sub_category', 'details', 'location', 'lat', 'lng',
        'country', 'region', 'rating', 'rating_count', 'created_at',
    ];

    public function businesses(Request $request): JsonResponse
    {
        $base = Listing::query()->where('active', 1)->select(self::BUSINESS_FIELDS)->withCount('liked');
        $this->narrow($base, $request, Listing::class);

        // Turnover is one of the fixed ranges ("10000-20000"): a business matches when the top of its range is inside
        $turnovers = $this->turnoverTops(clone $base);
        $list = ListQuery::for($base, $request)
            ->search(['name', 'details', 'location'])
            ->numberRange('investment', 'investment_needed', label: 'common:servicePage.investmentNeeded', fallback: 'Investment needed')
            ->numberRange('turnover', function (Builder $q, ?float $min, ?float $max) use ($turnovers) {
                $values = array_keys(array_filter($turnovers, fn ($top) => ($min === null || $top >= $min) && ($max === null || $top <= $max)));
                $q->whereIn('y_turnover', $values ?: ['']);
            }, label: 'common:servicePage.annualTurnover', fallback: 'Annual turnover')
            ->sortable(['newest' => 'created_at', 'investment' => 'investment_needed'], default: $request->filled('near') ? null : '-newest');

        return $this->respond($list, $request, Listing::class, 'listing', fn (Listing $row) => $this->business($row), [
            'turnover' => $turnovers ? ['min' => 0, 'max' => max($turnovers)] : [],
        ]);
    }

    public function services(Request $request): JsonResponse
    {
        $base = Services::query()->where('active', 1)->select(self::SERVICE_FIELDS)->withCount('liked')
            ->with('owner:id,first_name,last_name,image');
        $this->narrow($base, $request, Services::class);

        $list = ListQuery::for($base, $request)
            ->search(['name', 'details', 'location'])
            ->numberRange('price', 'price', label: 'common:servicePage.price', fallback: 'Price')
            ->sortable(['newest' => 'created_at', 'price' => 'price'], default: $request->filled('near') ? null : '-newest');

        return $this->respond($list, $request, Services::class, 'service', fn (Services $row) => $this->service($row));
    }

    /** The address form of a category, as the site builds it: "Renewable Energy/Solar" → "renewable-energy-solar". */
    public static function categorySlug(?string $category): string
    {
        return trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9]/', '-', strtolower((string) $category))), '-');
    }

    /** category, near and ids: which rows the list is about, before the visitor's own search and filters */
    private function narrow(Builder $q, Request $request, string $model): void
    {
        if ($request->filled('category')) {
            $slug = self::categorySlug($request->query('category'));
            // Project management services were once filed under the category "0"
            $names = $model::query()->where('active', 1)->distinct()->pluck('category')
                ->filter(fn ($name) => self::categorySlug($name) === $slug || ($slug === 'project-management' && (string) $name === '0'))
                ->values()->all();
            $q->whereIn('category', $names ?: ['']);
        }

        if ($request->filled('ids')) {
            $ids = collect(explode(',', (string) $request->query('ids')))->map(fn ($id) => (int) $id)->filter()->unique()->take(self::MAX_IDS)->values()->all();
            $q->whereIn($q->getModel()->qualifyColumn('id'), $ids ?: [0]);
        }

        if ($request->filled('place') && ! $request->filled('near')) {
            foreach (ListQuery::words((string) $request->query('place')) as $word) {
                $q->where('location', 'like', '%'.ListQuery::escapeLike($word).'%');
            }
        }

        if ($request->filled('near')) {
            [$lat, $lng] = array_map('floatval', array_pad(explode(',', (string) $request->query('near')), 2, 0));
            if (abs($lat) <= 90 && abs($lng) <= 180 && ($lat !== 0.0 || $lng !== 0.0)) {
                // A box around the point, then nearest first by a flat-earth distance (plain arithmetic, any database).
                // lat / lng are text columns: "+ 0" makes them numbers on MySQL and SQLite alike
                $dLat = self::NEAR_KM / 111;
                $scale = max(cos(deg2rad($lat)), 0.01);
                $dLng = self::NEAR_KM / (111 * $scale);
                // The numbers go in as literals: bound, they would be text, and SQLite never finds a number between texts
                $n = fn (float $v) => sprintf('%.8F', $v);
                $q->whereNotNull('lat')->whereNotNull('lng')->where('lat', '<>', '')->where('lng', '<>', '')
                    ->whereRaw('(lat + 0) between '.$n($lat - $dLat).' and '.$n($lat + $dLat))
                    ->whereRaw('(lng + 0) between '.$n($lng - $dLng).' and '.$n($lng + $dLng))
                    ->orderByRaw('(((lat + 0) - '.$n($lat).') * ((lat + 0) - '.$n($lat).') + (((lng + 0) - '.$n($lng).') * '.$n($scale).') * (((lng + 0) - '.$n($lng).') * '.$n($scale).')) asc');
            }
        }
    }

    /** Each turnover range in use → the top of the range ("10,000-20,000" → 20000) */
    private function turnoverTops(Builder $q): array
    {
        return $q->reorder()->toBase()->select('y_turnover')->distinct()->whereNotNull('y_turnover')->pluck('y_turnover')
            ->mapWithKeys(fn ($value) => [$value => self::rangeTop($value)])
            ->filter(fn ($top) => $top !== null)->all();
    }

    public static function rangeTop(?string $range): ?float
    {
        $numbers = array_filter(array_map(fn ($part) => preg_replace('/[^\d.]/', '', $part), explode('-', (string) $range)), fn ($n) => $n !== '');

        return $numbers ? (float) max(array_map('floatval', $numbers)) : null;
    }

    private function respond(ListQuery $list, Request $request, string $model, string $likeType, callable $card, array $bounds = []): JsonResponse
    {
        // Always a page (never the whole table), and no export from a public list
        $request->query->remove('export');
        if (! ApiContract::wantsPagination($request)) {
            $request->merge(['page' => 1]);
        }

        [$rows, $page] = $list->fetch();
        $liked = $this->likedIds($rows, $likeType);

        $schema = array_map(function (array $entry) use ($bounds) {
            return isset($bounds[$entry['key']]) ? $entry + $bounds[$entry['key']] : $entry;
        }, $list->filterSchema());

        $data = [
            'items' => $rows->map(fn ($row) => $card($row) + ['liked' => isset($liked[$row->id]), 'liked_count' => (int) $row->liked_count])->values(),
            'filter_schema' => $schema,
            'pagination' => ApiContract::pagination($page),
        ];
        if ($request->boolean('pins')) {
            $data['pins'] = $list->query(sorted: false)->reorder()->toBase()
                ->select([(new $model)->qualifyColumn('id').' as id', 'name', 'lat', 'lng'])
                ->whereNotNull('lat')->whereNotNull('lng')->limit(self::MAX_PINS)->get()
                ->map(fn ($pin) => ['id' => (int) $pin->id, 'name' => $pin->name, 'lat' => (float) $pin->lat, 'lng' => (float) $pin->lng])
                ->filter(fn ($pin) => $pin['lat'] || $pin['lng'])->values();
        }

        return response()->json(['success' => true, 'data' => $data], 200, [], JSON_UNESCAPED_SLASHES);
    }

    /** The ids on this page the signed-in visitor liked (one query for the page) */
    private function likedIds(Collection $rows, string $type): array
    {
        $user = auth('sanctum')->user();
        if (! $user || $rows->isEmpty()) {
            return [];
        }

        return Like::query()->where('user_id', $user->id)->where('type', $type)->whereIn('listing_id', $rows->pluck('id'))
            ->pluck('listing_id')->flip()->all();
    }

    private function business(Listing $row): array
    {
        return [
            'id' => $row->id,
            'name' => $row->name,
            'category' => $row->category,
            'image' => $row->image,
            'details' => $row->details,
            'location' => $row->location,
            'lat' => $row->lat !== null ? (float) $row->lat : null,
            'lng' => $row->lng !== null ? (float) $row->lng : null,
            'investment_needed' => (float) $row->investment_needed,
            'amount_collected' => (float) $row->amount_collected,
            'invest_count' => (int) $row->invest_count,
            'share' => $row->share,
            'y_turnover' => $row->y_turnover,
            'stage' => $row->stage,
            'rating' => $row->rating,
            'rating_count' => (int) $row->rating_count,
        ];
    }

    private function service(Services $row): array
    {
        $owner = $row->owner;

        return [
            'id' => $row->id,
            'name' => $row->name,
            'category' => $row->category,
            'sub_category' => $row->sub_category,
            'image' => $row->image,
            'details' => $row->details,
            'location' => $row->location,
            'country' => $row->country,
            'region' => $row->region,
            'lat' => $row->lat !== null ? (float) $row->lat : null,
            'lng' => $row->lng !== null ? (float) $row->lng : null,
            'price' => (float) $row->price,
            'rating' => $row->rating,
            'rating_count' => (int) $row->rating_count,
            // Only the provider's name and picture
            'provider_name' => $owner ? trim($owner->first_name.' '.$owner->last_name) : null,
            'provider_image' => $owner?->image,
        ];
    }
}
