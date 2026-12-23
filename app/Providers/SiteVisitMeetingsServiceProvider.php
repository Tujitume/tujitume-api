<?php

namespace App\Providers;

use App\Modules\Access\AccessAudit;
use App\Modules\Meetings\Linkables\SiteVisitLinkable;
use App\Modules\Meetings\Support\Linkables;
use App\Service\Program\SiteVisitMeetings;
use App\Service\Program\SiteVisitNotices;
use Illuminate\Support\ServiceProvider;

/**
 * Online site visits (program expansion, Phase 10D; behind the meetings module of the program's organization): a site
 * visit is a record meetings link to (`site_visit`), and its owner actions have named audit entries. The routes live in
 * routes/api/v1/programs.php (monitoring group), the code in SiteVisitMeetingController, SiteVisitMeetings and
 * SiteVisitNotices. To remove it: this provider's line in config/app.php, those files, the 2026_12_23_930001
 * migration (roll back first) and the Phase 10D lines marked in SiteVisitController and MEController.
 */
class SiteVisitMeetingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SiteVisitMeetings::class);
        $this->app->singleton(SiteVisitNotices::class);
    }

    public function boot(): void
    {
        Linkables::register(SiteVisitLinkable::TYPE, new SiteVisitLinkable());
        AccessAudit::register(['site_visit_rescheduled', 'site_visit_cancelled', 'site_visit_link_set']);
    }
}
