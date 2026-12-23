<?php

namespace App\Http\Controllers\Program;

use App\Http\Resources\ApiResponseResource;
use App\Http\Resources\Program\Monitoring\MESiteVisitResource;
use App\Models\Auth\User;
use App\Models\Programs\Monitoring\MESiteVisit;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Meetings\Exceptions\MeetingException;
use App\Service\Misc\ErrorLogService;
use App\Service\Program\ProgramAccess;
use App\Service\Program\SiteVisitMeetings;
use App\Service\Program\SiteVisitNotices;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Online site visits (program expansion, Phase 10D), behind the meetings module of the program's organization:
 *   PATCH monitoring/site-visits/{visit}/schedule      the program team moves a visit (date, time, length, type, link)
 *   POST  monitoring/site-visits/{visit}/cancel        the program team cancels a visit
 *   PATCH monitoring/site-visits/{visit}/meeting-link  the officer sets or changes the link of an online visit
 * Each keeps the visit's meeting in step (moved, cancelled, link added), is audited and tells the people concerned.
 * A visit can be moved or cancelled until the officer hands in the report (also after they accepted it); changing the
 * officer stays the assign route's job, which is closed once the officer accepts.
 */
class SiteVisitMeetingController
{
    public function __construct(private SiteVisitMeetings $meetings, private SiteVisitNotices $notices)
    {
    }

    public function reschedule(Request $request, MESiteVisit $visit): JsonResponse
    {
        [$program, $refused] = $this->programTeamOnly($request, $visit);
        if ($refused) {
            return $refused;
        }
        if (! SiteVisitMeetings::changeable($visit)) {
            return $this->refuse('This visit can no longer be moved: the report was handed in, or the visit was cancelled or declined.', 'not_changeable');
        }

        $validated = $request->validate(array_merge(SiteVisitMeetings::rules(), [
            'start_date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
        ]));
        $user = $request->user();
        $before = $this->snapshot($visit);

        DB::beginTransaction();
        try {
            $visit->fill(['start_date' => Carbon::parse($validated['start_date'])->toDateString()]
                + SiteVisitMeetings::fields($validated, $user, $visit))->save();
            $visit->reviewerOrder?->update(['deadline' => Carbon::parse($validated['start_date'])->toDateString()]);
            $change = $this->meetings->sync($visit->fresh(), $user);
            DB::commit();
        } catch (MeetingException $e) {
            DB::rollBack();

            return ApiResponseResource::error($e->getMessage(), ['code' => $e->reason()], $e->status);
        } catch (\Throwable $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['site_visit_id' => $visit->id]);

            return ApiResponseResource::error('Something went wrong, please try again later.', null, 500);
        }

        $visit->refresh();
        $after = $this->snapshot($visit);
        $changes = $this->diff($before, $after);
        if ($changes) {
            $this->audit($program, $user, 'site_visit_rescheduled', $visit, $changes);
            $this->notices->afterSync($visit, $change, true);
        }

