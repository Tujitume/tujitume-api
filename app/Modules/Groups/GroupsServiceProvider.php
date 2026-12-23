<?php

namespace App\Modules\Groups;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\RouteMap;
use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Modules\Groups\Console\PurgeCommand;
use App\Modules\Groups\Console\SyncChannelsCommand;
use App\Modules\Groups\Listeners\GroupListeners;
use App\Modules\Groups\Services\ChannelSync;
use App\Modules\Groups\Services\GroupService;
use App\Modules\Groups\Services\MessageService;
use App\Modules\Groups\Services\RetentionPurge;
use App\Modules\SecureFiles\Events\FileScanned;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Group messaging and file sharing (program expansion, Phase 7): private groups, program and cohort channels made
 * from membership, owners and moderators, threads, mentions, pins, read receipts, search, mute, announcement-only
 * channels, scanned attachments (SecureFiles) and a retention policy. Behind GROUPS_MODULE_ENABLED and the
 * organization's switch (App\Modules\Access\Modules): while off, its routes answer 404 and its listeners do nothing.
 * One-to-one messages are not touched. To remove it: delete app/Modules/Groups, routes/api/groups.php,
 * config/groups_module.php, resources/views/groups, the 2026_12_23_600001 migration (roll back first), this
 * provider's line in config/app.php, the group.{id} channel in routes/channels.php and the groups:purge line in
 * app/Console/Kernel.php.
 */
class GroupsServiceProvider extends ServiceProvider
{
    public const AUDIT_ACTIONS = [
        'group_created', 'group_updated', 'group_archived', 'group_restored', 'group_deleted',
        'group_member_added', 'group_member_removed', 'group_role_changed',
        'group_message_deleted', 'group_message_pinned', 'group_message_unpinned',
        'group_attachment_uploaded', 'group_attachment_blocked',
        'group_retention_changed', 'group_settings_changed', 'group_channels_synced', 'group_purged',
    ];

    public function register(): void
    {
        foreach ([GroupService::class, MessageService::class, ChannelSync::class, RetentionPurge::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(self::AUDIT_ACTIONS);

        RateLimiter::for('groups-changes', fn (Request $r) => Limit::perMinute((int) config('groups_module.changes_per_minute', 30))
            ->by('groups-changes:'.($r->user()?->id ?: $r->ip())));
        RateLimiter::for('groups-posting', fn (Request $r) => Limit::perMinute((int) config('groups_module.posts_per_minute', 30))
            ->by('groups-posting:'.($r->user()?->id ?: $r->ip())));
        RateLimiter::for('groups-uploads', fn (Request $r) => Limit::perMinute((int) config('groups_module.uploads_per_minute', 10))
            ->by('groups-uploads:'.($r->user()?->id ?: $r->ip())));

        $this->loadRoutesFrom(base_path('routes/api/groups.php'));

        Event::listen(CohortMembershipChanged::class, [GroupListeners::class, 'cohortMembershipChanged']);
        Event::listen(AccessChanged::class, [GroupListeners::class, 'accessChanged']);
        if (class_exists(FileScanned::class)) {
            Event::listen(FileScanned::class, [GroupListeners::class, 'fileScanned']);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeCommand::class, SyncChannelsCommand::class]);
        }
    }
}
