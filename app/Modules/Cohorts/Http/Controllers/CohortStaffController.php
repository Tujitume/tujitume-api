<?php

namespace App\Modules\Cohorts\Http\Controllers;

use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Cohorts\Services\CohortStaffService;
use Illuminate\Http\Request;

/** The team members given a role for a cohort (the access engine's cohort scope). */
class CohortStaffController extends CohortsController
{
    public function __construct(private CohortStaffService $staff)
    {
    }

    /** GET cohorts/{cohort}/staff */
    public function index(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.view');

        return $this->ok('Cohort staff.', ['items' => $this->staff->of($cohort)->map(fn ($a) => CohortStaffService::payload($a))->values()->all()]);
    }

    /** GET cohorts/{cohort}/staff/options: team members and custom roles to choose from */
    public function options(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.assign');

        return $this->ok('Staff options.', $this->staff->options($request->user(), $cohort));
    }

    /** POST cohorts/{cohort}/staff { user_id, role_id } */
    public function store(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.assign');
        $data = $request->validate(['user_id' => ['required', 'integer'], 'role_id' => ['required', 'integer']]);
        $organizationId = (int) $cohort->organization_id;
        $member = $this->member($organizationId, $data['user_id']);
        $role = AccessRole::availableTo($organizationId)->with('permissions')->find($data['role_id']);
        if (! $role) {
            throw new AccessRefused('Role not found.', 'not_found', 404, ['errors' => ['role_id' => ['Role not found.']]]);
        }
        $assignment = $this->staff->give($request->user(), $cohort, $member, $role);

        return $this->ok('Role given for this cohort.', CohortStaffService::payload($assignment->load(['role', 'user', 'targets'])), 201);
    }

    /** DELETE cohorts/{cohort}/staff/{assignment} */
    public function destroy(Request $request, $cohort, $assignment)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.assign');
        $found = AccessRoleAssignment::where('organization_id', $cohort->organization_id)->where('scope_type', 'cohorts')
            ->whereHas('targets', fn ($q) => $q->where('target_type', 'cohort')->where('target_id', $cohort->id))
            ->with(['role.permissions', 'targets', 'user'])->find((int) $assignment);
        if (! $found) {
            throw new AccessRefused('This person does not hold a role for this cohort.', 'not_found', 404);
        }
        $this->staff->take($request->user(), $cohort, $found);

        return $this->ok('Role taken for this cohort.');
    }
}
