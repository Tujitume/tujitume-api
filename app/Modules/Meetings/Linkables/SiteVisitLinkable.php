<?php

namespace App\Modules\Meetings\Linkables;

use App\Models\Auth\User;
use App\Models\Programs\Monitoring\MESiteVisit;
use App\Modules\Meetings\Contracts\LinkableResolver;
use App\Service\Program\ProgramAccess;

/**
 * A site visit as a record meetings link to (Phase 10D, linkable type `site_visit`). The meeting booked for a visit
 * belongs to the program's organization, program and application. Its meetings can be seen by the program's team, the
 * visit officer and the applicant (the officer and the applicant only once the checkpoint was sent).
 */
class SiteVisitLinkable implements LinkableResolver
{
    public const TYPE = 'site_visit';

    public function anchors(int $id): ?array
    {
        $visit = $this->visit($id);
        $application = $visit?->checkpoint?->application;
        if (! $visit || ! $application) {
            return null;
        }

        return [
            'organization_id' => $application->program?->organizationId(),
            'program_id' => $application->program_id ? (int) $application->program_id : null,
            'application_id' => (int) $application->id,
        ];
    }

    public function canView(User $user, int $id): bool
    {
        $visit = $this->visit($id);
        $application = $visit?->checkpoint?->application;
        if (! $visit || ! $application || ! $application->program) {
            return false;
        }
        if ((new ProgramAccess())->ownsProgram($user, $application->program)) {
            return true;
        }
        if (! $visit->checkpoint->sent_at) {
            return false;
        }

        return (int) $visit->reviewer_id === (int) $user->id || (int) $application->user_id === (int) $user->id;
    }

    public function summary(int $id): ?array
    {
        $visit = $this->visit($id);
        if (! $visit) {
            return null;
        }
        $checkpoint = $visit->checkpoint?->checkpoint_name ?: 'Checkpoint '.$visit->checkpoint_id;
        $business = $visit->checkpoint?->application?->startup_name;

        return [
            'title' => 'Site visit: '.$checkpoint,
            'subtitle' => trim(($business ? $business.' · ' : '').($visit->isOnline() ? 'Online' : 'In person')),
        ];
    }

    /**
     * The officer opens their visit page (a Business Coach their coach area, a service provider their Program Work, a
     * team member their site visit requests), the applicant their deal room's monitoring, the program team the
     * application's monitoring page.
     */
    public function route(int $id, ?User $viewer = null): ?array
    {
        $visit = $this->visit($id);
        $application = $visit?->checkpoint?->application;
        if (! $visit || ! $application) {
            return null;
        }
        if ($viewer && (int) $visit->reviewer_id === (int) $viewer->id) {
            return match ((int) $viewer->user_type_id) {
                3 => ['name' => 'dashboard.serviceProvider.programWork.siteVisitReport', 'params' => ['visitId' => (int) $visit->id]],
                4 => ['name' => 'dashboard.programOrg.siteVisitRequests', 'params' => []],
                default => ['name' => 'dashboard.businessCoach.siteVisitDetail', 'params' => ['id' => (int) $visit->id]],
            };
        }
        if ($viewer && (int) $application->user_id === (int) $viewer->id) {
            return ['name' => 'dashboard.entrepreneur.programsDealroom.monitoring', 'params' => ['id' => (int) $application->id]];
        }

        return ['name' => 'dashboard.programOrg.dealroom.monitoring', 'params' => ['id' => (int) $application->id]];
    }

    private function visit(int $id): ?MESiteVisit
    {
        return MESiteVisit::with(['checkpoint.application.program'])->find($id);
    }
}
