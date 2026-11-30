<?php

namespace App\Modules\Commercial\Http\Middleware;

use App\Http\Resources\ApiResponseResource;
use App\Modules\Commercial\Support\StaffAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** commercial.staff:<permission> — platform staff (admin guard) holding the commercial permission. */
class EnsureStaffPermission
{
    public function handle(Request $request, Closure $next, string $permission = 'manage')
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin) return ApiResponseResource::error('Sign in to the admin panel.', ['code' => 'unauthenticated'], 401);
        foreach (explode('|', $permission) as $p) {
            if (StaffAccess::has((int) $admin->getKey(), $p)) return $next($request);
        }

        return ApiResponseResource::error('You need the commercial "'.$permission.'" permission.', ['code' => 'forbidden'], 403);
    }
}
