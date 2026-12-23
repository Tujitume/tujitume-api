<?php

namespace App\Http\Controllers\Program;

use App\Support\Options;
use App\Http\Controllers\Controller;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\MilestonePreAgreement;
use App\Models\Programs\MilestoneSupplier;
use App\Models\Programs\MilestoneVerification;
use App\Models\Programs\SupplierDirectory;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\ProgramNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProgramMilestoneController extends Controller
{

    public function __construct(ProgramNotificationService $programNotification)
    {
        parent::__construct();
        $this->programNotification = $programNotification;
    }

    /**
     * Display a listing of the resource.
     */
    public function index($applicationId)
    {
        try {
            $milestones = ProgramMilestone::with(['budgetItems', 'application', 'suppliers', 'disbursements'])
                ->where('app_id', $applicationId)->orderBy('sequence_order')->get();
            return response()->json(['milestones' => $milestones]);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token']),]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request, ProgramApplication $application)
    {
        // Authorization: only the applicant can create milestones
        if ( $application->user_id !== Auth::id() ) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $uploadedFiles = [];

        DB::beginTransaction();

        try{
            $validated = $request->validate([
                // Required fields
                'title' => 'required|string|max:500',
                'amount' => 'required|numeric|min:0',
                'purpose_type' => ['required', Options::in('purpose_types')],
                'expected_outcomes' => 'required|string',

                // Optional fields
                'description' => 'nullable|string|max:1000',
                'document' =>    'nullable|file|mimes:pdf,doc,docx,xls,xlsx|max:2048', // max 5MB
                'sequence_order' => 'nullable|integer|min:1',
                'duration_days ' => 'nullable|integer|min:1',
            ]);

            // Auto-set fields
            $validated['app_id'] = $application->id;
            $validated['status'] = 'pending';
            $validated['fund_release_status'] = 'locked';
            $validated['estimated_completion_date'] = now()->addDays($validated['duration_days'] ?? 14);

            // Auto-calculate sequence_order if not provided
            if (!isset($validated['sequence_order'])) {
                $lastMilestone = ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)
                    ->orderBy('sequence_order', 'desc')
                    ->first();
                $validated['sequence_order'] = $lastMilestone ? $lastMilestone->sequence_order + 1 : 1;
            }

            // Validate total doesn't exceed awarded amount
            $totalMilestones = ProgramMilestone::where('app_id', $application->id)->sum('amount');
            $newTotal = $totalMilestones + $validated['amount'];

            if ($newTotal > $application->total_amount_requested) {
                return response()->json([
                    'error' => 'Total milestone amounts cannot exceed awarded amount of ' . $application->total_amount_requested
                ], 422);
            }

            $milestone = ProgramMilestone::create($validated);

            DB::commit();

            return response()->json([
                'message' => 'Milestone created successfully',
                'data' => $milestone,
            ], 200);
        }
        catch (ValidationException $e) {
            return response()->json(['message' => 'Validation failed.', 'errors'  => $e->errors()], 422);
        }
        catch (\Exception $e) {
            DB::rollBack();

            foreach ($uploadedFiles as $file) {
                if ($file && file_exists($file)) {
                    unlink($file);
                }
            }
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token']),]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }


    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function award(Request $request, ProgramApplication $application)
    {
        $user_id = Auth::id();
        if (! \App\Service\Program\ProgramAccess::actsAsProgramOwner($user_id, $application)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Check application is approved
        if ($application->status !== 'approved') {
            return response()->json([
                'error' => 'Only approved applications can be awarded. Current status: ' . $application->status
            ], 422);
        }

        try{
            $milestonesCount = $application->program_milestones()->count();
            if ($milestonesCount === 0) {
                return response()->json(['error' => 'Cannot award program. Business owner must define milestones first.'], 422);
            }

            $totalMilestones = $application->program_milestones()->sum('amount');
            $awardedAmount = $totalMilestones;

            // Check program wallet has sufficient funds
            $program = $application->program;
            $wallet = $program->wallet;

            if ($wallet && $wallet->status === 'active' && $wallet->balance >= $awardedAmount) {
                // Reserve funds in wallet
                $wallet->total_reserved += $awardedAmount;
                $wallet->balance -= $awardedAmount;
                $wallet->save();
            }

            // Update application
            $application->awarded_amount = $awardedAmount;
            $application->status = 'awarded';
            $application->save();

            return response()->json([
                'message' => 'Program awarded successfully. Business owner can now begin Milestone 1.',
                'data' => $application,
            ]);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token']),]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }


    # Creates/Update milestone with is_template=true, created_by_role='program_owner'
    public function storeTemplate(Request $request, $applicationId)
    {
        $userId = auth()->id();

        // Phase 10C: a mentorship milestone (or an unknown kind) is made by the mentorship module; a funding one as today
        $kind = $request->input('milestone_type');
        if ($kind !== null && $kind !== '' && $kind !== ProgramMilestone::TYPE_FUNDING) {
            return $this->storeMentorshipTemplate($request, $applicationId, (string) $kind);
        }

        DB::beginTransaction();
        try {
            $application = ProgramApplication::findOrFail($applicationId);

            // Authorization: Only program owner can create templates
            if (!\App\Service\Program\ProgramAccess::owns($application->program)) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            // Validate application is in correct state
            if ($application->status !== 'awarded') {
                return response()->json(['error' => 'Application must be awarded'], 400);
            }

            $validated = $request->validate([
                'title' => 'required|string|max:255',
                'description' => 'required|string',
                'amount' => 'required|numeric|min:0',
                'expected_outcomes' => 'nullable|string',
                'purpose_type' => ['nullable', Options::in('purpose_types')],
                'document' => 'nullable|file|mimes:pdf,doc,docx,ppt,pptx',
                'sequence_order' => 'nullable|integer|min:1',
                'start_date' => 'nullable|date',
                'target_completion_date' => 'nullable|date',
                'mprv_required' => 'nullable|boolean',
                'mid_milestone_required' => 'nullable|boolean',
                'final_approval_required' => 'nullable|boolean',
                'mid_milestone_notes' => 'nullable|string',
                'mprv_notes' => 'nullable|string',
                'final_approval_notes' => 'nullable|string',
                'verification_questions' => 'nullable|array',
                'verification_questions.*' => 'array:type,questions',
                'verification_questions.*.type' => 'required|in:mprv,mid_milestone,final_approval',
                'verification_questions.*.questions' => 'required|array',
                'verification_questions.*.questions.*.question' => 'required|string|max:1000',
                'verification_questions.*.questions.*.type' => 'required|in:short_answer,long_answer,text,file_upload',
                'verification_questions.*.questions.*.required' => 'sometimes|boolean',
                //'planning_mode' => 'nullable|in:locked,hybrid',
                'allowed_edits' => 'nullable|array',

                // Supplier assignment (optional)
                'supplier_id' => 'nullable|exists:supplier_directories,id',
                'assignment_type' => ['nullable', Options::in('supplier_assignment_types')],
                'payment_route' => ['nullable', Options::in('payment_routes')],
                'is_locked' => 'nullable|boolean',
            ]);

            // Auto-calculate sequence_order if not provided
            if (!isset($validated['sequence_order'])) {
                $lastMilestone = ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)
                    ->orderBy('sequence_order', 'desc')
                    ->first();
                $validated['sequence_order'] = $lastMilestone ? $lastMilestone->sequence_order + 1 : 1;
            }

            // Phase 10C: a funding milestone's target date is a period, from its start date to its end date
            self::checkPeriod($validated['start_date'] ?? null, $validated['target_completion_date'] ?? null);

            $restrictedForApplicant = [
                'amount',
                'planning_mode',
                'allowed_edits',
            ];

            $restrictedMatched = array_intersect(
                $validated['allowed_edits'] ?? [], $restrictedForApplicant
            );

            if (!empty($restrictedMatched)) {

                return response()->json([
                    'error' => 'The following fields cannot be editable by applicant: ' . implode(', ', $restrictedMatched)
                ], 422);
            }



            // Create template milestone
            $milestone = ProgramMilestone::create([
                'app_id' => $applicationId,
                'title' => $validated['title'],
                'description' => $validated['description'],
                'amount' => $validated['amount'],
                'expected_outcomes' => $validated['expected_outcomes'] ?? null,
                'purpose_type' => $validated['purpose_type'] ?? null,
                'sequence_order' => $validated['sequence_order'],
                'start_date' => $validated['start_date'] ?? null,
                'estimated_completion_date' => $validated['target_completion_date'] ?? null,
                'status' => 'pending',
                'fund_release_status' => 'locked',
                'is_template' => true,
                'created_by_role' => 'program_owner',
                'allowed_edits' => $validated['allowed_edits'] ?? null,

                'mprv_required' => $validated['mprv_required'] ?? false,
                'mid_milestone_required' => $validated['mid_milestone_required'] ?? false,
                'final_approval_required' => $validated['final_approval_required'] ?? false,

                'mprv_notes' => $validated['mprv_notes'] ?? null,
                'mid_milestone_notes' => $validated['mid_milestone_notes'] ?? null,
                'final_approval_notes' => $validated['final_approval_notes'] ?? null,
                'verification_questions' => $validated['verification_questions'] ?? null,
            ]);

            // The supporting document is saved under the milestone, like when it is edited
            if ($request->hasFile('document')) {
                $milestone->update([
                    'document' => $this->fileUpload->saveFile($request->file('document'), "files/program/milestones/{$milestone->id}"),
                ]);
            }


            // Assign supplier if provided
            if (isset($validated['supplier_id'])) {
                // Verify supplier belongs to program owner
                $supplier = SupplierDirectory::where('id', $validated['supplier_id'])
                    ->where('user_id', $userId)
                    ->firstOrFail();

                // A deactivated supplier is hidden from the deal room; their account is untouched
                if (! (bool) ($supplier->is_active ?? true)) {
                    throw ValidationException::withMessages([
                        'supplier_id' => ['This supplier is deactivated. Activate them in the supplier directory first.'],
                    ]);
                }

                MilestoneSupplier::create([
                    'milestone_id' => $milestone->id,
                    'supplier_id' => $supplier->id,
                    'assignment_type' => $validated['assignment_type'] ?? 'approved',
                    'payment_route' => $validated['payment_route'] ?? 'direct_to_supplier',
                    'is_locked' => $validated['is_locked'] ?? false,
                ]);
            }

            // Update application funding setup status
            if ($application->funding_setup_status === 'not_started') {
                $application->update(['funding_setup_status' => 'in_progress']);
            }

            // Phase 10C: the plan changed after the awardee chose funding or mentorship: they choose again
            if ($application->award_choice) {
                app(\App\Modules\Mentorship\Services\MentorshipService::class)->resetChoice($application, 'the plan changed');
            }

            DB::commit();

            return response()->json([
                'message' => 'Template milestone created successfully',
                'data' => $milestone->load('suppliers.supplierDirectory'),
            ], 201);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Resource not found'], 404);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /** Phase 10C: a mentorship milestone in Milestone Setup (MentorshipTemplates); an unknown kind is refused */
    private function storeMentorshipTemplate(Request $request, $applicationId, string $kind)
    {
        $application = ProgramApplication::find($applicationId);
        if (! $application) {
            return response()->json(['error' => 'Resource not found'], 404);
        }
        if (!\App\Service\Program\ProgramAccess::owns($application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        if ($application->status !== 'awarded') {
            return response()->json(['error' => 'Application must be awarded'], 400);
        }
        try {
            if ($kind !== ProgramMilestone::TYPE_MENTORSHIP) {
                throw ValidationException::withMessages(['milestone_type' => ['Choose a funding or a mentorship milestone.']]);
            }

            return app(\App\Modules\Mentorship\Services\MentorshipTemplates::class)->store($request, $application);
        } catch (\App\Modules\Access\AccessRefused $e) {
            return $e->render();
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /** Phase 10C: each mentorship milestone's progress (set on it) and the plan's award option, when mentorship is on or in use */
    private function mentorshipSummary(ProgramApplication $application, $templates, bool $viewerIsApplicant): array
    {
        $hasMentorship = $templates->contains(fn ($m) => $m->isMentorship());
        $on = \App\Modules\Mentorship\Support\MentorshipModule::on($application);
        $option = $application->award_option ?: 'all';
        if (! $hasMentorship && ! $on && $option === 'all') {
            return [];
        }
        $service = app(\App\Modules\Mentorship\Services\MentorshipService::class);
        foreach ($templates as $milestone) {
            if (! $milestone->isMentorship()) {
                continue;
            }
            $progress = $service->progress($milestone, true);
            if ($viewerIsApplicant) {
                // The applicant does not see the coach's fee or payment
                unset($progress['coach_payment'], $progress['approval']);
                $milestone->makeHidden(['coach_fee_per_session', 'coach_order_id', 'late_notified_at']);
            }
            $milestone->setAttribute('mentorship', $progress);
        }

        return [
            'award_option' => $option,
            'award_choice' => $application->award_choice,
            'not_chosen' => $service->notChosen($application),
            'mentorship' => [
                'on' => $on,
                'booking_on' => \App\Modules\Mentorship\Support\MentorshipModule::bookingOn(\App\Modules\Mentorship\Support\MentorshipModule::organizationOf($application)),
                'has_funding' => $templates->contains(fn ($m) => ! $m->isMentorship()),
                'has_mentorship' => $hasMentorship,
            ],
        ];
    }

    /** Phase 10C: a funding milestone's period ends on or after the day it starts */
    private static function checkPeriod(?string $start, ?string $end): void
    {
        if ($start && $end && strtotime(substr($end, 0, 10)) < strtotime(substr($start, 0, 10))) {
            throw ValidationException::withMessages(['target_completion_date' => ['The end date cannot be before the start date.']]);
        }
    }

    /**
     * List template milestones
     * GET /program/applications/{application_id}/milestones/templates
     */
    public function listTemplates($applicationId)
    {
        $userId = auth()->id();

        try {
            $application = ProgramApplication::findOrFail($applicationId);

            // Authorization: Program owner or applicant can view
            if (!\App\Service\Program\ProgramAccess::owns($application->program) && $application->user_id !== $userId) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            $templates = ProgramMilestone::where('app_id', $applicationId)
                //->where('is_template', true)
                ->with([
                    'suppliers',
                    'budgetItems'
                ])
                ->orderBy('sequence_order')
                ->get();

            $totalAmount = $templates->sum('amount');
            $approvedAmount = $application->total_amount_requested;

            $summary = [
                'total_milestones' => $templates->count(),
                'total_allocated' => $totalAmount,
                'approved_amount' => $approvedAmount,
                'remaining' => $approvedAmount - $totalAmount,
                'is_complete' => abs($approvedAmount - $totalAmount) < 0.01, // Account for floating point
                'funding_setup_status' => $application->funding_setup_status,
                // Which deal room step the person is on, and what is left in funding setup (decided here, not in the browser)
                'dealroom_progress' => \App\Service\Program\DealRoomProgress::forApplication(
                    $application, $templates, (float) $totalAmount, (float) $approvedAmount
                ),
            ];
            // Phase 10C: mentorship milestones carry where they stand, and the summary says whether the awardee chooses
            // between funding and mentorship (only while mentorship is on or in use: otherwise the answer is as before)
            $summary += $this->mentorshipSummary($application, $templates, (int) $application->user_id === (int) $userId);

            return response()->json([
                'data' => $templates,
                'summary' => $summary,
            ], 200);

        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Update template milestone
     * PATCH /program/milestones/templates/{milestone_id}
     */
    public function updateTemplate(Request $request, $milestoneId)
    {
        // ISSUE-25: suppliers are not a field of the milestone; a PATCH carrying them used to answer 200 and save nothing
        if ($request->hasAny(['supplier_id', 'payment_route', 'assignment_type', 'quoted_amount'])) {
            return response()->json([
                'message' => 'Suppliers are attached with POST programs/milestones/{milestone}/assign-suppliers (supplier_id, payment_route, quoted_amount), not by editing the milestone.',
            ], 422);
        }


        try{
            $userId = auth()->id();
            $milestone = ProgramMilestone::where('is_template', true)->findOrFail($milestoneId);

            $application = $milestone->application;
            $isProgramOwner = \App\Service\Program\ProgramAccess::actsAsCreator($userId, $application->program);
            $isApplicant = $application->user_id === $userId;

            // Laravel keeps the HTTP method override in the input payload for
            // multipart PATCH requests. It is transport metadata, not a field
            // the applicant is attempting to edit.
            $requestData = $request->except('_method');
            $documentUpload = $request->file('document')
                ?? $request->attributes->get('parsed_multipart_files', [])['document']
                ?? null;
            // PATCH multipart uploads are parsed by ParseMultipartFormData; explicitly
            // add the UploadedFile to the validator payload as well as normal input.
            if ($documentUpload instanceof \Illuminate\Http\UploadedFile) {
                $requestData['document'] = $documentUpload;
            }
            // The create form sends the target date as target_completion_date; editing used to ignore it (Phase 10C fix)
            $requestData = \App\Modules\Mentorship\Services\MentorshipTemplates::withDateAlias($requestData);

            // Phase 10C: a mentorship milestone is edited by the mentorship module (the owner), or by the applicant
            // within what the owner allowed while the module is on
            if ($milestone->isMentorship()) {
                if ($isProgramOwner) {
                    try {
                        return app(\App\Modules\Mentorship\Services\MentorshipTemplates::class)
                            ->update($request, $milestone, $requestData, $documentUpload instanceof \Illuminate\Http\UploadedFile ? $documentUpload : null);
                    } catch (\App\Modules\Access\AccessRefused $e) {
                        return $e->render();
                    }
                }
                if (! \App\Modules\Mentorship\Support\MentorshipModule::on($milestone)) {
                    return response()->json(['error' => 'Mentorship milestones are switched off for this program.'], 403);
                }
            }

            $baseRules = [
                'title' => 'sometimes|required|string|max:255',
                'description' => 'sometimes|string',
                'start_date' => 'nullable|date',
                'estimated_completion_date' => 'nullable|date',
                'expected_outcomes' => 'sometimes|string',
                'document' => 'sometimes|file|mimes:pdf,doc,docx,ppt,pptx',
                'can_add_suppliers' => 'sometimes|numeric|min:0',
                'can_add_budget_items' => 'sometimes|array',
                //'notes' => 'nullable|string',
            ];

            // Program owner can edit EVERYTHING
            if ($isProgramOwner) {
                // Allow all fields, including the ones only the owner controls
                $rules = $baseRules + [
                    'amount' => 'sometimes|numeric|min:0',
                    'purpose_type' => ['nullable', Options::in('purpose_types')],
                    'allowed_edits' => 'nullable|array',
                    'verification_questions' => 'sometimes|nullable|array',
                    'verification_questions.*' => 'array:type,questions',
                    'verification_questions.*.type' => 'required|in:mprv,mid_milestone,final_approval',
                    'verification_questions.*.questions' => 'required|array',
                    'verification_questions.*.questions.*.question' => 'required|string|max:1000',
                    'verification_questions.*.questions.*.type' => 'required|in:short_answer,long_answer,text,file_upload',
                    'verification_questions.*.questions.*.required' => 'sometimes|boolean',
                ];
            }
            // Applicant can ONLY edit allowed fields (hybrid mode)
            elseif ($isApplicant && $application->planning_mode === 'hybrid') {
                if ($application->funding_setup_status !== 'awaiting_applicant_revision') {
                    return response()->json(['error' => 'Milestones can only be edited while the plan is being prepared or revised.'], 403);
                }

                $allowedEdits = $milestone->allowed_edits ?? [];

                if (empty($allowedEdits)) {
                    return response()->json([
                        'error' => 'No editable fields available for this milestone.'
                    ], 403);
                }

                // Only keep allowed fields from baseRules
                $rules = array_intersect_key($baseRules, array_flip($allowedEdits));
                // The period's start goes with its end date (Phase 10C); a mentorship milestone has no start date
                if (isset($rules['estimated_completion_date']) && ! $milestone->isMentorship()) {
                    $rules['start_date'] = $baseRules['start_date'];
                }

                // Check if request contains forbidden fields
                $unauthorizedFields = array_diff(array_keys($requestData), array_keys($rules));

                if (!empty($unauthorizedFields)) {
                    return response()->json([
                        'error' => 'You are not allowed to edit: ' . implode(', ', $unauthorizedFields)
                    ], 403);
                }

            } else {
                return response()->json(['error' => 'Unauthorized', 'user_id' => $userId,
                    'mode' => $application->planning_mode ], 403);
            }

            if ($application->funding_setup_status === 'completed') {
                return response()->json([
                    'error' => 'Funding setup is completed. Milestones cannot be edited or deleted.',
                ], 403);
            }

            // Validate all rules
            //$validated = $request->validate($rules);
            $validated = validator($requestData, $rules)->validate();
            if (array_key_exists('start_date', $validated) || array_key_exists('estimated_completion_date', $validated)) {
                self::checkPeriod(
                    array_key_exists('start_date', $validated) ? $validated['start_date'] : ($milestone->start_date ? (string) $milestone->start_date : null),
                    array_key_exists('estimated_completion_date', $validated) ? $validated['estimated_completion_date'] : ($milestone->estimated_completion_date ? (string) $milestone->estimated_completion_date : null)
                );
            }

            if ($isProgramOwner) {
                // Same limits as when the milestone is created
                $restrictedMatched = array_intersect($validated['allowed_edits'] ?? [], ['amount', 'planning_mode', 'allowed_edits']);
                if (!empty($restrictedMatched)) {
                    return response()->json([
                        'error' => 'The following fields cannot be editable by applicant: ' . implode(', ', $restrictedMatched)
                    ], 422);
                }

                if (isset($validated['amount'])) {
                    $otherMilestones = ProgramMilestone::where('app_id', $application->id)
                        ->where('id', '!=', $milestone->id)
                        ->sum('amount');
                    if ($otherMilestones + $validated['amount'] > $application->total_amount_requested) {
                        return response()->json([
                            'error' => 'Total milestone amounts cannot exceed awarded amount of ' . $application->total_amount_requested
                        ], 422);
                    }
                }
            }

            // Handle document upload
            if ($documentUpload instanceof \Illuminate\Http\UploadedFile && $documentUpload->isValid()) {
                $doc_path          = "files/program/milestones/{$milestoneId}";
                $validated['document'] = $this->fileUpload->saveFile($documentUpload, $doc_path);
                if (!$validated['document']) {
                    throw new \RuntimeException('Document upload failed; no storage path was returned.');
                }
            } else {
                $validated['document'] = $milestone->document; // keep existing
            }

            if($request->has('mprv_required')){
                $validated['mprv_required']  = $request->mprv_required;

                if($request->has('mprv_notes')){
                    $validated['mprv_notes']    = $request->mprv_notes;
                }
            }

            if($request->has('mid_milestone_required')){
                $validated['mid_milestone_required']  = $request->mid_milestone_required;

                if($request->has('mid_milestone_notes')){
                    $validated['mid_milestone_notes']    = $request->mid_milestone_notes;
                }
            }

            if($request->has('final_approval_required')){
                $validated['final_approval_required']  = $request->final_approval_required;

                if($request->has('final_approval_notes')){
                    $validated['final_approval_notes']    = $request->final_approval_notes;
                }
            }



            // Remove action permissions - not DB columns
            unset($validated['can_add_suppliers']);
            unset($validated['can_add_budget_items']);


            $changedReviewFields = [];
            if ($isProgramOwner) {
                foreach ([
                    'mprv_notes' => 'mprv',
                    'mid_milestone_notes' => 'mid_milestone',
                    'final_approval_notes' => 'final_approval',
                ] as $field => $type) {
                    if (!array_key_exists($field, $validated)) continue;
                    $oldNotes = is_array($milestone->{$field}) ? $milestone->{$field} : json_decode((string) $milestone->{$field}, true);
                    $newNotes = is_array($validated[$field]) ? $validated[$field] : json_decode((string) $validated[$field], true);
                    $oldReviews = data_get($oldNotes, 'reviews', []);
                    $newReviews = data_get($newNotes, 'reviews', []);
                    foreach (array_unique(array_merge(array_keys($oldReviews), array_keys($newReviews))) as $fieldId) {
                        if (($oldReviews[$fieldId] ?? null) != ($newReviews[$fieldId] ?? null)) {
                            $changedReviewFields[$type][] = (string) $fieldId;
                        }
                    }
                }
            }

            $milestone->update($validated);

            foreach ($changedReviewFields as $verificationType => $fieldIds) {
                $program = $application->program;
                $this->sendProgramNotification('agreement.answered', [$application->user], [
                    'application_id' => $application->id,
                    'program_id' => $program->id,
                    'program_title' => $program->program_title,
                    'business_name' => $application->startup_name,
                    'milestone_number' => $milestone->sequence_order ?? $milestone->id,
                    'milestone_id' => $milestone->id,
                    'milestone_title' => $milestone->title,
                    'milestone_hash' => 'milestone-' . ($milestone->sequence_order ?? $milestone->id),
                    'verification_type' => $verificationType,
                    'chat_field_id' => $fieldIds[0] ?? null,
                    'verification_label' => match ($verificationType) {
                        'mprv' => 'MPRV',
                        'mid_milestone' => 'mid-milestone review',
                        'final_approval' => 'final approval',
                    },
                ]);
            }

            return response()->json([
                'message' => 'Milestone updated successfully',
                'data' => $milestone->fresh()
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors(),
            ], 422, [], JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }

    }
    /**
     * Activate template milestones (complete funding setup)
     * POST /program/applications/{application_id}/milestones/activate
     */
    public function activateTemplates($applicationId)
    {
        try {
            $application = ProgramApplication::findOrFail($applicationId);

            // Activation changes the funded plan and is always restricted to the program owner.
            if (!\App\Service\Program\ProgramAccess::owns($application->program)) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
            if ($application->funding_setup_status === 'completed') {
                return response()->json(['error' => 'Funding setup is already completed.'], 409);
            }

            DB::beginTransaction();

            // Get all template milestones
            $templates = ProgramMilestone::where('app_id', $applicationId)
                ->where('is_template', true)
                ->orderBy('sequence_order')
                ->get();

            if ($templates->isEmpty()) {
                DB::rollBack();
                return response()->json(['error' => 'No template milestones found'], 400);
            }

            // Phase 10C: the awardee chose (award option "choice"); mentorship milestones need the module and their coach
            app(\App\Modules\Mentorship\Services\MentorshipTemplates::class)->assertActivatable($application, $templates);

            // Validate total allocation equals approved amount
            $totalAmount = $templates->sum('amount');
            $approvedAmount = $application->total_amount_requested;
            $firstSequenceOrder = ProgramMilestone::where('app_id', $applicationId)
                ->min('sequence_order');

            if ( abs($totalAmount) > abs($approvedAmount) ) {
                throw ValidationException::withMessages([
                    'amount' => ["Total milestone allocation ($totalAmount) must be less or equal to approved amount ($approvedAmount)"]
                ]);
            }



            // Activate all templates
            foreach ($templates as $template) {

                if($application->planning_mode == 'hybrid') {
                    // pre-agreements check
                    $required = array_filter([
                        $template->mprv_required         ? 'mprv'           : null,
                        $template->mid_milestone_required ? 'mid_milestone'  : null,
                        $template->final_approval_required ? 'final_approval' : null,
                    ]);

                    if (!empty($required)) {
                        $agreedCount = MilestonePreAgreement::where('milestone_id', $template->id)
                            ->whereIn('verification_type', $required)
                            // DECISION-8: an agreement rejected twice is settled too (its check is audited instead)
                            ->whereIn('status', ['agreed', 'final_rejected'])->count();

                        if ($agreedCount !== count($required)) {
                            DB::rollBack();
                            return response()->json([
                                'message' => "Milestone '{$template->title}' has pending pre-agreements.",
                            ], 422);
                        }
                    }
                }

                // Only the first milestone can be released initially. Later
                // milestones wait for the previous milestone's completion.
                $isFirstMilestone = (int) $template->sequence_order === (int) $firstSequenceOrder;
                // A mentorship milestone moves no money: its release stays locked (Phase 10C)
                $releaseStatus = $isFirstMilestone
                    && !$template->mprv_required
                    && !$template->isMentorship()
                        ? 'approved'
                        : 'locked';

                $template->update([
                    'is_template' => false,
                    'fund_release_status' => $releaseStatus,
                ]);
            }

            // Update application status. The award itself happens before any milestone exists, so the awarded amount
            // is the activated plan's total, set here (analytics and the program totals sum it)
            $application->forceFill([
                'funding_setup_status' => 'completed',
                'awarded_amount' => $totalAmount,
                'awarded_at' => $application->awarded_at ?? now(),
            ])->save();

            DB::commit();

            // Phase 10C: a first milestone that is a mentorship milestone opens now (the applicant books, the coach is told)
            $first = $templates->first(fn ($t) => (int) $t->sequence_order === (int) $firstSequenceOrder);
            if ($first && $first->isMentorship()) {
                ProgramMilestone::mentorshipOpened($first);
            }

            $this->sendProgramNotification('funding_plan.activated', [$application->user], [
                'application_id' => $application->id,
                'program_id' => $application->program->id,
                'program_title' => $application->program->program_title,
                'business_name' => $application->startup_name,
                'milestone_count' => $templates->count(),
            ]);

            return response()->json([
                'message' => 'Funding setup completed successfully. Milestones activated.',
                'data' => [
                    'activated_milestones' => $templates->count(),
                    'total_amount' => $totalAmount,
                ],
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Application not found'], 404);

        } catch (\App\Modules\Access\AccessRefused $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            return $e->render();

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }


    /**
     * Delete template milestone
     * DELETE /program/milestones/templates/{milestone_id}
     */
    public function destroyTemplate($milestoneId)
    {
        $userId = auth()->id();

        DB::beginTransaction();
        try {
            $milestone = ProgramMilestone::findOrFail($milestoneId); //where('is_template', true)

            // Authorization: Only program owner
            if (!\App\Service\Program\ProgramAccess::owns($milestone->application->program)) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            if ($milestone->application->funding_setup_status === 'completed') {
                DB::rollBack();
                return response()->json([
                    'error' => 'Funding setup is completed. Milestones cannot be edited or deleted.',
                ], 403);
            }

            // Phase 10C: deleting a mentorship milestone needs mentorship.delete
            if ($milestone->isMentorship()) {
                try {
                    app(\App\Modules\Mentorship\Services\MentorshipTemplates::class)->beforeDestroy(auth()->user(), $milestone);
                } catch (\App\Modules\Access\AccessRefused $e) {
                    DB::rollBack();
                    return $e->render();
                }
            }

            // Delete associated budget & suppliers
            // One by one so each removed line and supplier is in the organization's audit log
            $milestone->budgetItems()->get()->each->delete();

            $milestone->suppliers()->get()->each->delete();

            // Delete milestone
            $milestone->delete();

            // Phase 10C: the plan changed after the awardee chose funding or mentorship: they choose again
            if ($milestone->application->award_choice) {
                app(\App\Modules\Mentorship\Services\MentorshipService::class)->resetChoice($milestone->application, 'the plan changed');
            }

            DB::commit();

            return response()->json([
                'message' => 'Template milestone deleted successfully'
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Template milestone not found'], 404);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Applicant or owner submits customized plan for review (hybrid mode only)
     * POST /program/applications/{application_id}/milestones/submit-plan
     */
    public function submitPlan($applicationId)
    {
        $userId = auth()->id();
        try {
            $application = ProgramApplication::with([
                'program','program_milestones.suppliers','program_milestones.budgetItems',
            ])->findOrFail($applicationId);
            $isProgramOwner = \App\Service\Program\ProgramAccess::owns($application->program);
            $isApplicant = (int) $application->user_id === (int) $userId;

            if ($application->funding_setup_status === 'completed') {
                return response()->json(['error' => 'Funding setup is already completed.'], 409);
            }

            // Authorization:
            if($isProgramOwner) {
                $status = 'awaiting_applicant_revision';
            }
            elseif ($isApplicant && $application->planning_mode === 'hybrid') {

                if ($application->funding_setup_status !== 'awaiting_applicant_revision') {
                    return response()->json(['error' => 'The funding plan is not awaiting applicant submission.'], 400);
                }

                if ($application->program_milestones->isEmpty()) {
                    return response()->json(['message' => 'No milestones found.'], 422);
                }

                // Phase 10C: with award option "choice" the awardee picks funding or mentorship before sending the plan back
                if (($application->award_option ?? 'all') === 'choice' && ! $application->award_choice) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Choose funding or mentorship before you send the plan back.',
                        'errors' => ['code' => 'award_choice_required'],
                    ], 422);
                }

                if($application->program->disbursement_type  == 'supplier'){
                    foreach($application->program_milestones as $milestone){
                        // if( $milestone->suppliers->count() === 0 ) {
                        //     return response()->json(['message' => 'All milestones must have at least 1 supplier.'], 422);
                        // }

                        // if( $milestone->budgetItems->count() === 0 ) {
                        //     return response()->json(['message' => 'All milestones must have at least 1 budget item.'], 422);
                        // }
                    }
                }

                $submissionIssues = $this->getMilestonePlanSubmissionIssues($application->program_milestones);
                if (!empty($submissionIssues)) {
                    return response()->json([
                        'message' => 'Submit the outstanding required milestone verifications and pre-agreements before returning the plan.',
                        'errors' => $submissionIssues,
                    ], 422);
                }


                $status = 'awaiting_owner_review';
            }
            else{
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            // Verify funding setup is in progress
            if ($application->funding_setup_status === 'not_started') {
                return response()->json(['error' => 'Funding setup has not started.'], 400);
            }

            DB::beginTransaction();
            // Update status to awaiting review
            $application->update([
                'funding_setup_status' => $status
            ]);

            DB::commit();

            $notificationData = [
                'application_id' => $application->id,
                'program_id' => $application->program->id,
                'program_title' => $application->program->program_title,
                'business_name' => $application->startup_name,
            ];

            if ($status === 'awaiting_owner_review') {
                $this->sendProgramNotification(
                    'funding_plan.submitted',
                    \App\Service\Program\ProgramTeam::members($application->program)->all(),
                    $notificationData
                );
            } else {
                $this->sendProgramNotification(
                    'funding_plan.sent_to_applicant',
                    [$application->user],
                    $notificationData
                );
                // Phase 10C: the plan offers a choice between funding and mentorship: the awardee is asked to choose
                if (($application->award_option ?? 'all') === 'choice' && ! $application->award_choice
                    && \App\Modules\Mentorship\Support\MentorshipModule::on($application)) {
                    app(\App\Modules\Mentorship\Services\MentorshipNotices::class)->choiceOffered($application);
                }
            }

            return response()->json([
                'message' => 'Plan submitted for review successfully'
            ], 200);

        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }


    /* Used by the program owner to request revisions to an applicant-submitted plan. */
    public function requestChanges(Request $request, $applicationId)
    {
        try {
            $application = ProgramApplication::findOrFail($applicationId);

            // Only the program owner can return a submitted plan for revision.
            $isProgramOwner = \App\Service\Program\ProgramAccess::owns($application->program);

            if (!$isProgramOwner) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            // Can only request changes if plan is awaiting review
            if ($application->funding_setup_status !== 'awaiting_owner_review') {
                return response()->json([
                    'error' => 'Can only request changes when plan is awaiting review. Current status: ' . $application->funding_setup_status
                ], 400);
            }

            DB::beginTransaction();
            $validated = $request->validate([
                'revision_notes' => 'required|string|max:2000',
                'checklist' => 'nullable|array',
                'checklist.*.item' => 'required|string|max:500',
                'checklist.*.status' => 'required|in:pending,needs_revision,approved',
                'checklist.*.notes' => 'nullable|string|max:500',
            ]);

            // Update application status back to in_progress
            $application->update([
                'funding_setup_status' => 'awaiting_applicant_revision',
                'revision_requested_by' => 'program_owner',
                'revision_notes' => $validated['revision_notes'],
                'revision_checklist' => $validated['checklist'] ?? null,
                'revision_requested_at' => now(),
            ]);

            DB::commit();

            $this->sendProgramNotification('funding_plan.changes_requested', [$application->user], [
                'application_id' => $application->id,
                'program_id' => $application->program->id,
                'program_title' => $application->program->program_title,
                'business_name' => $application->startup_name,
                'revision_notes' => $validated['revision_notes'],
                'checklist_count' => count($validated['checklist'] ?? []),
            ]);

            return response()->json([
                'message' => 'Changes requested successfully. Plan sent back for revision.',
                'data' => [
                    'funding_setup_status' => 'awaiting_applicant_revision',
                    'requested_by' => $isProgramOwner ? 'program_owner' : 'applicant',
                    'revision_notes' => $validated['revision_notes'],
                    'checklist_items' => isset($validated['checklist']) ? count($validated['checklist']) : 0,
                ]
            ], 200);

        } catch (ValidationException $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Get revision feedback
     * GET /program/funding-setup/{application_id}/revision-feedback
     */
    public function getRevisionFeedback($applicationId)
    {
        $userId = auth()->id();

        try {
            $application = ProgramApplication::findOrFail($applicationId);

            // Authorization: Program owner OR applicant
            $isProgramOwner = \App\Service\Program\ProgramAccess::owns($application->program);
            $isApplicant = (int) $application->user_id === (int) $userId;

            if (!$isProgramOwner && !$isApplicant) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            if (!$application->revision_requested_by) {
                return response()->json([
                    'message' => 'No revision feedback available',
                    'data' => null
                ], 200);
            }

            return response()->json([
                'data' => [
                    'revision_requested_by' => $application->revision_requested_by,
                    'revision_notes' => $application->revision_notes,
                    'revision_checklist' => $application->revision_checklist,
                    'revision_requested_at' => $application->revision_requested_at,
                    'funding_setup_status' => $application->funding_setup_status,
                ]
            ], 200);

        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers only below this line.
    // -------------------------------------------------------------------------

    /**
     * Collect required pre-agreements and verification submissions that block
     * an applicant from returning a revised funding plan to the program owner.
     */
    private function getMilestonePlanSubmissionIssues($milestones): array
    {
        $issues = [];

        foreach ($milestones as $milestone) {
            $requiredTypes = $this->requiredVerificationTypes($milestone);
            if (empty($requiredTypes)) {
                continue;
            }

            $submittedAgreements = MilestonePreAgreement::where('milestone_id', $milestone->id)
                ->whereIn('verification_type', $requiredTypes)
                ->whereIn('status', ['submitted', 'agreed'])
                ->pluck('verification_type')
                ->all();
            $pendingAgreements = array_values(array_diff($requiredTypes, $submittedAgreements));

            /* $unsubmittedVerifications = [];
            foreach ($requiredTypes as $type) {
                $hasSubmission = MilestoneVerification::where('milestone_id', $milestone->id)
                    ->where('verification_type', $type)
                    ->exists();

                // Verification rows are created on applicant submission; decision // tracks the PO's review and does not determine whether it was submitted.
                if (!$hasSubmission) {
                    $unsubmittedVerifications[] = $type;
                }
            } */

            if (!empty($pendingAgreements)) {
                $issues[] = [
                    'milestone_id' => $milestone->id,
                    'milestone_title' => $milestone->title,
                    'pending_pre_agreements' => array_values(array_unique($pendingAgreements)),
                ];
            }
        }

        return $issues;
    }

    private function requiredVerificationTypes(ProgramMilestone $milestone): array
    {
        return array_values(array_filter([
            $milestone->mprv_required ? 'mprv' : null,
            $milestone->mid_milestone_required ? 'mid_milestone' : null,
            $milestone->final_approval_required ? 'final_approval' : null,
        ]));
    }

    private function sendProgramNotification(string $event, array $recipients, array $data): void
    {
        try {
            $this->programNotification->send($event, $recipients, $data);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['notification_event' => $event]);
        }
    }

}
