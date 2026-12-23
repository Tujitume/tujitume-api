<?php

namespace App\Modules\Meetings\Support;

use App\Models\Auth\User;
use App\Modules\Meetings\Contracts\LinkableResolver;
use App\Service\Misc\ErrorLogService;

/**
 * The kinds of record a meeting can be linked to. Each module registers its own from its service provider:
 *   Linkables::register('mentorship_milestone', new MentorshipMilestoneLinkable());   // 10C
 *   Linkables::register('site_visit', new SiteVisitLinkable());                       // 10D
 *   Linkables::register('deal_room', new DealRoomLinkable());                         // 10B (a program application)
 * Types are short snake_case names (max 40 characters, stored in meetings.linkable_type).
 */
final class Linkables
{
    /** @var array<string, LinkableResolver> */
    private static array $resolvers = [];

    public static function register(string $type, LinkableResolver $resolver): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $type)) {
            throw new \InvalidArgumentException('Linkable types are snake_case, up to 40 characters: '.$type);
        }
        self::$resolvers[$type] = $resolver;
    }

    public static function has(?string $type): bool
    {
        return $type !== null && isset(self::$resolvers[$type]);
    }

    public static function get(?string $type): ?LinkableResolver
    {
        return $type !== null ? (self::$resolvers[$type] ?? null) : null;
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::$resolvers);
    }

    /** ['organization_id', 'program_id', 'application_id'] of a record, or null (unknown type or no such record) */
    public static function anchors(?string $type, ?int $id): ?array
    {
        $resolver = self::get($type);
        if (! $resolver || ! $id) {
            return null;
        }
        try {
            $anchors = $resolver->anchors($id);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['linkable' => $type, 'id' => $id]);

            return null;
        }
        if ($anchors === null) {
            return null;
        }

        return [
            'organization_id' => isset($anchors['organization_id']) && $anchors['organization_id'] ? (int) $anchors['organization_id'] : null,
            'program_id' => isset($anchors['program_id']) && $anchors['program_id'] ? (int) $anchors['program_id'] : null,
            'application_id' => isset($anchors['application_id']) && $anchors['application_id'] ? (int) $anchors['application_id'] : null,
        ];
    }

    public static function canView(User $user, ?string $type, ?int $id): bool
    {
        $resolver = self::get($type);
        if (! $resolver || ! $id) {
            return false;
        }
        try {
            return $resolver->canView($user, $id);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['linkable' => $type, 'id' => $id]);

            return false;
        }
    }

    /**
     * What the app shows for a linked meeting: {type, id, title, subtitle, route}; null when not linked. A record the
     * viewer may not open shows its type only (no title, no route).
     */
    public static function describe(?string $type, ?int $id, ?User $viewer, bool $mayOpen): ?array
    {
        if (! $type || ! $id) {
            return null;
        }
        $resolver = self::get($type);
        $entry = ['type' => $type, 'id' => (int) $id, 'title' => null, 'subtitle' => null, 'route' => null];
        if (! $resolver || ! $mayOpen) {
            return $entry;
        }
        try {
            $summary = $resolver->summary((int) $id) ?: [];
            $entry['title'] = isset($summary['title']) ? (string) $summary['title'] : null;
            $entry['subtitle'] = isset($summary['subtitle']) ? (string) $summary['subtitle'] : null;
            $entry['route'] = $resolver->route((int) $id, $viewer);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['linkable' => $type, 'id' => $id]);
        }

        return $entry;
    }

    /** Tests only */
    public static function forget(string $type): void
    {
        unset(self::$resolvers[$type]);
    }
}
