<?php

namespace App\Modules\Library\Services;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Modules;
use App\Modules\Library\Models\LibraryAcknowledgement;
use App\Modules\Library\Models\LibraryEvent;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\Library\Support\Audiences;
use App\Modules\Library\Support\LibraryFiles;
use Illuminate\Support\Collection;

/**
 * The person's own library (every dashboard): the live items shared with them, opening one (view or download, with a
 * short-lived link), and acknowledging required reading. Views go to analytics; downloads to analytics and the audit.
 */
class ReaderService
{
    /** @return Collection<int, LibraryItem> the live items shared with the person, in organizations where the library is on */
    public function itemsFor(User $user): Collection
    {
        $ids = Audiences::itemIdsFor($user);
        if (! $ids) {
            return collect();
        }
        $items = LibraryItem::whereIn('id', $ids)->live()->with(['currentVersion', 'category', 'tags'])->get();
        $on = [];

        return $items->filter(function (LibraryItem $item) use (&$on) {
            return $on[$item->organization_id] ??= Modules::on('library', (int) $item->organization_id);
        })->values();
    }

    /** One item the person may open now, or 404 (not shared, not live, revoked, the library off, any organization) */
    public function find(User $user, $itemId): array
    {
        $item = is_numeric($itemId) ? LibraryItem::with(['audiences', 'currentVersion', 'category', 'tags'])->find((int) $itemId) : null;
        $match = $item && $item->isLive() && Modules::on('library', (int) $item->organization_id) ? Audiences::match($item, $user) : null;
        if (! $match) {
            throw new AccessRefused('Not found.', 'not_found', 404);
        }

        return [$item, $match];
    }

    /** @return array<int, array{viewed:bool, downloaded:bool, acknowledged_at:mixed}> per item id */
    public function statesFor(User $user, array $itemIds, Collection $items): array
    {
        if (! $itemIds) {
            return [];
        }
        $events = LibraryEvent::where('user_id', $user->id)->whereIn('library_item_id', $itemIds)
            ->selectRaw('library_item_id, event, count(*) as c')->groupBy('library_item_id', 'event')->get();
        $acks = LibraryAcknowledgement::where('user_id', $user->id)->whereIn('library_item_id', $itemIds)->get()->groupBy('library_item_id');
        $out = [];
        foreach ($items as $item) {
            $mine = $acks->get($item->id, collect())->filter(fn ($a) => (int) $a->version >= (int) $item->ack_from_version)->sortByDesc('acknowledged_at')->first();
            $out[$item->id] = [
                'viewed' => $events->contains(fn ($e) => (int) $e->library_item_id === (int) $item->id && $e->event === 'view'),
                'downloaded' => $events->contains(fn ($e) => (int) $e->library_item_id === (int) $item->id && $e->event === 'download'),
                'acknowledged_at' => $mine?->acknowledged_at,
            ];
        }

        return $out;
    }

    public function record(User $user, LibraryItem $item, string $event, ?string $audience): void
    {
        // One view per person and item every few minutes: opening the page and showing its file is one view, and so is a refresh
        $window = (int) config('library_module.view_window_minutes', 5);
        if ($event === 'view' && $window > 0 && LibraryEvent::where('library_item_id', $item->id)->where('user_id', $user->id)
            ->where('event', 'view')->where('created_at', '>=', now()->subMinutes($window))->exists()) {
            return;
        }
        LibraryEvent::create([
            'organization_id' => $item->organization_id,
            'library_item_id' => $item->id,
            'version' => $item->currentNumber() ?: null,
            'user_id' => $user->id,
            'event' => $event,
            'audience' => $audience,
            'created_at' => now(),
        ]);
    }

