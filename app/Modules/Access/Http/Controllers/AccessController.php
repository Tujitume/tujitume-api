<?php

namespace App\Modules\Access\Http\Controllers;

use App\Http\Resources\ApiResponseResource;
use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Shared by the access engine's controllers. The routes run behind access.enabled (the engine is on for the person's
 * organization) and access.gate (the route's permission). Each action checks its permission again here, and every
 * record is looked up inside the person's own organization: another organization's record is "not found".
 */
abstract class AccessController extends Controller
{
    protected function organizationId(Request $request): int
    {
        $id = Features::organizationOf($request->user());
        if (! $id) {
            throw new AccessRefused('Not found.', 'not_found', 404);
        }

        return $id;
    }

    protected function need(Request $request, string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            if (AccessEngine::can($request->user(), $permission)) {
                return;
            }
        }
        throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permissions[0]]);
    }

    /** A team member of this organization (any membership status), or 404 */
    protected function member(int $organizationId, $userId): User
    {
        $id = is_numeric($userId) ? (int) $userId : 0;
        $user = $id ? User::find($id) : null;
        $owner = $user && (int) \App\Models\Organizations\Organization::whereKey($organizationId)->value('owner_user_id') === $id;
        $membership = $user && OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $id)->exists();
        if (! $user || (! $membership && ! $owner)) {
            throw new AccessRefused('Team member not found in your organization.', 'not_found', 404);
        }

        return $user;
    }

    protected function ok(string $message, $data = null, int $status = 200): JsonResponse
    {
        return ApiResponseResource::success($message, $data, $status);
    }

    protected static function personName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
