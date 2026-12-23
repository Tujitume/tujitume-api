<?php

namespace App\Http\Controllers\Program;

use App\Support\Options;
use App\Http\Controllers\Controller;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\MilestoneBudgetItem;
use App\Models\Programs\MilestoneSupplier;
use App\Models\Programs\SupplierDirectory;
use App\Service\Misc\ErrorLogService;
use App\Service\Program\ProgramAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProgramSupplierController extends Controller
{
    /** Where a supplier is paid: shown to the program team only. */
    private const PAYMENT_FIELDS = [
        'lipr_wallet', 'lipr_mobile_number', 'mpesa_paybill_number', 'mpesa_paybill_account', 'mpesa_till_number',
        'mpesa_account_reference', 'bank_name', 'bank_account_number', 'bank_branch', 'bank_swift_code',
    ];

    /**
     * Display a listing of the resource.
     */
    public function index(ProgramMilestone $milestone)
    {
        // F-1404: only the milestone's own people (it used to be anyone signed in), and the suppliers' payment
        // details only for the program team that pays them
        $access = new ProgramAccess();
        $access->authorizeMilestone(auth()->user(), $milestone);
        $program = $milestone->application?->program;
        $team = $program && $access->ownsProgram(auth()->user(), $program);

        try {
            $suppliers = MilestoneSupplier::with('supplierDirectory')
            ->where('milestone_id', $milestone->id)->get();

            if (! $team) {
                $suppliers->each(function (MilestoneSupplier $link) {
                    $link->makeHidden(self::PAYMENT_FIELDS);
                    $link->supplierDirectory?->makeHidden(self::PAYMENT_FIELDS);
                });
            }

            return response()->json(['suppliers' => $suppliers], 200);

        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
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
     * POST milestones/{milestone}/suppliers (ISSUE-25): attach a directory supplier to a milestone. It is the same action
     * as POST milestones/{milestone}/assign-suppliers (owner or applicant, with the same checks), so both routes work.
     */
    public function store(Request $request, ProgramMilestone $milestone)
    {
        return app(SupplierDirectoryController::class)->assignToMilestone($request, $milestone);
    }


    /**
     * The milestone's supplier link, from the nested route milestones/{milestone}/suppliers/{supplier}
     * ({supplier} is the milestone_suppliers id). A link of another milestone is not found.
     */
    private function linkOf(string $milestone, string $supplier): MilestoneSupplier
    {
        return MilestoneSupplier::with('milestone.application.program')
            ->where('milestone_id', $milestone)
            ->whereKey($supplier)
            ->firstOrFail();
    }

    /** GET milestones/{milestone}/suppliers/{supplier}: one supplier link, for whoever may see the milestone */
    public function show(string $milestone, string $supplier)
    {
        try {
            $link = $this->linkOf($milestone, $supplier);
            (new \App\Service\Program\ProgramAccess())->authorizeMilestone(auth()->user(), $link->milestone);

            return response()->json(['data' => $link->load('supplierDirectory')], 200);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier assignment not found'], 404);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            return response()->json(['error' => 'Unauthorized'], 403);
        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * PATCH milestones/{milestone}/suppliers/{supplier}: a supplier link is not edited in place; remove it and assign the
     * supplier again (POST milestones/{milestone}/suppliers). Says so plainly instead of answering with an empty 200.
     */
    public function update(Request $request, string $milestone, string $supplier)
    {
        try {
            $link = $this->linkOf($milestone, $supplier);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier assignment not found'], 404);
        }
        if ($link->milestone?->application?->funding_setup_status === 'completed') {
            return response()->json(['error' => 'Funding setup is completed. Suppliers cannot be edited or deleted.'], 403);
        }

        return response()->json(['error' => 'A supplier on a milestone is not edited. Remove it and assign the supplier again.'], 405);
    }

    /** DELETE milestones/{milestone}/suppliers/{supplier}: the program team, or the applicant while they may add suppliers */
    public function destroy(string $milestone, string $supplier)
    {
        try {
            $link = $this->linkOf($milestone, $supplier);
            $milestoneModel = $link->milestone;
            $application = $milestoneModel->application;
            $userId = auth()->id();

            // The owner or a team member who may edit the program (not only the account that created it)
            $isProgramTeam = \App\Service\Program\ProgramAccess::owns($application->program);
            $isPermittedApplicant = (int) $application->user_id === (int) $userId
                && $milestoneModel->canApplicantEdit('can_add_suppliers');

            if (!$isProgramTeam && !$isPermittedApplicant) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            if ($application->funding_setup_status === 'completed') {
                return response()->json([
                    'error' => 'Funding setup is completed. Suppliers cannot be deleted.',
                ], 403);
            }

            if (!$isProgramTeam && $application->funding_setup_status !== 'awaiting_applicant_revision') {
                return response()->json(['error' => 'Suppliers can only be deleted while the plan is being prepared or revised.'], 403);
            }

            $link->delete();

            return response()->json(['message' => 'Supplier removed from milestone successfully.'], 200);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier assignment not found'], 404);
        } catch (\Exception $e) {
            ErrorLogService::report($e, ['milestone_id' => $milestone, 'supplier_link_id' => $supplier]);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    public function budget_item_index(ProgramMilestone $milestone)
    {

        try {
            (new \App\Service\Program\ProgramAccess())->authorizeMilestone(auth()->user(), $milestone);

            // Get budget items directly
            $budgetItems = $milestone->budgetItems()->latest()->get();

            // Calculations (use DB for efficiency)
            $totalAllocated = $milestone->budgetItems()->sum('total_cost');
            $milestoneAmount = $milestone->amount;
            $remainingAmount = $milestoneAmount - $totalAllocated;

            // Conditions
            $budgetMatches = (float)$totalAllocated === (float)$milestoneAmount;
            $suppliersExist = $milestone->suppliers()->exists();
            $mprvReady = $budgetMatches && $suppliersExist;

            return response()->json([
                'budget_items' => $budgetItems,

                'summary' => [
                    'milestone_amount' => $milestoneAmount,
                    'total_allocated' => $totalAllocated,
                    'remaining_amount' => $remainingAmount,
                ],

                'status' => [
                    'budget_matches' => $budgetMatches,
                    'suppliers_exist' => $suppliersExist,
                    'mprv_ready' => $mprvReady,
                    'current_status' => $milestone->status,
                ],
            ]);

        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            ErrorLogService::report($e, [
                'milestone_id' => $milestone->id,
                'user_id' => auth()->id()
            ]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }

    public function budget_item_destroy(ProgramMilestone $milestone, string $budgetItemId)
    {
        try {
            $application = $milestone->application;
            $userId = auth()->id();

            $isProgramOwner = \App\Service\Program\ProgramAccess::actsAsCreator($userId, $application->program);
            $isPermittedApplicant = $application->user_id === $userId
                && $milestone->canApplicantEdit('can_add_budget_items');

            if (!$isProgramOwner && !$isPermittedApplicant) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            if ($application->funding_setup_status === 'completed') {
                return response()->json([
                    'error' => 'Funding setup is completed. Budget items cannot be deleted.',
                ], 403);
            }

            if ($isPermittedApplicant && $application->funding_setup_status !== 'awaiting_applicant_revision') {
                return response()->json(['error' => 'Budget items can only be deleted while the plan is being prepared or revised.'], 403);
            }

            $budgetItem = $milestone->budgetItems()->findOrFail($budgetItemId);
            $budgetItem->delete();

            return response()->json(['message' => 'Budget item deleted successfully.'], 200);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Budget item not found for this milestone'], 404);
        } catch (\Exception $e) {
            ErrorLogService::report($e, [
                'milestone_id' => $milestone->id,
                'budget_item_id' => $budgetItemId,
            ]);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }


    public function budget_item_store(Request $request, ProgramMilestone $milestone)
    {
        $application = $milestone->application;
        if (!$application) {
            return response()->json(['error' => 'Application not found for milestone.'], 404);
        }
        if ($milestone->application->funding_setup_status === 'completed') {
            return response()->json([
                'error' => 'Funding setup is completed. Budget items cannot be added.',
            ], 403);
        }

        $applicantId = $application->user_id;
        $isOwner = \App\Service\Program\ProgramAccess::owns($application->program);
        $isApplicant = (int) $applicantId === (int) auth()->id();
        if (!$isOwner && !$isApplicant) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if ($isApplicant && $application->funding_setup_status !== 'awaiting_applicant_revision') {
            return response()->json(['message' => 'Budget items can only be added while the plan is being prepared or revised.'], 403);
        }

        $addedBy = 'program_owner';
        // 🔐 Authorization - only program owner or applicant can assign suppliers to a milestone
        if ($isApplicant) {

            $addedBy = 'applicant';

            if (!$milestone->canApplicantEdit('can_add_budget_items')) {
                return response()->json([
                    'message' => 'You are not permitted to add budget items to this milestone'
                ], 403);
            }
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                // Required fields
                'item_description' => 'required|string|max:500',
                'unit_cost' => 'required|numeric|min:0',
                'quantity' => 'required|numeric|min:0.01',

                // Optional fields
                'supplier_id' => [
                    'nullable',
                    Rule::exists('milestone_suppliers', 'id')->where('milestone_id', $milestone->id),
                ],
                'purpose_type' => ['nullable', Options::in('purpose_types')],
            ]);

            // Auto-calculate total_cost
            $validated['total_cost'] = $validated['unit_cost'] * $validated['quantity'];
            $validated['milestone_id'] = $milestone->id;
            $validated['added_by'] = $addedBy;

            // Validate total doesn't exceed milestone amount
            $currentTotal = MilestoneBudgetItem::where('milestone_id', $milestone->id)->sum('total_cost');
            $newTotal = $currentTotal + $validated['total_cost'];

            if ($newTotal > $milestone->amount) {
                throw ValidationException::withMessages([
                    'total_cost' => ['Total budget items (' . $newTotal . ') cannot exceed milestone amount (' . $milestone->amount . ')']
                ]);
            }

            $budgetItem = MilestoneBudgetItem::create($validated);
            $milestone = $budgetItem->milestone;

            // Check if ready for MPRV
            $suppliersExist = $milestone->suppliers()->count() > 0;
            $budgetTotal = $milestone->budgetItems()->sum('total_cost');
            $budgetMatches = $budgetTotal == $milestone->amount;

//            if ($budgetMatches) {
//                $milestone->mprv_ready = true;
//                $milestone->save();
//            }

            DB::commit();
            return response()->json([
                'message' => 'Budget item added successfully',
                'data' => $budgetItem,
            ], 201);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json(['message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

}