    /**
     * What opening the item gives: a FAQ's text, a link's URL, or a signed link to the file (inline when viewing). A
     * view-only item cannot be downloaded. $audience: how the person reached it (null for a staff preview, which is not
     * counted in the analytics).
     */
    public function open(User $user, LibraryItem $item, bool $download, ?string $audience): array
    {
        if ($download && ! $item->allow_download && $audience !== null) {
            throw new AccessRefused('This resource can be viewed but not downloaded.', 'view_only', 403);
        }
        $content = $this->content($item, $download);
        if ($audience !== null) {
            $this->record($user, $item, $download ? 'download' : 'view', $audience);
        }
        if ($download && $content['kind'] === 'file') {
            AccessAudit::log((int) $item->organization_id, $user, 'library_downloaded', 'library_item', (int) $item->id, $item->title, [
                'version' => ['old' => null, 'new' => $item->currentNumber()],
                'file' => ['old' => null, 'new' => $content['file']['name'] ?? null],
                'as' => ['old' => null, 'new' => $audience ?? 'staff'],
            ]);
        }

        return $content;
    }

    public function content(LibraryItem $item, bool $download, ?LibraryVersion $version = null): array
    {
        if ($item->type === 'faq') {
            return ['kind' => 'text', 'body' => (string) $item->body];
        }
        // Staff may open a version waiting for approval (D-081); the audience only ever gets the current one
        $staff = $version !== null;
        $version ??= $item->current_version_id ? LibraryVersion::find($item->current_version_id) : null;
        if (! $version || ! ($version->isReady() || ($staff && $version->status === 'pending_approval'))) {
            throw new AccessRefused('This file is not ready yet.', 'file_not_ready', 409);
        }
        if ($version->kind === 'url') {
            return ['kind' => 'url', 'url' => $version->url, 'version' => (int) $version->number];
        }
        $file = LibraryFiles::find((int) $version->stored_file_id);
        if (! $file || $file->trashed() || ! $file->isClean()) {
            throw new AccessRefused('This file cannot be opened.', 'file_blocked', 423);
        }
        $minutes = (int) config('library_module.link_minutes', 5);

        return [
            'kind' => 'file',
            'url' => LibraryFiles::signedUrl($file, ! $download),
            'expires_at' => now()->addMinutes($minutes)->toJSON(),
            'download' => $download,
            'file' => ['name' => $version->file_name, 'mime' => $version->mime, 'size' => (int) $version->size],
            'version' => (int) $version->number,
        ];
    }

    /** "I have read and understood": once per version from the one acknowledgements count from */
    public function acknowledge(User $user, LibraryItem $item, string $audience): LibraryAcknowledgement
    {
        if (! $item->requires_acknowledgement) {
            throw new AccessRefused('This resource does not ask for an acknowledgement.', 'no_acknowledgement', 422);
        }
        if (! LibraryEvent::where('user_id', $user->id)->where('library_item_id', $item->id)->exists()) {
            throw new AccessRefused('Open the resource before acknowledging it.', 'not_opened', 422);
        }
        $version = max(1, $item->currentNumber());
        $existing = LibraryAcknowledgement::where('library_item_id', $item->id)->where('user_id', $user->id)->where('version', $version)->first();
        if ($existing) {
            return $existing;
        }
        $ack = LibraryAcknowledgement::create([
            'library_item_id' => $item->id, 'organization_id' => $item->organization_id, 'user_id' => $user->id,
            'version' => $version, 'acknowledged_at' => now(),
        ]);
        AccessAudit::log((int) $item->organization_id, $user, 'library_acknowledged', 'library_item', (int) $item->id, $item->title, [
            'version' => ['old' => null, 'new' => $version],
            'as' => ['old' => null, 'new' => $audience],
        ]);

        return $ack;
    }

    /** @return array<int,string> organization id => name, for the items' organizations */
    public function organizationNames(Collection $items): array
    {
        $ids = $items->pluck('organization_id')->unique()->values()->all();

        return $ids ? Organization::whereIn('id', $ids)->pluck('name', 'id')->all() : [];
    }

    /** Required items the person has not finished: required reading not yet opened, or acknowledgement not yet given */
    public function outstanding(User $user): Collection
    {
        $items = $this->itemsFor($user)->filter(fn (LibraryItem $i) => $i->required_reading || $i->requires_acknowledgement)->values();
        $states = $this->statesFor($user, $items->pluck('id')->all(), $items);

        return $items->filter(function (LibraryItem $item) use ($states) {
            $s = $states[$item->id] ?? ['viewed' => false, 'acknowledged_at' => null];

            return $item->requires_acknowledgement ? $s['acknowledged_at'] === null : ! $s['viewed'];
        })->values();
    }
}
