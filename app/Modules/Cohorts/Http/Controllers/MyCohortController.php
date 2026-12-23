<?php

namespace App\Modules\Cohorts\Http\Controllers;

use App\Http\Resources\ApiResponseResource;
use App\Models\Organizations\Organization;
use App\Modules\Access\Modules;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Services\CohortStaffService;
use App\Modules\Cohorts\Support\CohortAccess;
use App\Support\ApiContract;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * GET my/cohorts: the signed-in participant's cohorts, current first, in organizations where Cohort Management is on.
 * Only the person's own memberships; staff appear by name and role only (no emails), and a removal reason is never
 * shown here (it is the organization's note).
 */
class MyCohortController extends Controller
{
    public function index(Request $request, CohortStaffService $staff)
    {
        $user = $request->user();
        $members = CohortMember::where('user_id', $user->id)->whereHas('cohort')
            ->with(['cohort.program:id,program_title,user_id,organization_id', 'application:id,status'])->orderByRaw('left_at is not null')->orderByDesc('joined_at')->get()
            ->filter(fn (CohortMember $m) => Modules::on('cohorts', (int) $m->organization_id));

        $organizations = Organization::whereIn('id', $members->pluck('organization_id')->unique())->get(['id', 'name'])->keyBy('id');

        $items = $members->map(function (CohortMember $m) use ($staff, $organizations) {
            $cohort = $m->cohort;

            return [
                'id' => (int) $m->id,
                'active' => $m->left_at === null,
                'joined_at' => $m->joined_at?->toISOString(),
                'left_at' => $m->left_at?->toISOString(),
                'application_id' => $m->application_id ? (int) $m->application_id : null,
                // The participant's own deal room (dashboard.entrepreneur.programsDealroom.detail) exists once awarded
                'workspace' => [
                    'available' => $m->application !== null && in_array($m->application->status, CohortAccess::DEAL_ROOM, true),
                    'application_id' => $m->application_id ? (int) $m->application_id : null,
                ],
                'cohort' => [
                    'id' => (int) $cohort->id,
                    'name' => $cohort->name,
                    'description' => $cohort->description,
                    'status' => ApiContract::statusMeta('cohort', $cohort->status),
                    'starts_on' => $cohort->starts_on?->format('Y-m-d'),
                    'ends_on' => $cohort->ends_on?->format('Y-m-d'),
                ],
                'program' => ['id' => (int) $cohort->program_id, 'title' => $cohort->program?->program_title],
                'organization' => ['id' => (int) $m->organization_id, 'name' => $organizations[$m->organization_id]->name ?? null],
                // Staff whose membership is active, by name and role only
                'staff' => $staff->of($cohort)->filter(fn ($a) => \App\Models\Auth\OrganizationUserRole::where('organization_id', $a->organization_id)
                    ->where('user_id', $a->user_id)->where('status', 'active')->exists())->map(fn ($a) => [
                    'name' => CohortAccess::personName($a->user),
                    'role' => $a->role?->name,
                ])->filter(fn ($s) => $s['name'])->values()->all(),
            ];
        })->values()->all();

        return ApiResponseResource::success('Your cohorts.', ['items' => $items]);
    }
}
