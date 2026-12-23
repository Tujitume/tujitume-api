<?php

namespace App\Modules\Library\Services;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Library\Jobs\NotifyLibraryAudience;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryEvent;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryItemTag;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\Library\Support\LibraryFiles;
use App\Modules\Library\Support\LibraryNotifier;
use App\Modules\Library\Support\Publication;
use App\Modules\SecureFiles\Models\StoredFile;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Library items: create, edit, versions (replace a file without breaking its link), publish (now, on a date, or after
 * an approval), unpublish, archive, delete, the scan result of an uploaded file, and the scheduled run (publish due,
 * expire, prune analytics). Every change is audited with old and new values. The caller has checked the permission.
 */
class LibraryService
{
    /** Fields whose changes are audited on an edit */
    private const AUDITED = ['title', 'description', 'type', 'program_id', 'cohort_id', 'folder_id', 'category_id', 'publish_at', 'expires_at',
        'allow_download', 'required_reading', 'requires_acknowledgement'];

    // ── Create and edit ────────────────────────────────────────────────────────────────────────────────

    public function create(User $actor, int $organizationId, array $data, ?UploadedFile $file = null): LibraryItem
    {
        // The file is checked (type, size, uploads on) before anything is saved
        $stored = $file ? LibraryFiles::store($file, $organizationId, $actor, $data['type']) : null;

        $item = DB::transaction(function () use ($actor, $organizationId, $data, $stored) {
            $item = LibraryItem::create([
                'organization_id' => $organizationId,
                'program_id' => $data['program_id'] ?? null,
                'cohort_id' => $data['cohort_id'] ?? null,
                'folder_id' => $data['folder_id'] ?? null,
                'category_id' => $data['category_id'] ?? null,
                'type' => $data['type'],
                'title' => trim($data['title']),
                'description' => self::clean($data['description'] ?? null),
                'body' => $data['type'] === 'faq' ? self::clean($data['body'] ?? null) : null,
                'status' => 'draft',
                'publish_at' => $data['publish_at'] ?? null,
                'expires_at' => $data['expires_at'] ?? null,
                'allow_download' => (bool) ($data['allow_download'] ?? true),
                'required_reading' => (bool) ($data['required_reading'] ?? false),
                'requires_acknowledgement' => (bool) ($data['requires_acknowledgement'] ?? false),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->syncTags($item, $data['tags'] ?? []);
            AccessAudit::log($organizationId, $actor, 'library_item_created', 'library_item', (int) $item->id, $item->title, [
                'type' => ['old' => null, 'new' => $item->type],
                'title' => ['old' => null, 'new' => $item->title],
                'status' => ['old' => null, 'new' => 'draft'],
            ]);
            if ($stored) {
                $this->newVersion($actor, $item, 'file', $stored, null, $data['note'] ?? null);
            } elseif (! empty($data['url'])) {
                $this->newVersion($actor, $item, 'url', null, $data['url'], $data['note'] ?? null);
            }

            return $item;
        });
        $this->settle($item);

        return $item->fresh();
    }

    /**
     * Edits an item. On a published item covered by an approval template (D-081) a new title or FAQ text waits for
     * approval (the rest is saved at once) and the live item keeps its old title and text until it is approved.
     */
    public function update(User $actor, LibraryItem $item, array $data): LibraryItem
    {
        $this->assertNotPending($item);
        $material = $this->materialOf($item, $data);
        $deferred = [];
        if ($material) {
            $changes = app(ChangeService::class);
            $changes->assertNone($item);
            if ($changes->needsApproval($item)) {
                $deferred = $material;
                $data = array_diff_key($data, $material);
            }
        }
        $old = $this->snapshotOf($item);
        $oldTags = $item->tags()->pluck('tag')->sort()->values()->all();

        DB::transaction(function () use ($actor, $item, $data, $old, $oldTags, $deferred) {
            $fill = array_intersect_key($data, array_flip(['title', 'description', 'body', 'program_id', 'cohort_id', 'folder_id', 'category_id',
                'publish_at', 'expires_at', 'allow_download', 'required_reading', 'requires_acknowledgement']));
            if (array_key_exists('title', $fill)) {
                $fill['title'] = trim((string) $fill['title']);
            }
            if (array_key_exists('description', $fill)) {
                $fill['description'] = self::clean($fill['description']);
            }
            if (array_key_exists('body', $fill)) {
                $fill['body'] = $item->type === 'faq' ? self::clean($fill['body']) : null;
            }
            $item->fill($fill + ['updated_by' => $actor->id]);
            // A published item whose new date is still to come waits again; its expiry moving into the past ends it
            if ($item->status === 'published' && $item->publish_at && $item->publish_at->isFuture()) {
                $item->status = 'scheduled';
            }
            if ($item->status === 'scheduled' && ! $item->publish_at) {
                $item->publish_at = now(); // the next run publishes it
            }
            $item->save();
            if (array_key_exists('tags', $data)) {
                $this->syncTags($item, (array) $data['tags']);
            }

            $changes = AccessAudit::diff($old, $this->snapshotOf($item->fresh()));
            $newTags = $item->tags()->pluck('tag')->sort()->values()->all();
            if ($oldTags !== $newTags) {
                $changes['tags'] = ['old' => $oldTags, 'new' => $newTags];
            }
            if (array_key_exists('body', $fill) && isset($changes['body'])) {
                $changes['body'] = ['old' => '(text)', 'new' => '(text changed)']; // the text itself is not copied into the audit
            }
            if ($changes) {
                AccessAudit::log((int) $item->organization_id, $actor, 'library_item_updated', 'library_item', (int) $item->id, $item->title, $changes);
            }
            if ($deferred) {
                app(ChangeService::class)->submit($actor, $item, 'content', $deferred, null, array_filter([
                    'title' => array_key_exists('title', $deferred) ? ['old' => $item->title, 'new' => $deferred['title']] : null,
                    'body' => array_key_exists('body', $deferred) ? ['old' => '(text)', 'new' => '(text changed)'] : null,
                ]));
            }
        });

        return $item->fresh();
    }

    /**
     * The material content an edit changes (D-081): the title, and a FAQ's text. Values are cleaned as they are saved.
     *
     * @return array<string,string|null>
     */
    private function materialOf(LibraryItem $item, array $data): array
    {
        $out = [];
        if (array_key_exists('title', $data) && trim((string) $data['title']) !== (string) $item->title) {
            $out['title'] = trim((string) $data['title']);
        }
        if ($item->type === 'faq' && array_key_exists('body', $data) && self::clean($data['body']) !== $item->body) {
            $out['body'] = self::clean($data['body']);
        }

        return $out;
    }

    private function snapshotOf(LibraryItem $item): array
    {
        $out = [];
        foreach (self::AUDITED as $field) {
            $value = $item->{$field};
            $out[$field] = $value instanceof Carbon ? $value->toJSON() : $value;
        }
        $out['body'] = $item->body !== null ? md5((string) $item->body) : null;
        $out['status'] = $item->status;

        return $out;
    }

    private function syncTags(LibraryItem $item, array $tags): void
    {
        $clean = [];
        foreach ($tags as $tag) {
            $t = Str::lower(trim((string) $tag));
            $t = preg_replace('/\s+/', ' ', $t);
            if ($t !== '' && strlen($t) <= 40) {
                $clean[$t] = true;
            }
        }
        $clean = array_slice(array_keys($clean), 0, 20);
        LibraryItemTag::where('library_item_id', $item->id)->whereNotIn('tag', $clean ?: ['__none__'])->delete();
        $have = LibraryItemTag::where('library_item_id', $item->id)->pluck('tag')->all();
        foreach (array_diff($clean, $have) as $tag) {
            LibraryItemTag::create(['library_item_id' => $item->id, 'organization_id' => $item->organization_id, 'tag' => $tag]);
        }
    }

    // ── Versions ───────────────────────────────────────────────────────────────────────────────────────

    /** A new file or URL. The item keeps its id and link; a file becomes current once its scan is clean. */
    public function addVersion(User $actor, LibraryItem $item, ?UploadedFile $file, ?string $url, ?string $note, bool $askAgain = false): LibraryVersion
    {
        $this->assertNotPending($item);
        if ($item->type === 'faq') {
            throw new AccessRefused('A FAQ has no file or link: edit its text instead.', 'invalid', 422, ['errors' => ['file' => ['A FAQ has no file or link.']]]);
        }
        if ($file === null && ($url === null || $url === '')) {
            throw new AccessRefused('Add a file or a link.', 'invalid', 422, ['errors' => ['file' => ['Add a file or a link.']]]);
        }
        if ($url !== null && $url !== '' && ! in_array($item->type, LibraryItem::URL_TYPES, true)) {
            throw new AccessRefused('This type of resource needs a file.', 'invalid', 422, ['errors' => ['url' => ['This type of resource needs a file.']]]);
        }
        $changes = app(ChangeService::class);
        $changes->assertNone($item);
        $approval = $changes->needsApproval($item);
        $stored = $file ? LibraryFiles::store($file, (int) $item->organization_id, $actor, $item->type) : null;

        $version = DB::transaction(function () use ($actor, $item, $stored, $url, $note, $askAgain, $approval) {
            $version = $this->newVersion($actor, $item, $stored ? 'file' : 'url', $stored, $stored ? null : $url, $note, null, $approval);
            if ($approval) {
                $this->submitVersion($actor, $item, $version, $askAgain);
            } elseif ($askAgain && $item->requires_acknowledgement) {
                $old = (int) $item->ack_from_version;
                $item->forceFill(['ack_from_version' => $version->number])->save();
                AccessAudit::log((int) $item->organization_id, $actor, 'library_item_updated', 'library_item', (int) $item->id, $item->title, [
                    'ack_from_version' => ['old' => $old, 'new' => $version->number],
                ]);
            }

            return $version;
        });
        $this->settle($item);

        return $version->fresh();
    }

    /** Makes an old version current again, as a new version (the history only grows) */
    public function restoreVersion(User $actor, LibraryItem $item, LibraryVersion $old, ?string $note): LibraryVersion
    {
        $this->assertNotPending($item);
        if (! $old->isReady()) {
            throw new AccessRefused('Only a version that passed its checks can be restored.', 'file_not_ready', 422);
        }
        $stored = $old->stored_file_id ? LibraryFiles::find((int) $old->stored_file_id) : null;
        if ($old->kind === 'file' && (! $stored || ! $stored->isClean())) {
            throw new AccessRefused('This version\'s file is no longer available.', 'file_not_ready', 422);
        }

        $changes = app(ChangeService::class);
        $changes->assertNone($item);
        $approval = $changes->needsApproval($item);

        return DB::transaction(function () use ($actor, $item, $old, $stored, $note, $approval) {
            $version = $this->newVersion($actor, $item, $old->kind, $stored, $old->url, $note ?: 'Restored version '.$old->number, (int) $old->number, $approval);
            if ($approval) {
                $this->submitVersion($actor, $item, $version, false);
            }

            return $version->fresh();
        });
    }

    /** A new version of a published item waits for approval (D-081); a file the scan already blocked is not submitted */
    private function submitVersion(User $actor, LibraryItem $item, LibraryVersion $version, bool $askAgain): void
    {
        if (in_array($version->status, ['infected', 'failed'], true)) {
            return;
        }
        app(ChangeService::class)->submit($actor, $item, 'version', ['ask_again' => $askAgain && $item->requires_acknowledgement], $version, array_filter([
            'version' => ['old' => $item->currentNumber() ?: null, 'new' => (int) $version->number],
            'kind' => ['old' => null, 'new' => $version->kind],
            'file' => $version->kind === 'file' ? ['old' => null, 'new' => $version->file_name] : null,
            'url' => $version->kind === 'url' ? ['old' => null, 'new' => $version->url] : null,
        ]));
    }

    /** $awaitApproval: the version waits for approval (D-081) instead of becoming current once ready */
    private function newVersion(User $actor, LibraryItem $item, string $kind, ?StoredFile $stored, ?string $url, ?string $note, ?int $restoredFrom = null, bool $awaitApproval = false): LibraryVersion
    {
        $locked = LibraryItem::whereKey($item->id)->lockForUpdate()->first();
        $number = (int) LibraryVersion::where('library_item_id', $item->id)->max('number') + 1;
        $status = 'ready';
        if ($stored) {
            $stored = $stored->fresh() ?? $stored; // its scan may have finished already
            $status = match ($stored->status) {
                StoredFile::CLEAN => 'ready',
                StoredFile::INFECTED => 'infected',
                StoredFile::FAILED => 'failed',
                default => 'pending_scan',
            };
        }
        if ($awaitApproval && $status === 'ready') {
            $status = 'pending_approval';
        }
        $version = LibraryVersion::create([
            'library_item_id' => $item->id,
            'organization_id' => $item->organization_id,
            'number' => $number,
            'kind' => $kind,
            'stored_file_id' => $stored?->id,
            'url' => $kind === 'url' ? $url : null,
            'file_name' => $stored ? Str::limit((string) $stored->original_name, 250, '') : null,
            'mime' => $stored?->mime,
            'size' => $stored?->size,
            'note' => self::clean($note),
            'status' => $status,
            'restored_from' => $restoredFrom,
            'created_by' => $actor->id,
        ]);
        $current = $item->current_version_id;
        $fill = ['version_count' => $number, 'updated_by' => $actor->id];
        if ($status === 'ready') {
            $fill['current_version_id'] = $version->id;
        }
        ($locked ?? $item)->forceFill($fill)->save();
        $item->forceFill($fill);

        AccessAudit::log((int) $item->organization_id, $actor, 'library_version_added', 'library_item', (int) $item->id, $item->title, array_filter([
            'version' => ['old' => $number > 1 ? $number - 1 : null, 'new' => $number],
            'kind' => ['old' => null, 'new' => $kind],
            'file' => $stored ? ['old' => null, 'new' => $version->file_name] : null,
            'status' => ['old' => null, 'new' => $status],
            'restored_from' => $restoredFrom ? ['old' => null, 'new' => $restoredFrom] : null,
            'current_version_id' => $status === 'ready' ? ['old' => $current, 'new' => (int) $version->id] : null,
        ]));
        if ($status === 'infected') {
            LibraryNotifier::infected($item, (int) $actor->id); // its scan finished before the version was saved
        }

        return $version;
    }

    /**
     * A scan that finished before its version was saved found no version to update: apply its result now. Safe to run
     * any time (each version moves once).
     */
    private function settle(LibraryItem $item): void
    {
        $waiting = LibraryVersion::where('library_item_id', $item->id)->where('status', 'pending_scan')->whereNotNull('stored_file_id')->get();
        foreach ($waiting as $version) {
            $file = LibraryFiles::find((int) $version->stored_file_id);
            if ($file && $file->status !== StoredFile::PENDING) {
                $this->fileScanned($file);
            }
        }
    }

    /** Secure Files finished scanning: a clean file becomes current (if no newer ready version), an infected one is blocked */
    public function fileScanned(StoredFile $file): void
    {
        $versions = LibraryVersion::where('stored_file_id', $file->id)->where('status', 'pending_scan')->get();
        foreach ($versions as $version) {
            $status = match ($file->status) {
                StoredFile::CLEAN => app(ChangeService::class)->statusOnClean($version), // ready, or still waiting for approval (D-081)
                StoredFile::INFECTED => 'infected',
                StoredFile::FAILED => 'failed',
                default => null,
            };
            if ($status === null) {
                continue;
            }
            $moved = LibraryVersion::whereKey($version->id)->where('status', 'pending_scan')->update(['status' => $status, 'updated_at' => now()]);
            if (! $moved) {
                continue; // another worker got it first
            }
            $item = LibraryItem::find($version->library_item_id);
            if (! $item) {
                continue;
            }
            if ($status === 'pending_approval') {
                AccessAudit::log((int) $item->organization_id, null, 'library_version_added', 'library_item', (int) $item->id, $item->title, [
                    'version' => ['old' => null, 'new' => $version->number],
                    'status' => ['old' => 'pending_scan', 'new' => 'pending_approval'],
                ]);
            } elseif ($status === 'ready') {
                $current = $item->current_version_id ? LibraryVersion::find($item->current_version_id) : null;
                if (! $current || $current->number < $version->number) {
                    $item->forceFill(['current_version_id' => $version->id])->save();
                    AccessAudit::log((int) $item->organization_id, null, 'library_version_added', 'library_item', (int) $item->id, $item->title, [
                        'status' => ['old' => 'pending_scan', 'new' => 'ready'],
                        'current_version_id' => ['old' => $current?->id, 'new' => (int) $version->id],
                    ]);
                }
            } else {
                AccessAudit::log((int) $item->organization_id, null, 'library_version_added', 'library_item', (int) $item->id, $item->title, [
                    'version' => ['old' => null, 'new' => $version->number],
                    'status' => ['old' => 'pending_scan', 'new' => $status],
                ]);
                if ($status === 'infected') {
                    LibraryNotifier::infected($item, $version->created_by ? (int) $version->created_by : null);
                }
                app(ChangeService::class)->blocked($version); // a change waiting with this file cannot go live
            }
        }
    }

    // ── Publishing ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Publish now or on its date. When the organization requires an approval for library.publish, the item waits for it
     * (pending_approval) and the approval handler publishes it.
     */
    public function publish(User $actor, LibraryItem $item, array $data = []): LibraryItem
    {
        $this->assertNotPending($item);
        if ($item->status === 'published' && $item->isLive()) {
            throw new AccessRefused('This item is already published.', 'already_published', 422);
        }
        if (array_key_exists('publish_at', $data)) {
            $item->publish_at = $data['publish_at'];
        }
        if (array_key_exists('expires_at', $data)) {
            $item->expires_at = $data['expires_at'];
        }
        $this->assertPublishable($item);

        $open = Publication::openFor($item);
        if ($open || Publication::requires($item)) {
            return $this->submitForApproval($actor, $item, $open);
        }

        $this->goLive($item, $actor, $actor);

        return $item->fresh();
    }

    /**
     * Publishing waits for an approval. The item is marked first: an approval that needs no one (the submitter may
     * bypass it) runs the handler inside submit(), which then publishes it at once. A request returned for changes goes
     * back to its approvers (its submitter only).
     */
    private function submitForApproval(User $actor, LibraryItem $item, $open): LibraryItem
    {
        if ($open && $open->status !== 'returned') {
            throw new AccessRefused('This item is already waiting for approval.', 'pending_approval', 422);
        }
        if ($open && (int) $open->submitted_by !== (int) $actor->id) {
            throw new AccessRefused('This item was sent back to the person who submitted it. They can send it again.', 'approval_open', 409, ['approval_request_id' => (int) $open->id]);
        }
        $old = $item->status;
        $item->forceFill(['status' => 'pending_approval', 'review_note' => null, 'updated_by' => $actor->id])->save();
        AccessAudit::log((int) $item->organization_id, $actor, 'library_item_updated', 'library_item', (int) $item->id, $item->title, [
            'status' => ['old' => $old, 'new' => 'pending_approval'],
        ]);
        try {
            $request = $open ? Publication::resubmit($actor, $open, $item) : Publication::submit($actor, $item);
        } catch (\Throwable $e) {
            LibraryItem::whereKey($item->id)->where('status', 'pending_approval')->update(['status' => $old]);
            throw $e;
        }
        LibraryItem::whereKey($item->id)->update(['approval_request_id' => $request?->id]);

        return $item->fresh();
    }

    /**
     * An item still marked as waiting whose request is no longer open (voided because it changed, withdrawn) goes back
     * to draft, so it never stays stuck.
     */
    public function heal(LibraryItem $item): LibraryItem
    {
        if ($item->status !== 'pending_approval' || ! Publication::gateReady()) {
            return $item;
        }
        if (Publication::openFor($item)) {
            return $item;
        }
        $request = $item->approval_request_id && class_exists(\App\Modules\Approvals\Models\ApprovalRequest::class)
            ? \App\Modules\Approvals\Models\ApprovalRequest::find($item->approval_request_id) : null;
        if ($request && $request->status === 'approved' && in_array($request->action_status, [null, 'running'], true)) {
            return $item; // approved, the handler is about to publish it
        }
        $moved = LibraryItem::whereKey($item->id)->where('status', 'pending_approval')->update(['status' => 'draft', 'updated_at' => now()]);
        if ($moved) {
            AccessAudit::log((int) $item->organization_id, null, 'library_item_updated', 'library_item', (int) $item->id, $item->title, [
                'status' => ['old' => 'pending_approval', 'new' => 'draft'],
                'approval' => ['old' => 'open', 'new' => $request->status ?? 'closed'],
            ]);
        }

        return $item->fresh();
    }

    /** The item is publishable: content, at least one audience, sensible dates */
    public function assertPublishable(LibraryItem $item): void
    {
        if ($item->type === 'faq') {
            if (trim((string) $item->body) === '') {
                throw new AccessRefused('Write the answer before publishing.', 'no_content', 422, ['errors' => ['body' => ['Write the answer before publishing.']]]);
            }
        } else {
            $current = $item->current_version_id ? LibraryVersion::find($item->current_version_id) : null;
            if (! $current || ! $current->isReady()) {
                $waiting = LibraryVersion::where('library_item_id', $item->id)->where('status', 'pending_scan')->exists();
                throw $waiting
                    ? new AccessRefused('The file is still being checked for viruses. Publish it when the check is done.', 'file_not_ready', 422)
                    : new AccessRefused('Add a file or a link before publishing.', 'no_content', 422, ['errors' => ['file' => ['Add a file or a link before publishing.']]]);
            }
        }
        if (! LibraryAudience::where('library_item_id', $item->id)->where('effect', 'include')->exists()) {
            throw new AccessRefused('Choose who this is for before publishing.', 'no_audience', 422);
        }
        $start = $item->publish_at && $item->publish_at->isFuture() ? $item->publish_at : now();
        if ($item->expires_at && $item->expires_at->lte($start)) {
            throw new AccessRefused('The expiry date must be after the publish date.', 'invalid_dates', 422, ['errors' => ['expires_at' => ['The expiry date must be after the publish date.']]]);
        }
    }

    /**
     * Publishes (or schedules) an item: called directly, by the approval handler, and on its date by library:tick.
     * Notifies the audience when it goes live now.
     */
    public function goLive(LibraryItem $item, ?User $actor, ?User $publisher = null): void
    {
        $old = $item->getOriginal('status') ?? $item->status;
        $scheduled = $item->publish_at && $item->publish_at->isFuture();
        $item->forceFill([
            'status' => $scheduled ? 'scheduled' : 'published',
            'published_at' => $scheduled ? null : now(),
            'published_by' => $publisher?->id ?? $actor?->id,
            'archived_at' => null,
            'updated_by' => $actor?->id ?? $item->updated_by,
        ])->save();
        AccessAudit::log((int) $item->organization_id, $actor, 'library_published', 'library_item', (int) $item->id, $item->title, array_filter([
            'status' => ['old' => $old, 'new' => $item->status],
            'publish_at' => $item->publish_at ? ['old' => null, 'new' => $item->publish_at->toJSON()] : null,
            'expires_at' => $item->expires_at ? ['old' => null, 'new' => $item->expires_at->toJSON()] : null,
        ]));
        if (! $scheduled) {
            NotifyLibraryAudience::dispatch((int) $item->id, null, $actor?->id)->afterCommit();
        }
    }

    public function unpublish(User $actor, LibraryItem $item): LibraryItem
    {
        $this->assertNotPending($item);
        if ($item->status === 'draft') {
            throw new AccessRefused('This item is not published.', 'not_published', 422);
        }
        $old = $item->status;
        $item->forceFill(['status' => 'draft', 'published_at' => null, 'archived_at' => null, 'updated_by' => $actor->id])->save();
        AccessAudit::log((int) $item->organization_id, $actor, 'library_unpublished', 'library_item', (int) $item->id, $item->title, [
            'status' => ['old' => $old, 'new' => 'draft'],
        ]);

        return $item->fresh();
    }

    public function archive(User $actor, LibraryItem $item): LibraryItem
    {
        $this->assertNotPending($item);
        if ($item->status === 'archived') {
            throw new AccessRefused('This item is already archived.', 'already_archived', 422);
        }
        $old = $item->status;
        $item->forceFill(['status' => 'archived', 'archived_at' => now(), 'updated_by' => $actor->id])->save();
        AccessAudit::log((int) $item->organization_id, $actor, 'library_archived', 'library_item', (int) $item->id, $item->title, [
            'status' => ['old' => $old, 'new' => 'archived'],
        ]);

        return $item->fresh();
    }

    public function delete(User $actor, LibraryItem $item): void
    {
        DB::transaction(function () use ($actor, $item) {
            $old = $item->status;
            $item->forceFill(['updated_by' => $actor->id])->save();
            $item->delete();
            AccessAudit::log((int) $item->organization_id, $actor, 'library_item_deleted', 'library_item', (int) $item->id, $item->title, [
                'status' => ['old' => $old, 'new' => 'deleted'],
                'title' => ['old' => $item->title, 'new' => null],
            ]);
        });
        app(ChangeService::class)->itemDeleted($actor, $item);
    }

    // ── Approval outcomes (LibraryPublishHandler) ──────────────────────────────────────────────────────

    public function approvalApproved(LibraryItem $item, ?User $approver): void
    {
        if ($item->status !== 'pending_approval') {
            return; // decided twice, or the item moved on: nothing to do
        }
        $submitter = $item->approval_request_id && class_exists(\App\Modules\Approvals\Models\ApprovalRequest::class)
            ? \App\Modules\Approvals\Models\ApprovalRequest::find($item->approval_request_id)?->submitter : null;
        $this->goLive($item, $approver, $submitter);
    }

    public function approvalSentBack(LibraryItem $item, ?User $decider, string $outcome, ?string $reason, ?int $submitterId): void
    {
        if ($item->status !== 'pending_approval') {
            return;
        }
        $item->forceFill(['status' => 'draft', 'review_note' => $reason ? Str::limit($reason, 1000, '') : null])->save();
        AccessAudit::log((int) $item->organization_id, $decider, 'library_item_updated', 'library_item', (int) $item->id, $item->title, [
            'status' => ['old' => 'pending_approval', 'new' => 'draft'],
            'approval' => ['old' => 'pending', 'new' => $outcome],
        ]);
        LibraryNotifier::decided($item, $submitterId, $decider?->id, $outcome, $reason);
    }

    // ── Scheduled run (library:tick) ──────────────────────────────────────────────────────────────────

    /** @return array{published:int, expired:int, pruned:int} */
    public function tick(): array
    {
        $now = now();
        $published = 0;
        foreach (LibraryItem::where('status', 'scheduled')->where('publish_at', '<=', $now)->orderBy('id')->limit(500)->get() as $item) {
            // Moves each item once, whoever runs at the same time
            $moved = LibraryItem::whereKey($item->id)->where('status', 'scheduled')->update(['status' => 'published', 'published_at' => $now, 'updated_at' => $now]);
            if (! $moved) {
                continue;
            }
            $published++;
            AccessAudit::log((int) $item->organization_id, null, 'library_published', 'library_item', (int) $item->id, $item->title, [
                'status' => ['old' => 'scheduled', 'new' => 'published'],
            ]);
            if (! $item->expires_at || $item->expires_at->gt($now)) {
                NotifyLibraryAudience::dispatch((int) $item->id, null, $item->published_by ? (int) $item->published_by : null);
            }
        }

        $expired = 0;
        foreach (LibraryItem::where('status', 'published')->whereNotNull('expires_at')->where('expires_at', '<=', $now)->orderBy('id')->limit(500)->get() as $item) {
            $moved = LibraryItem::whereKey($item->id)->where('status', 'published')->update(['status' => 'expired', 'updated_at' => $now]);
            if ($moved) {
                $expired++;
                AccessAudit::log((int) $item->organization_id, null, 'library_unpublished', 'library_item', (int) $item->id, $item->title, [
                    'status' => ['old' => 'published', 'new' => 'expired'],
                ]);
            }
        }

        $months = max(1, (int) config('library_module.events_retention_months', 24));
        $pruned = LibraryEvent::where('created_at', '<', $now->copy()->subMonths($months))->limit(5000)->delete();

        return ['published' => $published, 'expired' => $expired, 'pruned' => (int) $pruned];
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    private function assertNotPending(LibraryItem $item): void
    {
        if ($item->status === 'pending_approval') {
            $item->setRawAttributes($this->heal($item)->getAttributes(), true);
        }
        if ($item->status === 'pending_approval') {
            throw new AccessRefused('This item is waiting for approval. It can change again once it is decided.', 'pending_approval', 422);
        }
    }

    private static function clean($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
