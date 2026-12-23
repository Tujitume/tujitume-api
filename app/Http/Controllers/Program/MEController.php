<?php

namespace App\Http\Controllers\Program;

use App\Support\Options;
use App\Http\Controllers\Controller;
use App\Http\Resources\Program\Monitoring\MECheckpointResource;
use App\Http\Resources\Program\Monitoring\MESubmissionResource;
use App\Http\Resources\ApiResponseResource;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Monitoring\MECheckpoint;
use App\Models\Programs\Monitoring\MESubmission;
use App\Models\Programs\Monitoring\MESubmissionFile;
use App\Models\Auth\User;
use App\Service\Misc\ErrorLogService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class MEController extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    // ─── CHECKPOINTS ────────────────────────────────────────────────────

    // GET /program/applications/{app}/me/checkpoints
    public function indexCheckpoints(ProgramApplication $app)
    {
        $userId = auth()->id();
        $isProgramOwner = \App\Service\Program\ProgramAccess::actsAsCreator($userId, $app->program);
        $isApplicant  = $app->user_id === $userId;
        $assignedCheckpointIds = MECheckpoint::where('app_id', $app->id)
            ->where('respondent', 'organization')
            ->where('assigned_to', $userId)
            ->whereNotNull('sent_at')
            ->pluck('id');
        $isAssignedMember = $assignedCheckpointIds->isNotEmpty();

        if (!$isProgramOwner && !$isApplicant && !$isAssignedMember) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $checkpoints = MECheckpoint::where('app_id', $app->id)
            ->when(!$isProgramOwner && !$isApplicant, fn ($query) => $query->whereIn('id', $assignedCheckpointIds))
            ->when(!$isProgramOwner && $isApplicant, fn ($query) => $query->where('respondent', 'applicant')->whereNotNull('sent_at'))
            ->with(['assignedTo:id,first_name,last_name', 'submission.files', 'submission.submitter:id,first_name,last_name,email', 'siteVisit.checkpoint', 'siteVisit.files', 'siteVisit.reviewerOrder'])
            ->orderBy('display_order')
            ->get();

        $business = $app->business()->select('id','location', 'lat', 'lng')->first();
        $businessLocation = $business ? [
            'id' => $business->id,
            'location' => $business->location,
            'lat' => $business->lat,
            'lng' => $business->lng,
        ] : null;

        return new ApiResponseResource(
            'Checkpoints fetched successfully',
            [
                'business_location' => $businessLocation,
                'checkpoints' => MECheckpointResource::collection($checkpoints),
            ],
            200
        );
    }

    // POST /program/applications/{app}/me/checkpoints
    public function storeCheckpoint(Request $request, ProgramApplication $app)
    {
        if (!\App\Service\Program\ProgramAccess::owns($app->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'checkpoint_name'          => 'required|string|max:255',
                'type'                     => ['required', Options::in('mne_types')],
                'respondent'               => ['sometimes', Options::in('checkpoint_respondents')],
                'due_date'                 => 'nullable|date',
                'requirement'              => 'nullable|string',
                'checkpoint_description'   => 'nullable|string|max:500',
                'require_site_visit'       => 'boolean',
                'meeting_required'         => 'boolean',
                'meeting_id'               => 'required_if:meeting_required,true|exists:meetings,id',
                'kpis_to_track'            => 'nullable|array',
                'evidence_required'        => 'nullable|array',
                'submission_fields'        => 'nullable|array',
                //'custom_submission_fields' => 'nullable|array',
                'display_order'            => 'nullable|integer',
                'should_notify_applicant'  => 'boolean|required_with:require_site_visit',
                'send' => 'sometimes|boolean',
            ]);

            $validated['app_id']   = $app->id;
            $validated['program_id'] = $app->program_id;
            $validated['respondent'] = $validated['respondent'] ?? (!empty($validated['require_site_visit']) ? 'site_visit_officer' : 'applicant');
            $send = $validated['send'] ?? true;
            unset($validated['send']);
            $validated['sent_at'] = $send ? now() : null;

            $checkpoint = MECheckpoint::create($validated);

            if ($send && $checkpoint->require_site_visit && $checkpoint->should_notify_applicant) {
                $this->programNotification->send('applicant.site_visit_planned', [$app->user], [
                    'program_id' => $app->program_id, 'program_title' => $app->program->program_title,
                    'app_id' => $app->id, 'checkpoint_name' => $checkpoint->checkpoint_name,
                ]);
            }
            if ($send && $checkpoint->respondent === 'applicant') {
                $this->programNotification->send('applicant.checkpoint_sent', [$app->user], [
                    'program_id' => $app->program_id, 'program_title' => $app->program->program_title,
                    'app_id' => $app->id, 'checkpoint_name' => $checkpoint->checkpoint_name,
                    'due_date' => $checkpoint->due_date?->toDateString(),
                ]);
            }

            DB::commit();

            return new ApiResponseResource('Checkpoint created successfully', new MECheckpointResource($checkpoint), 201);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json(['message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * The checkpoints the signed-in team member was asked to complete: sent to the organization and assigned to them.
     * This is their request list (the Pending requests drawer); the count of those still to do feeds the badge.
     * GET /programs/monitoring/assigned-checkpoints
     */
    public function assignedCheckpoints()
    {
        $checkpoints = MECheckpoint::where('respondent', 'organization')
            ->where('assigned_to', auth()->id())
            ->whereNotNull('sent_at')
            ->with(['application:id,startup_name,program_id', 'application.program:id,program_title'])
            ->orderByRaw('due_date IS NULL, due_date')
            ->orderByDesc('sent_at')
            ->get()
            ->map(fn (MECheckpoint $checkpoint) => [
                'id' => $checkpoint->id,
                'checkpoint_name' => $checkpoint->checkpoint_name,
                'type' => $checkpoint->type,
                'status' => $checkpoint->status,
                // Still waiting on this person: not handed in yet, or sent back for changes
                'needs_action' => in_array($checkpoint->status, ['pending', 'changes_requested'], true),
                'require_site_visit' => (bool) $checkpoint->require_site_visit,
                'due_date' => $checkpoint->due_date?->toDateString(),
                'sent_at' => $checkpoint->sent_at?->toISOString(),
                'app_id' => $checkpoint->app_id,
                'program_id' => $checkpoint->application?->program_id,
                'program_title' => $checkpoint->application?->program?->program_title,
                'startup_name' => $checkpoint->application?->startup_name,
            ]);

        return new ApiResponseResource('Assigned checkpoints fetched', ['checkpoints' => $checkpoints->values()], 200);
    }

    public function sendCheckpoint(Request $request, MECheckpoint $checkpoint)
    {
        $application = $checkpoint->application;
        if (!\App\Service\Program\ProgramAccess::owns($application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $program = $application->program;
        $organizationId = $program->organization_id ?? $program->owner?->organization_id;
        $ownerId = (int) $program->user_id;
        $validated = $request->validate([
            'assigned_to' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('organization_user_roles', 'user_id')->where(fn ($query) => $query
                    ->where('organization_id', $organizationId)
                    ->where('status', 'active')
                    ->where('user_id', '<>', $ownerId)),
            ],
        ]);
        if (array_key_exists('assigned_to', $validated) && $checkpoint->respondent !== 'organization') {
            return response()->json(['message' => 'Only organization checkpoints can be assigned to a team member.'], 422);
        }

        $wasSent = (bool) $checkpoint->sent_at;
        $previousAssigneeId = $checkpoint->assigned_to;
        if (array_key_exists('assigned_to', $validated)) {
            $checkpoint->assigned_to = $validated['assigned_to'];
        }
        if (!$wasSent) {
            $checkpoint->sent_at = now();
        }
        if ($checkpoint->isDirty()) {
            $checkpoint->save();
        }
        $checkpoint->load('assignedTo:id,first_name,last_name');

        if (!$wasSent) {
            $data = [
                'program_id' => $application->program_id,
                'program_title' => $application->program->program_title,
                'app_id' => $application->id,
                'checkpoint_name' => $checkpoint->checkpoint_name,
                'due_date' => $checkpoint->due_date?->toDateString(),
            ];
            if ($checkpoint->respondent === 'applicant') {
                $this->programNotification->send('applicant.checkpoint_sent', [$application->user], $data);
            }
            // Phase 10D (meetings module on): a visit with a time gets its meeting now, and the applicant's email says
            // when, and the link or the address (an online visit is always told: the applicant has to join it)
            $visitDetails = $this->siteVisitMeetingOnSend($checkpoint);
            if ($checkpoint->require_site_visit && ($checkpoint->should_notify_applicant || ($visitDetails['visit_type'] ?? null) === 'online')) {
                $this->programNotification->send('applicant.site_visit_planned', [$application->user], $data + $visitDetails);
            }
            // An officer assigned while the checkpoint was still set-up is told now, not before
            $visit = $checkpoint->siteVisit;
            $order = $visit ? \App\Models\ReviewerOrder::where('site_visit_id', $visit->id)->first() : null;
            if ($order && $order->acceptance_status === 'pending' && $order->reviewer) {
                $this->programNotification->send('reviewer.site_visit_assigned', [$order->reviewer], [
                    'program_id' => $order->program_id,
                    'program_title' => $application->program->program_title,
                    'order_id' => $order->id,
                    'site_visit_id' => $visit->id,
                    'checkpoint_name' => $checkpoint->checkpoint_name,
                    'fee' => $order->fee_amount,
                    'currency' => $order->currency,
                ]);
            }
        }
        if ($checkpoint->respondent === 'organization'
            && $checkpoint->assigned_to
            && (int) $checkpoint->assigned_to !== (int) $previousAssigneeId) {
            $this->programNotification->send('organization.checkpoint_assigned', [User::find($checkpoint->assigned_to)], [
                'program_id' => $program->id,
                'program_title' => $program->program_title,
                'app_id' => $application->id,
                'checkpoint_name' => $checkpoint->checkpoint_name,
                'due_date' => $checkpoint->due_date?->toDateString(),
            ]);
        }

        return new ApiResponseResource('Checkpoint sent', new MECheckpointResource($checkpoint->fresh()->load('assignedTo:id,first_name,last_name')), 200);
    }

    public function deleteSubmissionFile(MESubmissionFile $file)
    {
        $checkpoint = $file->submission->checkpoint;
        $application = $checkpoint->application;
        $userId = (int) auth()->id();
        $isApplicant = $checkpoint->respondent === 'applicant' && (int) $application->user_id === $userId;
        $isOrganizationSubmitter = $checkpoint->respondent === 'organization'
            && (\App\Service\Program\ProgramAccess::actsAsCreator($userId, $application->program) || (int) $checkpoint->assigned_to === $userId);

        if (!$isApplicant && !$isOrganizationSubmitter) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        if ($file->submission->status !== 'changes_requested') {
            return response()->json(['error' => 'Files can only be removed while changes are requested'], 422);
        }
        try { Storage::disk('s3')->delete($file->file_path); } catch (\Throwable $e) { /* database removal still proceeds */ }
        $id = $file->id;
        $file->delete();
        return new ApiResponseResource('File removed', ['file_id' => $id], 200);
    }

    // PATCH /program/me/checkpoints/{checkpoint}
    public function updateCheckpoint(Request $request, MECheckpoint $checkpoint)
    {
        if (!\App\Service\Program\ProgramAccess::owns($checkpoint->application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'checkpoint_name'          => 'sometimes|string|max:255',
                'type'                     => ['sometimes', Options::in('mne_types')],
                'respondent'               => ['sometimes', Options::in('checkpoint_respondents')],
                'due_date'                 => 'nullable|date',
                'requirement'              => 'nullable|string',
                'checkpoint_description'  => 'sometimes|nullable|string|max:500',
                'require_site_visit'       => 'sometimes|boolean',
                'kpis_to_track'            => 'nullable|array',
                'evidence_required'        => 'nullable|array',
                'submission_fields'        => 'nullable|array',
                'custom_submission_fields' => 'nullable|array',
                'display_order'            => 'nullable|integer',
            ]);

            $checkpoint->update($validated);
            $visit = $checkpoint->siteVisit;
            $order = $visit?->reviewerOrder;
            if ($visit && !in_array($order?->work_status, ['delivered', 'approved'], true)) {
                $business = $checkpoint->application->business;
                // A visit sent back for changes already holds the officer's answers: keep them on the fields that stay
                $visit->update([
                    'kpi_targets' => $this->keepAnswers($checkpoint->kpis_to_track, $visit->kpi_targets, 'actual'),
                    'data_collection_fields' => $this->keepAnswers(array_merge($checkpoint->submission_fields ?? [], $checkpoint->evidence_required ?? []), $visit->data_collection_fields, 'value'),
                    'objective' => $checkpoint->requirement,
                    'location' => $visit->location ?: $business?->location,
                    'gps_lat' => $visit->gps_lat ?? $business?->lat,
                    'gps_lng' => $visit->gps_lng ?? $business?->lng,
                ]);
            }
            DB::commit();

            return new ApiResponseResource('Checkpoint updated successfully', new MECheckpointResource($checkpoint), 200);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json(['message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * The checkpoint's fresh copy of a visit's fields or KPIs, with the officer's earlier answer ($answerKey) carried
     * over to each item that is still there (matched by its label, or its KPI name).
     */
    private function keepAnswers(?array $items, ?array $previous, string $answerKey): ?array
    {
        if ($items === null || empty($previous)) return $items;
        $name = fn ($item) => is_array($item) ? mb_strtolower(trim((string) ($item['label'] ?? $item['kpi'] ?? $item['name'] ?? ''))) : '';
        $answers = [];
        foreach ($previous as $item) {
            if ($name($item) !== '' && is_array($item) && array_key_exists($answerKey, $item) && $item[$answerKey] !== null && $item[$answerKey] !== '') {
                $answers[$name($item)] = $item[$answerKey];
            }
        }
        if (!$answers) return $items;

        return array_map(fn ($item) => is_array($item) && array_key_exists($name($item), $answers) && !array_key_exists($answerKey, $item)
            ? $item + [$answerKey => $answers[$name($item)]]
            : $item, $items);
    }

    // DELETE /program/me/checkpoints/{checkpoint}
    public function deleteCheckpoint(MECheckpoint $checkpoint)
    {
        if (!\App\Service\Program\ProgramAccess::owns($checkpoint->application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $checkpointId = $checkpoint->id;
        // Phase 10D: the meeting of the checkpoint's site visit goes with it
        $visit = $checkpoint->siteVisit;
        if ($visit && \App\Service\Program\SiteVisitMeetings::on($visit)) {
            try {
                app(\App\Service\Program\SiteVisitMeetings::class)->cancelMeeting($visit, auth()->user(), 'The checkpoint was deleted.');
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['site_visit_id' => $visit->id]);
            }
        }
        $checkpoint->delete();

        return new ApiResponseResource('Checkpoint deleted successfully', ['checkpoint_id' => $checkpointId], 200);
    }

    /**
     * Phase 10D: when the checkpoint is sent and the meetings module is on, its site visit (with a time) gets its
     * meeting and the applicant's email gets the visit's details. Never fails the send; off or no visit: [].
     */
    private function siteVisitMeetingOnSend(MECheckpoint $checkpoint): array
    {
        $visit = $checkpoint->siteVisit;
        if (! $visit || ! \App\Service\Program\SiteVisitMeetings::on($visit)) {
            return [];
        }
        $meetings = app(\App\Service\Program\SiteVisitMeetings::class);
        try {
            $meetings->sync($visit->fresh(), auth()->user());
        } catch (\App\Modules\Meetings\Exceptions\MeetingException $e) {
            // A clash or a time already gone: the visit is still sent, without a meeting; the owner can move it
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['site_visit_id' => $visit->id]);
        }
        $visit = $visit->fresh();

        return $meetings->wantsMeeting($visit) ? $meetings->details($visit) : [];
    }

    // ─── SUBMISSIONS ─────────────────────────────────────────────────────

    // POST /program/me/checkpoints/{checkpoint}/submit
    public function submit(Request $request, MECheckpoint $checkpoint)
    {
        $userId = auth()->id();

        $application = $checkpoint->application;
        $isApplicantSubmission = $checkpoint->respondent === 'applicant'
            && (int) $application->user_id === (int) $userId;
        $isOrganizationSubmission = $checkpoint->respondent === 'organization'
            && (\App\Service\Program\ProgramAccess::actsAsCreator((int) $userId, $application->program)
                || (int) $checkpoint->assigned_to === (int) $userId);

        if (!$isApplicantSubmission && !$isOrganizationSubmission) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if (!$checkpoint->sent_at) {
            return response()->json(['error' => 'This checkpoint has not been sent yet'], 422);
        }

        if ($checkpoint->status === 'verified') {
            return response()->json(['error' => 'Checkpoint already verified'], 422);
        }

        DB::beginTransaction();
        $replacedPaths = [];
        try {
            $validated = $request->validate([
                'written_report'            => 'nullable|string',
                'kpi_actual_values'         => 'nullable|array',
                'beneficiary_list'          => 'nullable|array',
                'custom_field_values'       => 'nullable|array',
                'files'                     => 'nullable|array',
                'files.*.file'              => 'required_with:files|file|max:20480',
                // photo and video are separate now; photo_video stays accepted for older clients
                'files.*.file_type'         => 'required_with:files|in:' . implode(',', MESubmissionFile::FILE_TYPES),
                'files.*.original_filename' => 'nullable|string',
                // Resubmitting after changes were requested: the new file takes the place of this earlier one
                'files.*.replace_file_id'   => 'nullable|integer',
            ]);

            // Only files of this checkpoint's own submission can be replaced, and only while changes are requested
            $previous = MESubmission::where('checkpoint_id', $checkpoint->id)->where('app_id', $checkpoint->app_id)->first();
            $replaceIds = collect($request->input('files', []))
                ->filter(fn ($fileData, $index) => is_array($fileData) && !empty($fileData['replace_file_id']) && $request->file("files.{$index}.file"))
                ->map(fn ($fileData) => (int) $fileData['replace_file_id'])
                ->unique()
                ->values();
            if ($replaceIds->isNotEmpty()) {
                if (!$previous || $previous->status !== 'changes_requested') {
                    throw ValidationException::withMessages(['files' => ['Files can only be replaced while changes are requested']]);
                }
                $owned = MESubmissionFile::where('submission_id', $previous->id)->whereIn('id', $replaceIds)->pluck('id');
                if ($owned->count() !== $replaceIds->count()) {
                    throw ValidationException::withMessages(['files' => ['A file to replace does not belong to this submission']]);
                }
            }

            // Create or update submission
            $submission = MESubmission::updateOrCreate(
                [
                    'checkpoint_id' => $checkpoint->id,
                    'app_id'        => $checkpoint->app_id,
                ],
                [
                    'submitted_by'        => $userId,
                    'written_report'      => $validated['written_report'] ?? null,
                    'kpi_actual_values'   => $validated['kpi_actual_values'] ?? null,
                    'beneficiary_list'    => $validated['beneficiary_list'] ?? null,
                    'custom_field_values' => $validated['custom_field_values'] ?? null,
                    'status'              => 'submitted',
                    'submitted_at'        => now(),
                ]
            );

            // Handle file uploads
            if ($request->has('files')) {
                $files = collect($request->input('files'))
                    ->map(function ($fileData, $index) use ($request, $submission, $checkpoint) {
                        $file = $request->file("files.{$index}.file");
                        if (!$file) return null;

                        $filePath = $this->fileUpload->saveFile($file, "files/program/me/{$checkpoint->id}");

                        return [
                            'submission_id'     => $submission->id,
                            'file_type'         => $fileData['file_type'],
                            'file_path'         => $filePath,
                            'original_filename' => $fileData['original_filename'] ?? $fileData['file_type'] ?? $file->getClientOriginalName(),
                            'file_size'         => $file->getSize(),
                            'mime_type'         => $file->getMimeType(),
                            'created_at'        => now(),
                            'updated_at'        => now(),
                        ];
                    })
                    ->filter()
                    ->values()
                    ->toArray();

                if (!empty($files)) {
                    MESubmissionFile::insert($files);
                }
            }

            // The replaced files go once their new ones are stored (the storage copies after the commit)
            if ($replaceIds->isNotEmpty()) {
                $replaced = MESubmissionFile::where('submission_id', $submission->id)->whereIn('id', $replaceIds)->get();
                $replacedPaths = $replaced->pluck('file_path')->filter()->all();
                MESubmissionFile::whereIn('id', $replaced->pluck('id'))->delete();
            }

            // Update checkpoint status
            $checkpoint->update(['status' => 'submitted']);

            DB::commit();

            foreach ($replacedPaths as $path) {
                try { Storage::disk('s3')->delete($path); } catch (\Throwable $e) { /* the database row is already gone */ }
            }

            // The program owner is the one who verifies it, so they hear when the work is handed in
            $program = $application->program;
            $this->programNotification->send('checkpoint.submitted', \App\Service\Program\ProgramTeam::members($program)->all(), [
                'program_id' => $program->id,
                'program_title' => $program->program_title,
                'app_id' => $application->id,
                'checkpoint_name' => $checkpoint->checkpoint_name,
            ]);

            return new ApiResponseResource(
                'Submission created successfully',
                new MESubmissionResource($submission->fresh()->load('files')),
                201
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json(['message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // ─── REVIEW ──────────────────────────────────────────────────────────

    /** Tell whoever handed the checkpoint in (the applicant, or the team member it was assigned to) how it was answered */
    private function notifySubmitter(string $event, MESubmission $submission): void
    {
        $submitter = User::find($submission->submitted_by);
        $checkpoint = $submission->checkpoint;
        $program = $checkpoint->application->program;
        if (!$submitter) return;
        $this->programNotification->send($event, [$submitter], [
            'program_id' => $program->id,
            'program_title' => $program->program_title,
            'app_id' => $checkpoint->app_id,
            'checkpoint_name' => $checkpoint->checkpoint_name,
            'reviewer_note' => $submission->reviewer_note,
        ]);
    }

    // POST /program/me/submissions/{submission}/verify
    public function verify(Request $request, MESubmission $submission)
    {
        if (!\App\Service\Program\ProgramAccess::owns($submission->checkpoint->application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'reviewer_note' => 'nullable|string',
            ]);

            $submission->update([
                'status'        => 'verified',
                'reviewer_note' => $validated['reviewer_note'] ?? null,
                'flagged_items' => null,
                'reviewed_by'   => auth()->id(),
                'reviewed_at'   => now(),
            ]);

            $submission->checkpoint->update(['status' => 'verified']);
            // The last verified checkpoint completes a funded application whose milestones are all finished
            \App\Service\Program\ApplicationCompletion::refresh(\App\Models\Programs\ProgramApplication::find($submission->checkpoint->app_id));

            DB::commit();

            $this->notifySubmitter('checkpoint.verified', $submission);

            return new ApiResponseResource('Submission verified successfully', new MESubmissionResource($submission->fresh()->load('files')), 200);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // POST /program/me/submissions/{submission}/request-changes
    public function requestChanges(Request $request, MESubmission $submission)
    {
        if (!\App\Service\Program\ProgramAccess::owns($submission->checkpoint->application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'reviewer_note' => 'required|string',
                'flagged_items' => 'nullable|array|max:100',
                'flagged_items.*.field_id' => 'required|string|max:100',
                'flagged_items.*.label' => 'required|string|max:500',
                'flagged_items.*.note' => 'required|string|max:240',
            ]);

            $submission->update([
                'status'        => 'changes_requested',
                'reviewer_note' => $validated['reviewer_note'],
                'flagged_items' => $validated['flagged_items'] ?? null,
                'reviewed_by'   => auth()->id(),
                'reviewed_at'   => now(),
            ]);

            $submission->checkpoint->update(['status' => 'changes_requested']);

            DB::commit();

            $this->notifySubmitter('checkpoint.changes_requested', $submission);

            return new ApiResponseResource('Changes requested successfully', new MESubmissionResource($submission->fresh()->load('files')), 200);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json(['message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // DELETE /program/monitoring/checkpoints/{checkpoint}/submissions
    public function deleteSubmissions(MECheckpoint $checkpoint)
    {
        if (!\App\Service\Program\ProgramAccess::owns($checkpoint->application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();
        try {
            // Get submissions for this checkpoint
            $submissions = MESubmission::where('checkpoint_id', $checkpoint->id)->get();
            $submissionIds = $submissions->pluck('id')->toArray();

            if (!empty($submissionIds)) {
                // Delete associated files from storage and DB
                $files = MESubmissionFile::whereIn('submission_id', $submissionIds)->get();
                foreach ($files as $file) {
                    if ($file->file_path) {
                        try {
                            Storage::disk('s3')->delete($file->file_path);
                        } catch (\Exception $e) {
                            // continue even if delete fails for a path; we'll still remove DB records
                        }
                    }
                }

                MESubmissionFile::whereIn('submission_id', $submissionIds)->delete();
                MESubmission::whereIn('id', $submissionIds)->delete();
            }

            // Reset checkpoint status to pending
            $checkpoint->update(['status' => 'pending']);

            DB::commit();

            return new ApiResponseResource('Submissions deleted successfully', ['checkpoint_id' => $checkpoint->id], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }


}
