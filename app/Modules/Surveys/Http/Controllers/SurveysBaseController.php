<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Surveys\Models\Survey;
use Illuminate\Http\Request;

/**
 * Shared by the staff controllers: a survey is looked up inside the person's organization only (another
 * organization's survey is "not found"), then the permission is checked on the survey itself (its program, or the
 * person's own surveys for an "own" scope).
 */
abstract class SurveysBaseController extends AccessController
{
    protected function survey(Request $request, $id, string $permission): Survey
    {
        $organizationId = $this->organizationId($request);
        $survey = is_numeric($id) ? Survey::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $survey) {
            throw new AccessRefused('Survey not found.', 'not_found', 404);
        }
        // Templates are the organization's shared starting points: anyone who may see surveys may see and copy them
        $reach = $survey->is_template && in_array($permission, ['surveys.view', 'surveys.create'], true)
            ? AccessEngine::can($request->user(), $permission)
            : AccessEngine::can($request->user(), $permission, $survey);
        if (! $reach) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }

        return $survey;
    }

    /**
     * The surveys the person may see for a permission: every survey of the organization, the surveys of their programs,
     * their own; templates for anyone who holds the permission.
     */
    protected function visible(Request $request, string $permission)
    {
        $organizationId = $this->organizationId($request);
        $user = $request->user();
        $query = Survey::where('organization_id', $organizationId);
        $scope = AccessEngine::scopeOf($user, $permission);
        if ($scope['none']) {
            return $query->whereRaw('1 = 0');
        }
        if ($scope['all']) {
            return $query;
        }
        $programIds = AccessEngine::programIds($user, $permission) ?? [];

        return $query->where(function ($q) use ($programIds, $scope, $user) {
            $q->where('is_template', true)
                ->orWhereIn('program_id', $programIds ?: [0]);
            if ($scope['own']) {
                $q->orWhere('created_by', $user->id);
            }
        });
    }
}
