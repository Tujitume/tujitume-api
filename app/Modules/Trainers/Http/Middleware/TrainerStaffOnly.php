<?php

namespace App\Modules\Trainers\Http\Middleware;

use App\Modules\Access\AccessRefused;
use App\Modules\Trainers\Support\TrainerStaff;
use Closure;
use Illuminate\Http\Request;

/** The trainers module's staff routes: a person whose only role is Business Coach is refused (TrainerStaff, Q-16) */
class TrainerStaffOnly
{
    public function handle(Request $request, Closure $next)
    {
        try {
            TrainerStaff::assert($request->user());
        } catch (AccessRefused $refused) {
            return $refused->render(); // the common error envelope, as the controllers answer
        }

        return $next($request);
    }
}
