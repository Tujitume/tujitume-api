<?php

namespace App\Modules\Mentorship\Linkables;

use App\Models\Auth\User;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Features;
use App\Modules\Meetings\Contracts\LinkableResolver;
use App\Modules\Mentorship\Support\MentorshipModule;

/**
 * "mentorship_milestone": a mentorship milestone's sessions (id = the program milestone). Seen by the applicant, the
 * milestone's coach (and a coach who hosted one of its sessions before a handover: Meetings lets participants in anyway)
 * and the program organization's team with mentorship.view on it.
 */
class MentorshipMilestoneLinkable implements LinkableResolver
{
    public const TYPE = MentorshipModule::LINKABLE;

    private function milestone(int $id): ?ProgramMilestone
    {
        $milestone = ProgramMilestone::with('application.program')->find($id);

        return $milestone && $milestone->isMentorship() && $milestone->application?->program ? $milestone : null;
    }

    public function anchors(int $id): ?array
    {
        $milestone = $this->milestone($id);
        if (! $milestone) {
            return null;
        }

        return [
            'organization_id' => MentorshipModule::organizationOf($milestone),
            'program_id' => (int) $milestone->application->program_id,
            'application_id' => (int) $milestone->app_id,
        ];
    }

    public function canView(User $user, int $id): bool
    {
        $milestone = $this->milestone($id);
        if (! $milestone) {
            return false;
        }
        if ((int) $milestone->application->user_id === (int) $user->id || (int) $milestone->coach_user_id === (int) $user->id) {
            return true;
        }
        $organizationId = MentorshipModule::organizationOf($milestone);

        return $organizationId !== null && Features::organizationOf($user) === $organizationId
            && AccessEngine::can($user, 'mentorship.view', $milestone);
    }

    public function summary(int $id): ?array
    {
        $milestone = $this->milestone($id);
        if (! $milestone) {
            return null;
        }

        return [
            'title' => 'Mentorship: '.($milestone->title ?: 'milestone '.$milestone->sequence_order),
            'subtitle' => $milestone->application->program->program_title,
        ];
    }

    public function route(int $id, ?User $viewer = null): ?array
    {
        $milestone = $this->milestone($id);
        if (! $milestone) {
            return null;
        }
        if ($viewer && (int) $milestone->application->user_id === (int) $viewer->id) {
            return ['name' => 'dashboard.entrepreneur.programsDealroom.detail', 'params' => ['id' => (int) $milestone->app_id]];
        }
        $organizationId = MentorshipModule::organizationOf($milestone);
        if ($viewer && $organizationId !== null && Features::organizationOf($viewer) === $organizationId) {
            return ['name' => 'dashboard.programOrg.programDealroomDetail', 'params' => ['id' => (int) $milestone->app_id]];
        }

        return ['name' => 'dashboard.businessCoach.mentorship', 'params' => []];
    }
}
