<?php

namespace App\Modules\Library\Http\Controllers;

use App\Http\Resources\ApiResponseResource;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Services\ReaderService;
use App\Modules\Library\Support\Payloads;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/**
 * "Library" on every dashboard (participants, Business Coaches, service providers and trainers, team members): only
 * the live items shared with the signed-in person, computed now. Anything else, from any organization, is 404.
 */
class MyLibraryController extends Controller
{
    public function __construct(private ReaderService $reader)
    {
    }

    /** GET my/library?q=&type=&category_id=&required=1&organization_id= */
    public function index(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', Rule::in(LibraryItem::TYPES)],
            'category_id' => ['nullable', 'integer'],
            'organization_id' => ['nullable', 'integer'],
            'required' => ['nullable', 'boolean'],
        ]);
        $user = $request->user();
        $all = $this->reader->itemsFor($user);
        $states = $this->reader->statesFor($user, $all->pluck('id')->all(), $all);
        $names = $this->reader->organizationNames($all);

        $q = self::lower((string) $request->query('q', ''));
        $items = $all->filter(function (LibraryItem $item) use ($request, $q, $states) {
            if ($request->filled('type') && $item->type !== $request->query('type')) {
                return false;
            }
            if ($request->filled('category_id') && (int) $item->category_id !== (int) $request->query('category_id')) {
                return false;
            }
            if ($request->filled('organization_id') && (int) $item->organization_id !== (int) $request->query('organization_id')) {
                return false;
            }
            if ($request->boolean('required')) {
                $s = $states[$item->id] ?? [];
                $required = $item->required_reading || $item->requires_acknowledgement;
                $done = $item->requires_acknowledgement ? ($s['acknowledged_at'] ?? null) !== null : ($s['viewed'] ?? false);
                if (! $required || $done) {
                    return false;
                }
            }
            if ($q !== '') {
                $haystack = self::lower($item->title.' '.$item->description.' '.$item->tags->pluck('tag')->implode(' '));

                return str_contains($haystack, $q);
            }

            return true;
        })->sortByDesc(fn (LibraryItem $i) => [(int) ($i->required_reading || $i->requires_acknowledgement), optional($i->published_at ?? $i->publish_at)->timestamp ?? 0])->values();

        $outstanding = $all->filter(function (LibraryItem $item) use ($states) {
            $s = $states[$item->id] ?? [];
            if ($item->requires_acknowledgement) {
                return ($s['acknowledged_at'] ?? null) === null;
            }

            return $item->required_reading && ! ($s['viewed'] ?? false);
        })->count();

        return ApiResponseResource::success('Your library.', [
            'items' => $items->map(fn (LibraryItem $i) => Payloads::shared($i, $states[$i->id] ?? [], $names[$i->organization_id] ?? null))->all(),
            'outstanding' => $outstanding,
            'organizations' => collect($names)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values()->all(),
            'categories' => $all->filter(fn ($i) => $i->category_id)->map(fn ($i) => ['id' => (int) $i->category_id, 'name' => $i->category?->name])
                ->unique('id')->sortBy('name')->values()->all(),
        ]);
    }

    /** GET my/library/{item}: the item (opening it counts as a view); a FAQ's text comes with it */
    public function show(Request $request, $item)
    {
        $user = $request->user();
        [$item, $match] = $this->reader->find($user, $item);
        $this->reader->record($user, $item, 'view', $match);
        $states = $this->reader->statesFor($user, [$item->id], collect([$item]));
        $names = $this->reader->organizationNames(collect([$item]));

        return ApiResponseResource::success('Library item.', Payloads::shared($item, $states[$item->id] ?? [], $names[$item->organization_id] ?? null) + [
            'body' => $item->type === 'faq' ? $item->body : null,
            'url' => $item->type !== 'faq' && $item->currentVersion?->kind === 'url' ? $item->currentVersion->url : null,
        ]);
    }

    /** POST my/library/{item}/open { download? }: a short-lived link (inline to view; a download only if allowed) */
    public function open(Request $request, $item)
    {
        $data = $request->validate(['download' => ['nullable', 'boolean']]);
        $user = $request->user();
        [$item, $match] = $this->reader->find($user, $item);

        return ApiResponseResource::success('Link ready.', $this->reader->open($user, $item, (bool) ($data['download'] ?? false), $match));
    }

    /** POST my/library/{item}/acknowledge */
    public function acknowledge(Request $request, $item)
    {
        $user = $request->user();
        [$item, $match] = $this->reader->find($user, $item);
        $ack = $this->reader->acknowledge($user, $item, $match);

        return ApiResponseResource::success('Thank you. Your acknowledgement is recorded.', [
            'item_id' => (int) $item->id,
            'version' => (int) $ack->version,
            'acknowledged_at' => $ack->acknowledged_at,
        ]);
    }

    /** Lower case without mbstring (the server has none): Str::lower has a fallback */
    private static function lower(string $value): string
    {
        return trim(\Illuminate\Support\Str::lower($value));
    }
}
