<?php

namespace App\Modules\Library\Http\Controllers;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\Library\Services\AnalyticsService;
use App\Modules\Library\Services\ChangeService;
use App\Modules\Library\Services\LibraryService;
use App\Modules\Library\Services\ReaderService;
use App\Modules\Library\Services\ShareService;
use App\Modules\Library\Support\LibraryAccess;
use App\Modules\Library\Support\LibraryFiles;
use App\Modules\Library\Support\Payloads;
use App\Modules\Library\Support\Publication;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The staff Library manager: items, their versions, publishing, previews and analytics. */
class ItemController extends LibraryController
{
    private const FLAGS = ['allow_download', 'required_reading', 'requires_acknowledgement', 'ask_again'];

    public function __construct(private LibraryService $library, private ShareService $share, private ReaderService $reader, private AnalyticsService $analytics)
    {
    }

    /** GET library/meta */
    public function meta(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $files = [];
        foreach (LibraryItem::TYPES as $type) {
            $rules = LibraryFiles::rulesFor($type);
            $files[$type] = $rules ? ['types' => $rules['types'], 'max_kb' => (int) $rules['max_kb']] : null;
        }

        return $this->ok('Library settings.', [
            'types' => LibraryItem::TYPES,
            'url_types' => LibraryItem::URL_TYPES,
            'statuses' => LibraryItem::STATUSES,
            'audience_types' => LibraryAudience::TYPES,
            'files' => $files,
            'uploads_on' => LibraryFiles::uploadsOn(),
            'approvals_available' => Publication::gateReady(),
            'link_minutes' => (int) config('library_module.link_minutes', 5),
            'retention_months' => (int) config('library_module.events_retention_months', 24),
        ] + $this->places($request->user(), $organizationId));
    }

