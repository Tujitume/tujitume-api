<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Support\CalendarAccess;
use App\Support\ProgramSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * Shared by the calendar's staff controllers (program.module:calendar + access.gate). Each action checks its permission
 * again on the record; a session of another organization is "not found".
 */
abstract class CalendarController extends AccessController
{
    /** The session inside the person's organization, with the permission reaching it, or 404 / 403 */
    protected function session(Request $request, $id, string $permission): CalendarSession
    {
        $session = CalendarAccess::find($this->organizationId($request), $id);
        CalendarAccess::need($request->user(), $permission, $session);

        return $session;
    }

    /**
     * The date range of a calendar query: ?from=YYYY-MM-DD&to=YYYY-MM-DD, whole days in the reader's zone (default:
     * today and the next 30 days; at most 400 days).
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    protected function range(Request $request, int $defaultDays = 30): array
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $zone = ProgramSchedule::forUser($request->user());
        $from = $request->query('from') ? Carbon::createFromFormat('Y-m-d', (string) $request->query('from'), $zone)->startOfDay() : now($zone)->startOfDay();
        $to = $request->query('to') ? Carbon::createFromFormat('Y-m-d', (string) $request->query('to'), $zone)->endOfDay() : $from->copy()->addDays($defaultDays)->endOfDay();
        if ($from->diffInDays($to) > 400) {
            throw new AccessRefused('Choose at most 400 days.', 'invalid', 422, ['errors' => ['to' => ['Choose at most 400 days.']]]);
        }

        return [$from->copy()->utc(), $to->copy()->utc()];
    }
}
