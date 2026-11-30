<?php

namespace App\Modules\Commercial\Http\Middleware;

use App\Http\Resources\ApiResponseResource;
use App\Modules\Commercial\Support\OrgAccess;
use Closure;
use Illuminate\Http\Request;

/** commercial.org — an organization user with an active membership; the org id is resolved from the session user only (tenant isolation). */
class EnsureOrganizationMember
{
    public function handle(Request $request, Closure $next, ?string $admin = null)
    {
        $user = $request->user();
        $orgId = OrgAccess::organizationId($user);
        if (! $orgId) return ApiResponseResource::error('Billing is available to organization members.', ['code' => 'forbidden'], 403);
        if ($admin === 'admin' && ! OrgAccess::isAccountAdmin($user)) {
            return ApiResponseResource::error('Only your organization\'s account administrator can do this.', ['code' => 'not_account_admin'], 403);
        }
        $request->attributes->set('commercial_organization_id', $orgId);

        return $next($request);
    }
}
