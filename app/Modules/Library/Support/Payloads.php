<?php

namespace App\Modules\Library\Support;

use App\Models\Auth\User;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryCategory;
use App\Modules\Library\Models\LibraryChange;
use App\Modules\Library\Models\LibraryFolder;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\Library\Services\ShareService;

/** The shapes the library API sends (documentation/frontend/api/v1/programs/library/). Never a file's path or disk. */
final class Payloads
{
    /** @var array<int,string|null> */
    private static array $names = [];

    public static function person(?int $userId): ?array
    {
        if (! $userId) {
            return null;
        }
        if (! array_key_exists($userId, self::$names)) {
            $user = User::find($userId);
            self::$names[$userId] = $user ? (trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: null)) : null;
        }

        return ['id' => $userId, 'name' => self::$names[$userId]];
    }

    public static function version(?LibraryVersion $version): ?array
    {
        if (! $version) {
            return null;
        }

        return [
            'id' => (int) $version->id,
            'number' => (int) $version->number,
            'kind' => $version->kind,
            'url' => $version->kind === 'url' ? $version->url : null,
            'file' => $version->kind === 'file' ? ['name' => $version->file_name, 'mime' => $version->mime, 'size' => (int) $version->size] : null,
            'note' => $version->note,
            'status' => $version->status,
            'restored_from' => $version->restored_from,
            'created_by' => self::person($version->created_by ? (int) $version->created_by : null),
            'created_at' => $version->created_at,
        ];
    }

    /** The staff view of an item */
    public static function item(LibraryItem $item): array
    {
        $pending = $item->relationLoaded('versions')
            ? $item->versions->where('status', 'pending_scan')->sortByDesc('number')->first()
            : LibraryVersion::where('library_item_id', $item->id)->where('status', 'pending_scan')->orderByDesc('number')->first();

        return [
            'id' => (int) $item->id,
            'type' => $item->type,
            'title' => $item->title,
            'description' => $item->description,
            'body' => $item->type === 'faq' ? $item->body : null,
            'status' => $item->status,
            'live' => $item->isLive(),
            'program' => $item->program_id ? ['id' => (int) $item->program_id, 'name' => $item->program?->program_title] : null,
            'cohort_id' => $item->cohort_id,
            'folder' => $item->folder_id ? ['id' => (int) $item->folder_id, 'name' => $item->folder?->name] : null,
            'category' => $item->category_id ? ['id' => (int) $item->category_id, 'name' => $item->category?->name] : null,
            'tags' => $item->tags->pluck('tag')->sort()->values()->all(),
            'publish_at' => $item->publish_at,
            'expires_at' => $item->expires_at,
            'published_at' => $item->published_at,
            'archived_at' => $item->archived_at,
            'allow_download' => (bool) $item->allow_download,
            'required_reading' => (bool) $item->required_reading,
            'requires_acknowledgement' => (bool) $item->requires_acknowledgement,
            'ack_from_version' => (int) $item->ack_from_version,
            'version' => self::version($item->currentVersion),
            'pending_version' => $pending && (! $item->currentVersion || $pending->number > $item->currentVersion->number) ? self::version($pending) : null,
            'version_count' => (int) $item->version_count,
            'audiences_count' => (int) ($item->audiences_count ?? $item->audiences()->where('effect', 'include')->count()),
            'approval_request_id' => $item->approval_request_id ? (int) $item->approval_request_id : null,
            'review_note' => $item->review_note,
            'pending_change' => self::change($item->relationLoaded('pendingChange') ? $item->pendingChange : $item->pendingChange()->first()),
            'created_by' => self::person($item->created_by ? (int) $item->created_by : null),
            'created_at' => $item->created_at,
            'updated_at' => $item->updated_at,
        ];
    }

    /** A change to a published item waiting for approval (D-081): what will go live once it is approved */
    public static function change(?LibraryChange $change): ?array
    {
        if (! $change) {
            return null;
        }
        $payload = (array) $change->payload;
        $share = app(ShareService::class);

        return [
            'id' => (int) $change->id,
            'kind' => $change->kind,
            'status' => $change->status,
            'title' => array_key_exists('title', $payload) ? $payload['title'] : null,
            'body' => array_key_exists('body', $payload) ? $payload['body'] : null,
            'body_changed' => array_key_exists('body', $payload),
            'version' => $change->library_version_id ? self::version(LibraryVersion::find($change->library_version_id)) : null,
            'ask_again' => (bool) ($payload['ask_again'] ?? false),
            'audiences' => array_map(fn ($a) => $share->label(new LibraryAudience([
                'organization_id' => $change->organization_id, 'type' => $a['type'] ?? '', 'target_id' => $a['target_id'] ?? null, 'effect' => 'include',
            ])), (array) ($payload['add'] ?? [])),
            'restore' => array_map(fn ($id) => $share->personName((int) $id), (array) ($payload['restore'] ?? [])),
            'approval_request_id' => $change->approval_request_id ? (int) $change->approval_request_id : null,
            'created_by' => self::person($change->created_by ? (int) $change->created_by : null),
            'created_at' => $change->created_at,
        ];
    }

    /** The reader's view (no drafts, no audiences, no approval details) */
    public static function shared(LibraryItem $item, array $state, ?string $organization): array
    {
        $version = $item->currentVersion;

        return [
            'id' => (int) $item->id,
            'type' => $item->type,
            'title' => $item->title,
            'description' => $item->description,
            'organization' => $organization,
            'category' => $item->category_id ? ['id' => (int) $item->category_id, 'name' => $item->category?->name] : null,
            'tags' => $item->tags->pluck('tag')->sort()->values()->all(),
            'has_file' => $version?->kind === 'file',
            'file' => $version?->kind === 'file' ? ['name' => $version->file_name, 'mime' => $version->mime, 'size' => (int) $version->size] : null,
            'version' => $version ? (int) $version->number : null,
            'allow_download' => (bool) $item->allow_download,
            'required_reading' => (bool) $item->required_reading,
            'requires_acknowledgement' => (bool) $item->requires_acknowledgement,
            'published_at' => $item->published_at ?? $item->publish_at,
            'expires_at' => $item->expires_at,
            'updated_at' => $item->updated_at,
            'viewed' => (bool) ($state['viewed'] ?? false),
            'acknowledged_at' => $state['acknowledged_at'] ?? null,
            'done' => $item->requires_acknowledgement ? ($state['acknowledged_at'] ?? null) !== null : (! $item->required_reading || ($state['viewed'] ?? false)),
        ];
    }

    public static function audience(LibraryAudience $audience, ShareService $share, ?int $people = null): array
    {
        return array_filter([
            'id' => (int) $audience->id,
            'type' => $audience->type,
            'target_id' => $audience->target_id,
            'target_name' => $share->targetName($audience),
            'effect' => $audience->effect,
            'people' => $people,
            'created_by' => self::person($audience->created_by ? (int) $audience->created_by : null),
            'created_at' => $audience->created_at,
        ], fn ($v, $k) => $k !== 'people' || $v !== null, ARRAY_FILTER_USE_BOTH);
    }

    public static function folder(LibraryFolder $folder, int $items): array
    {
        return [
            'id' => (int) $folder->id,
            'name' => $folder->name,
            'description' => $folder->description,
            'parent_id' => $folder->parent_id ? (int) $folder->parent_id : null,
            'program' => $folder->program_id ? ['id' => (int) $folder->program_id, 'name' => \App\Models\Programs\Program::whereKey($folder->program_id)->value('program_title')] : null,
            'items_count' => $items,
            'created_at' => $folder->created_at,
            'updated_at' => $folder->updated_at,
        ];
    }

    public static function category(LibraryCategory $category, int $items): array
    {
        return ['id' => (int) $category->id, 'name' => $category->name, 'items_count' => $items, 'created_at' => $category->created_at];
    }
}