    /** The programs (and their cohorts) the person may place items in, for the editor's pickers */
    private function places($user, int $organizationId): array
    {
        $programs = \App\Models\Programs\Program::whereIn('id', \App\Modules\Library\Support\Audiences::programIdsOf($organizationId) ?: [0])
            ->orderBy('program_title')->limit(300)->get(['id', 'program_title'])
            ->filter(fn ($p) => LibraryAccess::canPlace($user, 'library.create', $organizationId, (int) $p->id)
                || LibraryAccess::canPlace($user, 'library.edit', $organizationId, (int) $p->id))
            ->map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->program_title])->values()->all();
        $cohorts = [];
        if ($programs && \App\Modules\Cohorts\Support\CohortDirectory::ready()) {
            $cohorts = \App\Modules\Cohorts\Models\Cohort::where('organization_id', $organizationId)->whereIn('program_id', array_column($programs, 'id'))
                ->orderBy('name')->limit(500)->get(['id', 'name', 'program_id'])
                ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'program_id' => (int) $c->program_id])->values()->all();
        }

        return ['programs' => $programs, 'cohorts' => $cohorts];
    }

    /** GET library/items */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', Rule::in(LibraryItem::TYPES)],
            'status' => ['nullable', Rule::in(LibraryItem::STATUSES)],
            'folder_id' => ['nullable'],
            'category_id' => ['nullable', 'integer'],
            'tag' => ['nullable', 'string', 'max:40'],
            'program_id' => ['nullable', 'integer'],
            'cohort_id' => ['nullable', 'integer'],
            'required' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['updated_at', 'created_at', 'title', 'publish_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $base = LibraryAccess::limit(LibraryItem::query()->where('library_items.organization_id', $organizationId), $request->user(), 'library.view', $organizationId);
        $query = (clone $base)
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->query('q'))).'%';
                $q->where(fn ($w) => $w->where('title', 'like', $term)->orWhere('description', 'like', $term)
                    ->orWhereIn('id', \App\Modules\Library\Models\LibraryItemTag::where('tag', 'like', $term)->select('library_item_id')));
            })
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('folder_id'), fn ($q) => $request->query('folder_id') === 'none'
                ? $q->whereNull('folder_id') : $q->where('folder_id', (int) $request->query('folder_id')))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', (int) $request->query('category_id')))
            ->when($request->filled('tag'), fn ($q) => $q->whereIn('id', \App\Modules\Library\Models\LibraryItemTag::where('organization_id', $organizationId)
                ->where('tag', Str::lower(trim((string) $request->query('tag'))))->select('library_item_id')))
            ->when($request->filled('program_id'), fn ($q) => $q->where('program_id', (int) $request->query('program_id')))
            ->when($request->filled('cohort_id'), fn ($q) => $q->where('cohort_id', (int) $request->query('cohort_id')))
            ->when($request->boolean('required'), fn ($q) => $q->where(fn ($w) => $w->where('required_reading', true)->orWhere('requires_acknowledgement', true)));

        $total = (clone $query)->count();
        $perPage = (int) $request->query('per_page', 25);
        $page = (int) $request->query('page', 1);
        $sort = (string) $request->query('sort', 'updated_at');
        $direction = (string) $request->query('direction', $sort === 'title' ? 'asc' : 'desc');
        $items = $query->with(['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange'])
            ->withCount(['audiences' => fn ($q) => $q->where('effect', 'include')])
            ->orderBy($sort, $direction)->orderByDesc('id')->forPage($page, $perPage)->get();

        $stats = (clone $base)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all();

        return $this->ok('Library items.', [
            'items' => $items->map(fn (LibraryItem $i) => Payloads::item($i))->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($total / $perPage))],
            'stats' => array_merge(array_fill_keys(LibraryItem::STATUSES, 0), $stats),
            'tags' => \App\Modules\Library\Models\LibraryItemTag::where('organization_id', $organizationId)
                ->whereIn('library_item_id', (clone $base)->select('library_items.id'))->distinct()->orderBy('tag')->limit(200)->pluck('tag')->all(),
        ]);
    }

    /** GET library/items/{item} */
    public function show(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $item = $this->findItem($organizationId, $item, 'library.view', ['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange']);
        if ($item->pendingChange && ! app(ChangeService::class)->pending($item)) {
            $item->load('pendingChange'); // its request closed without a decision (D-081)
        }
        if ($item->status === 'pending_approval') {
            $item = $this->library->heal($item)->load(['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange']);
        }

        return $this->ok('Library item.', Payloads::item($item) + [
            'can' => [
                'edit' => LibraryAccess::can($request->user(), 'library.edit', $item),
                'publish' => LibraryAccess::can($request->user(), 'library.publish', $item),
                'assign' => LibraryAccess::can($request->user(), 'library.assign', $item),
                'delete' => LibraryAccess::can($request->user(), 'library.delete', $item),
                'export' => LibraryAccess::can($request->user(), 'library.export', $item),
            ],
        ]);
    }

    /** POST library/items (multipart when it carries a file) */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.create');
        $this->booleans($request, self::FLAGS);
        $data = $request->validate([
            'type' => ['required', Rule::in(LibraryItem::TYPES)],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'body' => ['nullable', 'string', 'max:20000'],
            'program_id' => ['nullable', 'integer'],
            'cohort_id' => ['nullable', 'integer'],
            'folder_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:40'],
            'publish_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'allow_download' => ['nullable', 'boolean'],
            'required_reading' => ['nullable', 'boolean'],
            'requires_acknowledgement' => ['nullable', 'boolean'],
            'url' => ['nullable', 'string', 'max:1000', 'url', 'regex:/^https?:\/\//i'],
            'file' => ['nullable', 'file'],
            'note' => ['nullable', 'string', 'max:500'],
            'audiences' => ['nullable', 'array', 'max:50'],
            'audiences.*.type' => ['required', Rule::in(LibraryAudience::TYPES)],
            'audiences.*.target_id' => ['nullable', 'integer'],
        ]);
        $data = $this->serverTimes($data);
        $this->assertDates($data['publish_at'] ?? null, $data['expires_at'] ?? null);
        if (! empty($data['url']) && ! in_array($data['type'], LibraryItem::URL_TYPES, true)) {
            throw new AccessRefused('This type of resource needs a file.', 'invalid', 422, ['errors' => ['url' => ['This type of resource needs a file.']]]);
        }
        if ($data['type'] === 'link' && $request->hasFile('file')) {
            throw new AccessRefused('A link takes a URL, not a file.', 'invalid', 422, ['errors' => ['file' => ['A link takes a URL, not a file.']]]);
        }
        $data = array_merge($data, $this->placement($organizationId, $data));
        if (! LibraryAccess::canPlace($request->user(), 'library.create', $organizationId, $data['program_id'] ?? null, $data['cohort_id'] ?? null)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'library.create']);
        }
        $audiences = [];
        if (! empty($data['audiences'])) {
            if (! LibraryAccess::canPlace($request->user(), 'library.assign', $organizationId, $data['program_id'] ?? null, $data['cohort_id'] ?? null)) {
                throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'library.assign']);
            }
            foreach ($data['audiences'] as $audience) {
                $audiences[] = $this->share->normalize($organizationId, $audience);
            }
        }

        $item = $this->library->create($request->user(), $organizationId, $data, $request->file('file'));
        if ($audiences) {
            $this->share->add($request->user(), $item, $audiences);
        }
        $item = $item->fresh(['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange']);

        return $this->ok('Saved.', Payloads::item($item), 201);
    }

    /** PATCH library/items/{item} */
    public function update(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.edit');
        $item = $this->findItem($organizationId, $item, 'library.edit');
        $this->booleans($request, self::FLAGS);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'body' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'program_id' => ['sometimes', 'nullable', 'integer'],
            'cohort_id' => ['sometimes', 'nullable', 'integer'],
            'folder_id' => ['sometimes', 'nullable', 'integer'],
            'category_id' => ['sometimes', 'nullable', 'integer'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:40'],
            'publish_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'allow_download' => ['sometimes', 'boolean'],
            'required_reading' => ['sometimes', 'boolean'],
            'requires_acknowledgement' => ['sometimes', 'boolean'],
        ]);
        $data = $this->serverTimes($data);
        $this->assertDates(array_key_exists('publish_at', $data) ? $data['publish_at'] : $item->publish_at,
            array_key_exists('expires_at', $data) ? $data['expires_at'] : $item->expires_at);
        $placement = $this->placement($organizationId, $data, $item);
        $data = array_merge($data, $placement);
        if (array_key_exists('program_id', $placement) || array_key_exists('cohort_id', $placement)) {
            // Moving an item needs the permission where it goes too
            if (! LibraryAccess::canPlace($request->user(), 'library.edit', $organizationId, $data['program_id'] ?? $item->program_id, $data['cohort_id'] ?? $item->cohort_id)) {
                throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'library.edit']);
            }
        }
        if (array_key_exists('tags', $data)) {
            $data['tags'] = (array) ($data['tags'] ?? []);
        }

        $before = $item->pendingChange()->value('id');
        $item = $this->library->update($request->user(), $item, $data);
        $waiting = $item->pendingChange()->value('id');

        return $this->ok($waiting && $waiting !== $before ? 'Saved. The new title or text goes live once it is approved.' : 'Saved.', Payloads::item($item->fresh(['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange'])));
    }

    /** DELETE library/items/{item} */
    public function destroy(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.delete');
        $item = $this->findItem($organizationId, $item, 'library.delete');
        $this->library->delete($request->user(), $item);

        return $this->ok('Deleted.', ['id' => (int) $item->id]);
    }

    // ── Publishing ─────────────────────────────────────────────────────────────────────────────────────

    /** POST library/items/{item}/publish { publish_at?, expires_at? } */
    public function publish(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.publish');
        $item = $this->findItem($organizationId, $item, 'library.publish');
        $data = $request->validate([
            'publish_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ]);
        $item = $this->library->publish($request->user(), $item, $this->serverTimes($data));
        $message = match ($item->status) {
            'pending_approval' => 'Sent for approval.',
            'scheduled' => 'Scheduled.',
            default => 'Published.',
        };

        return $this->ok($message, Payloads::item($item->fresh(['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange'])));
    }

    /** POST library/items/{item}/unpublish */
    public function unpublish(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.publish');
        $item = $this->findItem($organizationId, $item, 'library.publish');

        return $this->ok('Unpublished.', Payloads::item($this->library->unpublish($request->user(), $item)));
    }

    /** POST library/items/{item}/archive */
    public function archive(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.publish');
        $item = $this->findItem($organizationId, $item, 'library.publish');

        return $this->ok('Archived.', Payloads::item($this->library->archive($request->user(), $item)));
    }

    // ── Versions ───────────────────────────────────────────────────────────────────────────────────────

    /** GET library/items/{item}/versions */
    public function versions(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $item = $this->findItem($organizationId, $item, 'library.view');
        $versions = LibraryVersion::where('library_item_id', $item->id)->orderByDesc('number')->get();

        return $this->ok('Versions.', ['items' => $versions->map(fn (LibraryVersion $v) => Payloads::version($v) + [
            'current' => (int) $v->id === (int) $item->current_version_id,
        ])->values()->all()]);
    }

    /** POST library/items/{item}/versions { file | url, note?, ask_again? } */
    public function addVersion(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.edit');
        $item = $this->findItem($organizationId, $item, 'library.edit');
        $this->booleans($request, self::FLAGS);
        $data = $request->validate([
            'file' => ['nullable', 'file'],
            'url' => ['nullable', 'string', 'max:1000', 'url', 'regex:/^https?:\/\//i'],
            'note' => ['nullable', 'string', 'max:500'],
            'ask_again' => ['nullable', 'boolean'],
        ]);
        $version = $this->library->addVersion($request->user(), $item, $request->file('file'), $data['url'] ?? null, $data['note'] ?? null, (bool) ($data['ask_again'] ?? false));

        return $this->ok(self::versionMessage($version, 'New version added.'), [
            'version' => Payloads::version($version),
            'item' => Payloads::item($item->fresh(['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange'])),
        ], 201);
    }

    /** POST library/items/{item}/versions/{version}/restore { note? } */
    public function restoreVersion(Request $request, $item, $version)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.edit');
        $item = $this->findItem($organizationId, $item, 'library.edit');
        $old = is_numeric($version) ? LibraryVersion::where('library_item_id', $item->id)->find((int) $version) : null;
        if (! $old) {
            throw new AccessRefused('Version not found.', 'not_found', 404);
        }
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $new = $this->library->restoreVersion($request->user(), $item, $old, $data['note'] ?? null);

        return $this->ok(self::versionMessage($new, 'Version restored.'), [
            'version' => Payloads::version($new),
            'item' => Payloads::item($item->fresh(['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange'])),
        ], 201);
    }

    /** DELETE library/items/{item}/change: the person who made the waiting change takes it back (D-081) */
    public function withdrawChange(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.edit');
        $item = $this->findItem($organizationId, $item, 'library.edit');
        app(ChangeService::class)->withdraw($request->user(), $item);

        return $this->ok('Change withdrawn.', Payloads::item($item->fresh(['program', 'folder', 'category', 'tags', 'currentVersion', 'versions', 'pendingChange'])));
    }

    private static function versionMessage(LibraryVersion $version, string $done): string
    {
        $waiting = \App\Modules\Library\Models\LibraryChange::where('library_version_id', $version->id)->where('status', 'pending_approval')->exists();

        return match (true) {
            $waiting => 'Sent for approval. The current version stays live until it is approved.',
            $version->isReady() => $done,
            in_array($version->status, ['infected', 'failed'], true) => 'The file did not pass its virus check and was not added.',
            default => $done.' It will replace the current one once its virus check is done.',
        };
    }

    /** POST library/items/{item}/preview { download?, version_id? }: staff open any version, drafts too (not counted) */
    public function preview(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $item = $this->findItem($organizationId, $item, 'library.view');
        $data = $request->validate(['download' => ['nullable', 'boolean'], 'version_id' => ['nullable', 'integer']]);
        $version = null;
        if (! empty($data['version_id'])) {
            $version = LibraryVersion::where('library_item_id', $item->id)->find((int) $data['version_id']);
            if (! $version) {
                throw new AccessRefused('Version not found.', 'not_found', 404);
            }
        }
        $download = (bool) ($data['download'] ?? false);
        $content = $this->reader->content($item, $download, $version);
        if ($download && $content['kind'] === 'file') {
            AccessAudit::log($organizationId, $request->user(), 'library_downloaded', 'library_item', (int) $item->id, $item->title, [
                'version' => ['old' => null, 'new' => $content['version'] ?? null],
                'file' => ['old' => null, 'new' => $content['file']['name'] ?? null],
                'as' => ['old' => null, 'new' => 'staff'],
            ]);
        }

        return $this->ok('Link ready.', $content);
    }

    // ── Analytics ──────────────────────────────────────────────────────────────────────────────────────

    /** GET library/items/{item}/analytics */
    public function analytics(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $item = $this->findItem($organizationId, $item, 'library.view');

        return $this->ok('Library analytics.', $this->analytics->forItem($item));
    }

    /** GET library/items/{item}/analytics/export: CSV, one row per person (names only), audited */
    public function export(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.export');
        $item = $this->findItem($organizationId, $item, 'library.export');
        $rows = $this->analytics->rows($item);
        AccessAudit::log($organizationId, $request->user(), 'library_exported', 'library_item', (int) $item->id, $item->title, [
            'rows' => ['old' => null, 'new' => count($rows)],
        ]);

        $name = 'library-'.$item->id.'-analytics.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Name', 'Still shared', 'Views', 'Downloads', 'First opened', 'Last opened', 'Acknowledged at']);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => self::csvSafe((string) $v), array_values($row)));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** A cell that a spreadsheet would run as a formula is written as text */
    private static function csvSafe(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