        return ApiResponseResource::success('Site visit moved.', $this->resource($visit, $request));
    }

    public function cancel(Request $request, MESiteVisit $visit): JsonResponse
    {
        [$program, $refused] = $this->programTeamOnly($request, $visit);
        if ($refused) {
            return $refused;
        }
        if (! SiteVisitMeetings::changeable($visit)) {
            return $this->refuse('This visit can no longer be cancelled: the report was handed in, or the visit was already cancelled or declined.', 'not_changeable');
        }
        $validated = $request->validate(['reason' => 'nullable|string|max:500']);
        $user = $request->user();
        $reason = isset($validated['reason']) ? trim((string) $validated['reason']) : '';
        $before = ['status' => $visit->status, 'work_status' => $visit->reviewerOrder?->work_status];

        DB::beginTransaction();
        try {
            $hadMeeting = SiteVisitMeetings::live($this->meetings->meetingOf($visit));
            $visit->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $user->id,
                'cancel_reason' => $reason !== '' ? $reason : null,
            ]);
            // The officer's assignment ends with it (nothing was handed in or paid yet)
            $visit->reviewerOrder?->update(['work_status' => 'rejected', 'rejection_reason' => $reason !== '' ? $reason : 'The program cancelled the site visit.']);
            $this->meetings->cancelMeeting($visit, $user, $reason !== '' ? $reason : 'The site visit was cancelled.');
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['site_visit_id' => $visit->id]);

            return ApiResponseResource::error('Something went wrong, please try again later.', null, 500);
        }

        $visit->refresh();
        $this->audit($program, $user, 'site_visit_cancelled', $visit, [
            'status' => ['old' => $before['status'], 'new' => 'cancelled'],
            'work_status' => ['old' => $before['work_status'], 'new' => $visit->reviewerOrder?->work_status],
        ] + ($reason !== '' ? ['reason' => ['old' => null, 'new' => $reason]] : []));
        $this->notices->cancelled($visit, $reason, $hadMeeting);

        return ApiResponseResource::success('Site visit cancelled.', $this->resource($visit, $request));
    }

    public function setLink(Request $request, MESiteVisit $visit): JsonResponse
    {
        $program = $visit->checkpoint?->application?->program;
        $user = $request->user();
        if (! $program || ! SiteVisitMeetings::onForProgram($program)) {
            return $this->notFound();
        }
        if ((int) $visit->reviewer_id !== (int) $user->id) {
            return (new ProgramAccess())->ownsProgram($user, $program)
                ? ApiResponseResource::error('Only the visit officer sets the meeting link.', ['code' => 'not_allowed'], 403)
                : $this->notFound();
        }
        if (! $visit->checkpoint->sent_at) {
            return $this->refuse('This site visit has not been sent yet. You will be told when the program owner sends it.', 'not_sent');
        }
        if (! SiteVisitMeetings::linkSettable($visit)) {
            return $this->refuse('Only an online visit that is still to happen takes a meeting link.', 'link_not_allowed');
        }
        $validated = $request->validate(['meeting_link' => 'required|url|max:500']);
        $old = $visit->meeting_link;
        if ($old === $validated['meeting_link']) {
            return ApiResponseResource::success('Meeting link saved.', $this->resource($visit, $request));
        }

        DB::beginTransaction();
        try {
            $visit->update(['meeting_link' => $validated['meeting_link']]);
            $change = $this->meetings->sync($visit->fresh(), $user);
            DB::commit();
        } catch (MeetingException $e) {
            DB::rollBack();

            return ApiResponseResource::error($e->getMessage(), ['code' => $e->reason()], $e->status);
        } catch (\Throwable $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['site_visit_id' => $visit->id]);

            return ApiResponseResource::error('Something went wrong, please try again later.', null, 500);
        }

        $visit->refresh();
        // The link's site only: a meeting link can carry its passcode
        $this->audit($program, $user, 'site_visit_link_set', $visit, [
            'meeting_link' => ['old' => $this->hostOf($old), 'new' => $this->hostOf($visit->meeting_link)],
        ]);
        $this->notices->afterSync($visit, $change, false);

        return ApiResponseResource::success('Meeting link saved.', $this->resource($visit, $request));
    }

    /**
     * The program's team with `monitoring.assign` on the program (the people who set visits). The module off, or a
     * visit of another organization: 404.
     *
     * @return array{0: ?Program, 1: ?JsonResponse}
     */
    private function programTeamOnly(Request $request, MESiteVisit $visit): array
    {
        $program = $visit->checkpoint?->application?->program;
        $user = $request->user();
        if (! $program || ! SiteVisitMeetings::onForProgram($program) || ! AccessEngine::sameOrganization($user, $program)) {
            return [null, $this->notFound()];
        }
        if (! ProgramAccess::owns($program) || ! AccessEngine::can($user, 'monitoring.assign', $program)) {
            return [null, ApiResponseResource::error("Your role doesn't allow this action.", ['code' => 'forbidden'], 403)];
        }

        return [$program, null];
    }

    private function snapshot(MESiteVisit $visit): array
    {
        return [
            'start_date' => $visit->start_date ? Carbon::parse($visit->start_date)->toDateString() : null,
            'start_time' => $visit->start_time,
            'timezone' => $visit->timezone,
            'duration_minutes' => $visit->duration_minutes ? (int) $visit->duration_minutes : null,
            'visit_type' => $visit->visit_type,
            'meeting_link' => $this->hostOf($visit->meeting_link),
        ];
    }

    private function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $changes[$key] = ['old' => $before[$key] ?? null, 'new' => $value];
            }
        }

        return $changes;
    }

    private function audit(Program $program, User $user, string $action, MESiteVisit $visit, array $changes): void
    {
        $organizationId = $program->organizationId();
        if (! $organizationId) {
            return;
        }
        $label = 'Site visit: '.($visit->checkpoint?->checkpoint_name ?: 'Checkpoint '.$visit->checkpoint_id);
        AccessAudit::log($organizationId, $user, $action, 'site_visit', (int) $visit->id, $label, $changes);
    }

    private function hostOf(?string $link): ?string
    {
        if (! $link) {
            return null;
        }
        $host = parse_url($link, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'link';
    }

    private function resource(MESiteVisit $visit, Request $request): array
    {
        return (new MESiteVisitResource($visit->load(['checkpoint', 'files', 'reviewerOrder'])))->resolve($request);
    }

    private function refuse(string $message, string $code): JsonResponse
    {
        return ApiResponseResource::error($message, ['code' => $code], 422);
    }

    private function notFound(): JsonResponse
    {
        return ApiResponseResource::error('Site visit not found.', ['code' => 'not_found'], 404);
    }
}
