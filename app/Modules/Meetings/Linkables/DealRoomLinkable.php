<?php

namespace App\Modules\Meetings\Linkables;

use App\Models\Auth\User;
use App\Models\Programs\ProgramApplication;
use App\Modules\Meetings\Contracts\LinkableResolver;
use App\Service\Program\ProgramAccess;

/**
 * "deal_room": a program application's deal room (id = the application). Its meetings are seen by the applicant and
 * by the program organization's team with access to the application's program (ProgramAccess::ownsProgram, which
 * follows the access engine when it is on). Reviewers and auditors are not part of it.
 */
class DealRoomLinkable implements LinkableResolver
{
    public const TYPE = 'deal_room';

    private function application(int $id): ?ProgramApplication
    {
        return ProgramApplication::with('program')->find($id);
    }

    public function anchors(int $id): ?array
    {
        $application = $this->application($id);
        if (! $application || ! $application->program) {
            return null;
        }

        return [
            'organization_id' => $application->program->organizationId(),
            'program_id' => (int) $application->program_id,
            'application_id' => (int) $application->id,
        ];
    }

    public function canView(User $user, int $id): bool
    {
        $application = $this->application($id);
        if (! $application || ! $application->program) {
            return false;
        }
        $access = app(ProgramAccess::class);

        return $access->isApplicant($user, $application)
            || ($application->program_owner_id && (int) $application->program_owner_id === (int) $user->id)
            || $access->ownsProgram($user, $application->program);
    }

    public function summary(int $id): ?array
    {
        $application = $this->application($id);
        if (! $application) {
            return null;
        }
        $name = $application->applicantProfile()['applicant_name'] ?? $application->startup_name;

        return [
            'title' => trim((string) $name) !== '' ? (string) $name : 'Deal room',
            'subtitle' => $application->program?->program_title,
        ];
    }

    public function route(int $id, ?User $viewer = null): ?array
    {
        $application = $this->application($id);
        if (! $application) {
            return null;
        }
        $applicant = $viewer && app(ProgramAccess::class)->isApplicant($viewer, $application);

        return $applicant
            ? ['name' => 'dashboard.entrepreneur.programsDealroom.detail', 'params' => ['id' => (int) $application->id]]
            : ['name' => 'dashboard.programOrg.programDealroomDetail', 'params' => ['id' => (int) $application->id]];
    }
}
