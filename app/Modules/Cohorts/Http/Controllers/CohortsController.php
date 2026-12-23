<?php

namespace App\Modules\Cohorts\Http\Controllers;

use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Support\CohortDirectory;
use Illuminate\Http\Request;

/**
 * Shared by the Cohort Management controllers: a cohort is looked up inside the person's organization (another
 * organization's cohort is "not found"), then the permission is checked on it. A cohort the person cannot even see is
 * "not found" too; one they see but may not change is "no permission".
 */
abstract class CohortsController extends AccessController
{
    protected function cohort(Request $request, $id, string $permission): Cohort
    {
        $cohort = CohortDirectory::find($this->organizationId($request), $id);
        $user = $request->user();
        if (! $cohort || ! AccessEngine::can($user, 'cohorts.view', $cohort)) {
            throw new AccessRefused('Cohort not found.', 'not_found', 404);
        }
        if ($permission !== 'cohorts.view' && ! AccessEngine::can($user, $permission, $cohort)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }

        return $cohort->load('program');
    }

    protected function memberOf(Cohort $cohort, $id): CohortMember
    {
        $member = is_numeric($id) ? CohortMember::where('cohort_id', $cohort->id)->with(['application', 'user'])->find((int) $id) : null;
        if (! $member) {
            throw new AccessRefused('Participant not found in this cohort.', 'not_found', 404);
        }

        return $member;
    }
}
