# E: Funding setup, escrow, MPRV, release and disbursement, completion

Slice: S7.1–S7.9, NEG-17, NEG-18, S8.1–S8.4, NEG-19, E-5, S9.1–S9.5, NEG-20, S10.1–S10.3, NEG-21, and the MPRV/completion parts of A.8 and A.9.
Repo: `d:\Projects\Tujitume Split\tujitume-api` (Laravel 10). This was read-only discovery and no files were changed. File paths are relative to the repo root, and `:N` is a line number.
The code is the source of truth here. Every place where the design differs is listed in section 9.

---------------------------------------------------------------------

## 0. Facts every step depends on

### 0.1 Prefixes and middleware
- Program endpoints are under `/api/v1/programs/...`.
  - Middleware: `api` group (CloseOpenTransactions, ParseMultipartFormData), then `auth:sanctum`, `extend-token`, `throttle:api`, `format.dates` (routes/api.php:65), then `program` and `program.response` (routes/api/v1/programs.php:11).
- Payment endpoints are under `/api/v1/...` (routes/api/v1/payments.php) with the auth group only.
  - They do not go through `program.response`, so their JSON is returned unwrapped.
- LIPR callbacks are under `/api/lipr-callback/...` (routes/api.php:23-50).
  - They have no auth and no `v1`, but carry the `lipr.callback` middleware (VerifyLiprCallback).
- The supplier confirm route is public: `/api/v1/program/disbursements/{disbursement}/supplier-confirm` (routes/api/v1/public.php:36).
- ProgramMiddleware applies to an organisation user (type 4) with role 'super-admin'. If their KYC is not verified, every program route returns 403 'KYC verification is required to access program functionality.'
  - Organisation viewers are read-only, and editors may not delete. Both get "Your role doesn't allow this action."

### 0.2 Response envelope (app/Http/Middleware/Api/StandardizeProgramMutationResponse.php:18-53, ApiResponseResource.php:14-33)
This applies only to POST/PUT/PATCH/DELETE `JsonResponse`s in the program group whose payload has no `success` key.
- Status below 400 becomes `{success:true, message, data}`.
  - `message` is `payload.message ?? payload.error ?? 'Request completed.'`.
  - `message` and `status` are removed from the payload. If `data` is then the only key left, `data = payload.data`. Otherwise `data` is the whole remaining payload, or null if nothing is left.
  - Example: `{message, reference}` becomes `data:{reference}`.
  - Example: `{message, file, s3, data}` becomes `data:{file,s3,data}`, so the verification is at `data.data`.
- Status 400 or above becomes `{success:false, message: payload.message ?? payload.error ?? 'Request failed.', errors: payload.errors ?? payload.error ?? null}`.
  - Example: `{error:'Unauthorized'}` 403 becomes `{success:false,message:'Unauthorized',errors:'Unauthorized'}`.
  - Example: `{message:'Unauthorized.'}` 403 becomes `{success:false,message:'Unauthorized.',errors:null}`.
- An uncaught ValidationException becomes 422 `{success:false,message:'Validation failed.',errors:{...}}`.
- These pass through untouched: GET responses, non-JSON responses (empty-body stubs), and payloads that already have `success` (assign-suppliers).
- AuthorizationException (`ProgramAccess::authorizeMilestone`, used by the GETs) gives 403 `{success:false, code:'forbidden', message:"You don't have access to this. It may belong to a different account.", error:<same>}` (app/Exceptions/Handler.php:48-56; ProgramAccess.php:25,141-146,159-162).
- A route-model 404 gives `{success:false, code:'not_found', message:'Resource not found.'}` (Handler.php:58-66).

### 0.3 Who counts as the "owner" (endpoints check different things)
- `ProgramAccess::owns($program)` (ProgramAccess.php:37-53) returns true for:
  - the creator (`program.user_id`);
  - the organisation's owner;
  - an organisation user of type 4 with a role in `['super_admin','super-admin','admin','editor','viewer']`.
- A strict `application.program_owner_id === auth()->id()` check is used by:
  - verification approve/reject/requestModification;
  - completion approve/reject;
  - disbursement markCompleted/markFailed/reverse;
  - index_completions (program_owner_id or user_id).
- A strict `program.user_id === auth()->id()` check is used by:
  - releaseFunds (ProgramDisbursementController.php:412);
  - updateTemplate owner detection (ProgramMilestoneController.php:435);
  - the agreements index (MilestonePreAgreementController.php:456-457);
  - budget_item_destroy (ProgramSupplierController.php:198).
- Under these strict checks, team members other than that user get 403.

### 0.4 LIPR access and how to fake it
- `LiprAuthService::authorize()` (app/Service/LiprMpesa/LiprAuthService.php:9-48) uses the Http facade, so `Http::fake` works.
  - It calls POST `{services.lipr.base_path}/partners/v1/auth/token` and needs a 2xx JSON with `data.accessToken`.
  - On failure it returns a JsonResponse instead of a string. `LiprPaymentService::post(string $token)` then throws a TypeError, which ends as a 500.
- These use raw curl, so `Http::fake` cannot intercept them:
  - `CheckoutMpesaController::sendInitiatePaymentRequest` (CheckoutMpesaController.php:454-469): STK `POST {base}/partners/v1/payments/mobile-money/stk`.
  - `LiprW2W::send` (LiprW2W.php:24-128): `POST {base}/partners/v1/wallets/transfer`.
  - `LiprPaymentService::post` (LiprPaymentService.php:245-266).
    - `to_mobile` goes to `/partners/v1/payments/mobile-money/send`.
    - `to_paybill` goes to `/mobile-money/paybill`.
    - `to_till` goes to `/mobile-money/till`.
    - `to_wallet` goes to `/partners/v1/payments/lipr`.
    - `to_bank` goes to `/bank-transfer/send`, but toBankTransfer actually sends `to_till` with hardcoded dummy values (:107-127).
- Recommended: run a local HTTP stub and point `services.lipr.base_path` at it. This covers every curl call and every Http call.
- Objects resolved from the container (a fake can be bound):
  - `app(LiprW2W::class)` in ProgramDisbursementController (:31).
  - `LiprPaymentService`, injected into `ProgramDisbursementService` (ProgramDisbursementService.php:22-25). ReleaseFundsPaymentTest uses a Mockery partial mock of `disburse()`.
  - `CurrencyConverter` (Controller.php:47; callback methods inject it).
- Objects created with `new` (a binding cannot replace them):
  - CheckoutMpesaController: LiprW2W (:54) and LiprAuthService (:62).
  - MpesaCallbackController: LiprW2W and ProgramNotificationService (:30-41).
- Response shapes the code requires from the stub:
  - Auth: `{data:{accessToken:"..."}}` with a 2xx status.
  - STK (initiate-payment) needs `status === 200` (int); `success` must not be false and `data[0].success` must not be false (`liprRefusal` :439-452).
    - The reference is found by a recursive search for the keys `reference_id|referenceId|reference|transaction_id|transactionId` (`rememberPaymentIntent` :150-181).
    - Example: `{status:200, success:true, data:[{success:true, reference:"STK-REF-1"}]}`.
  - Payouts through LiprPaymentService need `isSuccess`: `success===true`, or `data[0].success===true`, or `data.success===true` (:196-205).
    - The reference is `data[0].reference ?? data.reference` (:233-236). A null reference is accepted.
    - A refusal reads `data[0].reason ?? error ?? errors ?? message` and becomes "The payment provider refused the transfer: X." (:211-226).
  - W2W needs `status === 200` (int). The reference is `data.referenceId ?? referenceId ?? requestId` (LiprW2W.php:112-125).
- Callback signature (LiprCallback.php:14-27):
  - URL = `rtrim(config('app.api_url'),'/') . $path . '?sig=' . hash_hmac('sha256', $path_without_leading_/api, services.lipr.callback_secret ?: app.key)`.
  - A wrong or missing signature gives 403 `{message:'Invalid callback signature.'}` (VerifyLiprCallback.php:14-27).
  - Verification can be switched off with `services.lipr.verify_callbacks=false`.
- Callback body read by `extractCallbackData` (MpesaCallbackController.php:641-663):
  ```json
  {"transaction":{"reference":"REF","id":"TX1","transactionStatus":"Successful","amount":380000},
   "requestId":"stk-...","metadata":{"listingId":123}}
  ```
  `listingId` may be an int, a digit string, or the string form `"listingId=123"` (:562-580). Existing tests use `transactionStatus: 'Successful'` (mixed case).

### 0.5 Other harness traps
- The base Controller constructor runs on every request (Controller.php:33-47).
  - It reads Setting `tujitume_fee` and calls `app(CurrencyConverter::class)`, which is the external rates API unless bound.
  - `(float) Setting...?->value ?? 5`: the cast binds tighter than `??`, so a missing setting gives 0.
  - The fee calculator reads the same setting the same way (`?? 3` is dead code) (CheckoutAmountCalculator.php:11-14).
- Release fee `feeKes = (int) round(amount − mpesaGC(amount))` = `amount × (tujitume_fee/100 + 0.015)` (ProgramDisbursementController.php:455-456; CheckoutAmountCalculator.php:108-136).
  - With tujitume_fee=3: M1 380,000 gives a fee of 17,100.
  - With no setting: the fee is 5,700.
- Settings and rows that must exist:
  - Setting `platform_lipr_wallet`. Without it the STK returns 404 'Tujitume platform lipr account not found.'; escrow payouts fail with 'Source wallet not configured.' or 'Payer wallet not found.'
  - A `program_wallets` row for the program. Required even for pay_from_escrow on the supplier route: 'This program has no wallet yet, so funds cannot be released.' (ProgramDisbursementService.php:250-253).
  - `organizations.lipr_wallet` for pay_from_wallet (OrganizationMainWallet::account).
  - Applicant `users.lipr_wallet` for direct_to_applicant.
- Email: `EmailService::send` uses `Mail::send($view, $data, closure)` (EmailService.php:10-33). `Mail::fake()` does not record raw-view sends. Use the `array` mailer and read `app('mailer')->getSymfonyTransport()->messages()`, or use Mailpit or the log mailer.
  - `ProgramNotificationService::send` writes one in-app notification and sends one email per recipient. The AI system user is skipped.
- SQLite (Pest) vs MySQL (`utf8mb4_unicode_ci`):
  - releaseFunds checks `whereIn('status',['completed','SUCCESSFUL'])` on the escrow LiprPayment (ProgramDisbursementController.php:419-421).
  - The escrow callback stores the raw `transactionStatus`, for example 'Successful'.
  - On MySQL this matches because the comparison is case-insensitive. On SQLite it does not, and pay_from_escrow returns 422 'Funds not yet in escrow. Please complete payment first.'
- CloseOpenTransactions (app/Http/Middleware/CloseOpenTransactions.php) rolls back any transaction a request leaves open and logs 'A request left a database transaction open; rolled back'. Levels are relative, so it is safe with RefreshDatabase.
  - Paths that leak a transaction (expected warnings):
    - storeTemplate 403/400/404/422 returns;
    - pre-agreement reject 404/422;
    - verification approve/reject ValidationException;
    - requestAudit ValidationException;
    - store_completion ValidationException;
    - approve_completion ValidationException;
    - markCompleted when the referenceId is unknown;
    - supplier store early returns and its ValidationException.
- Multipart PATCH: ParseMultipartFormData (app/Http/Middleware/ParseMultipartFormData.php:17-90) parses raw PATCH multipart bodies into input, files and the `parsed_multipart_files` attribute. In-process test calls already carry params and files, so the middleware finds no raw body and does nothing harmful.
- Disbursement row quirks:
  - The model fills `paid_at`, which has no column.
  - `payment_method` is always 'mpesa_mobile' whatever the supplier's method (ProgramDisbursementService.php:264; LiprW2W.php:65).

---------------------------------------------------------------------

## 1. Enum values (migrations)

- **program_applications.status**: draft, pending, under_review, approved, rejected, waitlisted, awarded, in_monitoring, completed, withdrawn.
  - The original list is in 2025_04_03_092741_create_program_applications_table.php:55. 'completed' is added by 2026_11_27_000501 and 'in_monitoring' by 2026_11_27_000901; both handle MySQL, pgsql and SQLite.
- **program_applications.funding_setup_status**: not_started, in_progress, awaiting_applicant_revision, awaiting_owner_review, revision_requested, completed. Default not_started (:66). The code never writes `revision_requested`.
- **program_applications.planning_mode**: locked, hybrid. Default locked (:90).
- **program_applications.revision_requested_by**: program_owner, applicant.
- Other program_applications columns: revision_notes (text), revision_checklist (json), revision_requested_at; escrow_funded (bool), escrow_funded_at, escrow_funded_reference (string), escrow_amount (decimal 15,2) (:102-105); awarded_at (a string column); completed_at; monitoring_closed_at; monitoring_closed_by.
- **program_milestones.status**: pending, submitted, under_review, audit_requested, revision_requested, approved, rejected, disbursing, completed, completion_approved, completion_rejected. Default pending (2025_04_13_152145_create_program_milestones_table.php:36).
- **program_milestones.fund_release_status**: locked, approved, processing, released, partial. Default locked (:57).
- Other program_milestones columns: is_template (bool, default true); created_by_role program_owner|applicant; allowed_edits (json); mprv_ready / mid_milestone_ready / final_approval_ready (bool, default false, :77-79); fund_released (bool); completed_at; completion_approved_at.
- Casts: only `is_template` (boolean), `allowed_edits` and `verification_questions` (array) (ProgramMilestone.php:32-36). The flags read from the DB come back as 1/0. Appends `waiting_for_milestone` (:30).
- **milestone_pre_agreements.status**: pending, submitted, agreed, rejected, final_rejected. Default pending. `verification_type`: mprv, mid_milestone, final_approval. `rejection_count` tinyint, default 0 (2026_06_02_114438…:17-19).
- **milestone_verifications.decision**: pending, approved, rejected, audit_requested, modification_requested. `verification_type`: mprv, mid_milestone, final_approval (2026_02_17_145527…:27-35).
  - `audit_status` is a string(20) added later. Values used: needed, pending, quoted, accepted, declined, reported, skipped, cancelled.
- **disbursements.status**: pending, processing, completed, failed, reversed.
  - `payment_method`: mpesa_paybill, mpesa_mobile, mpesa_till, bank_transfer, pochi, other.
  - `recipient_type`: supplier, business_owner (2026_02_17_145528…:23-50).
  - Other columns: supplier_confirmed (bool), failure_reason, payment_reference, receipt_file, disbursed_at, fee_amount (2026_11_27_000401).
- **milestone_completion_submissions.decision**: pending, approved, rejected, audit_requested (2026_02_17_145530…:27).
- **supplier_directories.payment_method**: mpesa_lipr, mpesa_paybill, mpesa_till, mpesa_mobile, bank_transfer, other (2026_02_16_153512…:31).
- **milestone_suppliers**: `assignment_type` primary|approved|preferred (default approved); `payment_route` direct_to_supplier|split|direct_to_applicant (2026_02_17_145525…:20-22).
- **program_wallets.status**: inactive, active, frozen, closed (2026_02_17_145524…:29).
- **programs.status**: draft, published, open, closed, under_review, awarded, cancelled, completed. No code writes `completed` (see S10.3).

---------------------------------------------------------------------

## 2. S7: Funding setup

### POST /api/v1/programs/applications/{application}/planning-mode
- Handler: ProgramApplicationController@setPlanningMode (app/Http/Controllers/Program/ProgramApplicationController.php:790-823). Route: programs.php:151.
- Body (JSON): `planning_mode` 'required|in:locked,hybrid' (:793-795).
- Auth: `ProgramAccess::owns`; otherwise 403 `{message:'Unauthorized.'}` (:803-805). Validation runs first.
- **An invalid value returns 500**, not 422: the `catch (\Exception)` at :814-822 also catches the ValidationException. Wrapped: `{success:false,message:'Something went wrong, please try again later.',errors:null}`.
- Success: 200 `{message:'Planning mode set success'}`, wrapped as `{success:true,message:'Planning mode set success',data:null}`.
- Side effects: only `program_applications.planning_mode`. No status checks: it can be changed at any time, even after completion. `funding_setup_status` does not change. No email.

### POST /api/v1/programs/applications/{application_id}/milestones/templates
- Handler: ProgramMilestoneController@storeTemplate (app/Http/Controllers/Program/ProgramMilestoneController.php:204-364). Route: programs.php:319.
- Body: JSON, or multipart when `document` is sent.
- Auth: owns, else 403 `{error:'Unauthorized'}` (:213-215). `application.status` must be 'awarded', else 400 `{error:'Application must be awarded'}` (:218-220).
- Validation (:222-252, verbatim):
  - `title` 'required|string|max:255'
  - `description` 'required|string'
  - `amount` 'required|numeric|min:0'
  - `expected_outcomes` 'nullable|string'
  - `purpose_type` 'nullable|in:capex,opex,services,mixed'
  - `document` 'nullable|file|mimes:pdf,doc,docx,ppt,pptx'
  - `sequence_order` 'nullable|integer|min:1'
  - `target_completion_date` 'nullable|date'
  - `mprv_required`, `mid_milestone_required`, `final_approval_required` 'nullable|boolean'
  - `mid_milestone_notes`, `mprv_notes`, `final_approval_notes` 'nullable|string'
  - `verification_questions` 'nullable|array'
  - `verification_questions.*` 'array:type,questions'
  - `verification_questions.*.type` 'required|in:mprv,mid_milestone,final_approval'
  - `verification_questions.*.questions` 'required|array'
  - `verification_questions.*.questions.*.question` 'required|string|max:1000'
  - `verification_questions.*.questions.*.type` 'required|in:short_answer,long_answer,text,file_upload'
  - `verification_questions.*.questions.*.required` 'sometimes|boolean'
  - `allowed_edits` 'nullable|array'
  - `supplier_id` 'nullable|exists:supplier_directories,id'
  - `assignment_type` 'nullable|in:primary,approved,preferred'
  - `payment_route` 'nullable|in:direct_to_supplier,split,direct_to_applicant'
  - `is_locked` 'nullable|boolean'
- If `allowed_edits` contains amount, planning_mode or allowed_edits: 422 `{error:'The following fields cannot be editable by applicant: amount'}` (:262-277).
- If `sequence_order` is missing, it becomes the current maximum + 1 (:255-260).
- Creates `program_milestones` with (:282-305):
  - `status` 'pending', `fund_release_status` 'locked', `is_template` true, `created_by_role` 'program_owner';
  - `estimated_completion_date` = target_completion_date;
  - the flags and notes as given.
  - The document is saved under `files/program/milestones/{id}` (:308-312).
- **The supplier path is broken** (:316-336). It looks up `SupplierDirectory where id=? and user_id = <PO id>`, but `user_id` is the supplier's own account. A normal supplier therefore gives ModelNotFound and 404 `{error:'Resource not found'}`. Use assign-suppliers instead.
  - A deactivated supplier gives 422 errors.supplier_id 'This supplier is deactivated. Activate them in the supplier directory first.'
- `funding_setup_status` not_started becomes in_progress (:339-341).
- Success: 201 `{message:'Template milestone created successfully', data: milestone + suppliers.supplierDirectory}` (:345-348), wrapped as `data` = milestone. The flags hold the request values (true, "1", ...), not normalised.
- No sum check at creation. The total is checked only at activation, against `total_amount_requested`.
- Allowed applicant edit keys recognised elsewhere: `title`, `description`, `estimated_completion_date`, `expected_outcomes`, `document`, `can_add_suppliers`, `can_add_budget_items`. The last two also gate the supplier and budget endpoints through `canApplicantEdit` (ProgramMilestone.php:202-209).

### GET /api/v1/programs/applications/{application_id}/milestones/templates
- Handler: ProgramMilestoneController@listTemplates (:370-414). Auth: owns, or the applicant (strict `user_id`), else 403 `{error:'Unauthorized'}`.
- Returns **all** milestones of the application; the template filter is commented out (:383).
- 200 (unwrapped) `{data:[milestone + suppliers + budgetItems], summary:{total_milestones,total_allocated,approved_amount (= total_amount_requested),remaining,is_complete,funding_setup_status,dealroom_progress}}`.

### PATCH /api/v1/programs/milestones/templates/{milestone_id}
- Handler: ProgramMilestoneController@updateTemplate (:420-639). Route: programs.php:334. Body: JSON, or multipart (`document`); `_method` is ignored (:441).
- Any of supplier_id, payment_route, assignment_type or quoted_amount gives 422 `{message:'Suppliers are attached with POST programs/milestones/{milestone}/assign-suppliers (supplier_id, payment_route, quoted_amount), not by editing the milestone.'}` (:423-427).
- Only template milestones: `where('is_template', true)->findOrFail` (:432). Otherwise 500 'Something went wrong', because the ModelNotFound is caught as \Exception.
- Owner = `program.user_id === me` (strict, :435). Team members are not owners here.
- Rules for everyone (:451-460):
  - `title` 'sometimes|required|string|max:255'
  - `description` 'sometimes|string'
  - `estimated_completion_date` 'nullable|date'
  - `expected_outcomes` 'sometimes|string'
  - `document` 'sometimes|file|mimes:pdf,doc,docx,ppt,pptx'
  - `can_add_suppliers` 'sometimes|numeric|min:0'
  - `can_add_budget_items` 'sometimes|array'
- The owner also gets (:465-476): `amount` 'sometimes|numeric|min:0', `purpose_type`, `allowed_edits`, and the verification_questions rules (as in create).
- Applicant path (hybrid only, :479-502):
  - `funding_setup_status` must be 'awaiting_applicant_revision', else 403 `{error:'Milestones can only be edited while the plan is being prepared or revised.'}`.
  - Empty `allowed_edits`: 403 `{error:'No editable fields available for this milestone.'}`.
  - Any request key outside allowed_edits ∩ base rules: 403 `{error:'You are not allowed to edit: amount'}` (comma-joined list). A multipart `document` part counts as a key.
- Anyone else, or an applicant in locked mode: 403 `{error:'Unauthorized', user_id, mode}` (:504-507).
- Setup completed: 403 `{error:'Funding setup is completed. Milestones cannot be edited or deleted.'}` (:509-513).
- Owner checks after validation:
  - restricted allowed_edits: 422 (same text as create) (:521-526);
  - amount: if other milestones + new amount > total_amount_requested, 422 `{error:'Total milestone amounts cannot exceed awarded amount of <total_amount_requested>'}` (:528-537).
- `mprv_required`, `mid_milestone_required`, `final_approval_required` and their notes are copied from the request without validation, for any caller who reaches this point (:551-573).
- When the owner changes the review entries inside the notes, the applicant gets 'agreement.answered' (:582-623).
- Success: 200 `{message:'Milestone updated successfully', data: fresh milestone}`, wrapped as `data` = milestone.

### DELETE /api/v1/programs/milestones/templates/{milestone_id}
- Handler: ProgramMilestoneController@destroyTemplate (:772-815). Owns, else 403.
- Completed setup: 403. Also deletes the milestone's budget items and supplier links.
- Success: 200 'Template milestone deleted successfully'. Not found: 404 `{error:'Template milestone not found'}`.

### POST /api/v1/programs/applications/{application_id}/milestones/submit-plan
- Handler: ProgramMilestoneController@submitPlan (:821-919). No body.
- Completed: 409 `{error:'Funding setup is already completed.'}` (:831-833).
- **Program owner (owns)**: status becomes 'awaiting_applicant_revision' (:836-838) and the applicant gets 'funding_plan.sent_to_applicant' (:903-907).
  - This is the only way the applicant gets edit and supplier rights.
  - The owner may call it from any status except not_started and completed.
- **Applicant (hybrid)** (:839-871):
  - Status must be 'awaiting_applicant_revision', else 400 `{error:'The funding plan is not awaiting applicant submission.'}`.
  - No milestones: 422 `{message:'No milestones found.'}`.
  - Every required type of every milestone needs an agreement in `submitted` or `agreed` (getMilestonePlanSubmissionIssues :1045-1084). Otherwise 422 `{message:'Submit the outstanding required milestone verifications and pre-agreements before returning the plan.', errors:[{milestone_id,milestone_title,pending_pre_agreements:[types]}]}`.
  - Success: status 'awaiting_owner_review', and the ProgramTeam gets 'funding_plan.submitted' (:896-901).
- Applicant in locked mode, or anyone else: 403 `{error:'Unauthorized'}` (:872-874).
- Status not_started (checked after the role): 400 `{error:'Funding setup has not started.'}` (:877-879).
- Success: 200 `{message:'Plan submitted for review successfully'}`, wrapped with data null.

### POST /api/v1/programs/applications/{application_id}/milestones/request-changes
- Handler: ProgramMilestoneController@requestChanges (:923-993). Owns, else 403.
- Status must be 'awaiting_owner_review', else 400 `{error:'Can only request changes when plan is awaiting review. Current status: <s>'}` (:936-940).
- Validation (JSON, :943-949):
  - `revision_notes` 'required|string|max:2000'
  - `checklist` 'nullable|array'
  - `checklist.*.item` 'required|string|max:500'
  - `checklist.*.status` 'required|in:pending,needs_revision,approved'
  - `checklist.*.notes` 'nullable|string|max:500'
- Sets funding_setup_status 'awaiting_applicant_revision', revision_requested_by 'program_owner', revision_notes, revision_checklist and revision_requested_at. The applicant gets 'funding_plan.changes_requested'.
- Success: 200 `{message:'Changes requested successfully. Plan sent back for revision.', data:{funding_setup_status,requested_by,revision_notes,checklist_items}}`.

### GET /api/v1/programs/applications/{application_id}/milestones/revision-feedback
- Handler: @getRevisionFeedback (:999-1035). Owner or applicant.
- Without feedback: `{message:'No revision feedback available', data:null}`.
- Otherwise: `data:{revision_requested_by,revision_notes,revision_checklist,revision_requested_at,funding_setup_status}`.

### POST /api/v1/programs/applications/{application_id}/milestones/activate
- Handler: ProgramMilestoneController@activateTemplates (:644-765). No body.
- Owns, else 403 `{error:'Unauthorized'}` (:650-652). An applicant gets 403. Completed: 409 `{error:'Funding setup is already completed.'}`.
- **Does not require 'awaiting_owner_review'.** Any status other than completed is accepted.
- No templates: 400 `{error:'No template milestones found'}` (:665-668).
- If the sum of template amounts > `total_amount_requested`: 422 `{message:'Validation failed.', errors:{amount:["Total milestone allocation (X) must be less or equal to approved amount (Y)"]}}` (:670-680).
- Hybrid only (:687-708): each template's required types need an agreement in `agreed` **or `final_rejected`**. Otherwise 422 `{message:"Milestone '<title>' has pending pre-agreements."}`. A type with no agreement row at all also counts as pending.
- For each template (:712-721): `is_template` becomes false. `fund_release_status` = 'approved' only for the lowest sequence_order milestone when it has `mprv_required` false; otherwise 'locked'. **The milestone `status` is not changed** (it stays 'pending').
- The application gets funding_setup_status 'completed', `awarded_amount` = plan total, and awarded_at kept or set to now (:726-730). The applicant gets 'funding_plan.activated' (:734-740).
- Success: 200 `{message:'Funding setup completed successfully. Milestones activated.', data:{activated_milestones,total_amount}}`.

### Supplier directory (S7.3)
- **POST /api/v1/programs/supplier-directory**: SupplierDirectoryController@store (app/Http/Controllers/Program/SupplierDirectoryController.php:242-398).
  - Any authenticated user can call it; `added_by` = the caller.
  - Validation (:248-326):
    - `legal_name` 'required|string|max:255'
    - `contact_person` 'nullable|string|max:150'
    - `phone` 'required|string|max:30'
    - `email` 'required|email|max:191'
    - `supplier_type` 'nullable|string|max:100'
    - `user_id` 'nullable|integer|exists:users,id'
    - `payment_method` 'required|in:mpesa_mobile,mpesa_lipr,mpesa_paybill,mpesa_till,bank_transfer,other'
    - `lipr_wallet` ['nullable','numeric']
    - `lipr_mobile_number` ['nullable','string','max:30']
    - `mpesa_paybill_number` and `mpesa_paybill_account` ['nullable','string','max:20','required_if:payment_method,mpesa_paybill']
    - `mpesa_till_number` ['nullable','string','max:20','required_if:payment_method,mpesa_till']
    - `mpesa_account_reference` ['nullable','string','max:100','required_if:payment_method,mpesa_till']
    - `bank_name` (max:100) and `bank_account_number` (max:50), each required_if bank_transfer
    - `bank_branch` 'nullable|string|max:100'; `bank_swift_code` 'nullable|string|max:20'
    - `notes`, `is_active` 'nullable|boolean', `city`, `country`, `address`
  - Validation failure: 422 `{message:'Validation failed.', errors}`. There is no lang folder, so the Laravel default text applies, for example "The mpesa paybill account field is required when payment method is mpesa_paybill." Verify at runtime.
  - The same email (case-insensitive) already added by this user: 422 `{message:'A supplier with this email is already in your directory.', errors:{email:[same]}}` (:329-339).
  - 422 `{message:'lipr_wallet is required when payment method is mpesa_lipr.'}` / `{message:'lipr_mobile_number is required when payment method is mpesa_mobile.'}` (:341-351).
  - Email subject "{orgName} has added you as a supplier", view `programs.supplier_welcome`, sent to the supplier email (:362-376). There is also an in-app notice if a user exists with that email, or user_id is set (:378, :766-770).
  - Success: 201 `{message:'Supplier added successfully', data: supplier + onboarding status}`.
- **PUT/PATCH /api/v1/programs/supplier-directory/{id}** (:404-481): fields are 'sometimes'/'nullable'. Scope is `user_id = me OR added_by = me`, else 404 `{error:'Supplier not found'}`.
- **DELETE /api/v1/programs/supplier-directory/{id}** (:487-530): if assigned, 422 `{error:"Supplier is assigned to {n} milestone(s) and cannot be deleted. You can deactivate instead."}`.
- **POST /api/v1/programs/supplier-directory/{id}/deactivate** (:536-568) and **/activate** (:574-606): set `is_active`. Messages 'Supplier deactivated successfully' / 'Supplier activated successfully'. Deactivating does not check assignments.
- **GET .../supplier-directory** (index), **/{id}** (show), **/{id}/assigned-milestones**: scoped the same way.

### POST /api/v1/programs/milestones/{milestone}/assign-suppliers
- Handler: SupplierDirectoryController@assignToMilestone (:885-1003). The old route `POST /api/v1/programs/milestones/{milestone}/suppliers` (ProgramSupplierController@store) delegates here.
- Auth: owns or applicant (int compare), else 403 `{message:'Unauthorized'}`.
  - Completed: 403 'Funding setup is completed. Suppliers cannot be added.'
  - Applicant: needs 'awaiting_applicant_revision' (403 'Suppliers can only be added while the plan is being prepared or revised.') and `can_add_suppliers` in allowed_edits with hybrid mode and a template milestone (403 'You are not permitted to add suppliers to this milestone').
- Validation (JSON, :928-935):
  - `supplier_id` ['required','integer','exists:supplier_directories,id']. **No ownership check**: any directory entry is accepted.
  - `payment_route` ['required', in direct_to_supplier,split,direct_to_applicant]
  - `quoted_amount` ['required','numeric','min:0']
  - `assignment_type` ['nullable', in primary,approved,preferred]
- quoted_amount > milestone amount: 422 `{success:false,message:'Validation error',errors:{quoted_amount:['The quoted amount cannot exceed the milestone amount of 380000.00.']}}` (:937-943, :986-994).
- Inactive supplier: 422 `{success:false,message:'This supplier is deactivated. Activate them in the supplier directory before assigning them to a milestone.'}` (:946-953).
- Duplicate: 422 `{success:false,message:'Supplier already assigned to this milestone'}`.
- Success: 201 `{success:true,message:'Supplier assigned successfully',data: milestone_suppliers row}`. Not re-wrapped because `success` is already present.
  - **`data.id` is the link id that budget items need.**
  - `added_by` is program_owner or applicant; `assignment_type` defaults to 'approved'.
- After commit:
  - If the supplier has an account (user_id, or a user with that email): in-app plus email 'supplier.added'.
  - Otherwise: email 'You Have Been Added to a Milestone' (view `programs.supplier_added`) to the directory email (:1006-1049).
- The release payout route is the **first** link's `payment_route`, or 'direct_to_applicant' when there is no link (ProgramDisbursementController.php:445-446). For M3 `direct_to_applicant`, simply assign no supplier.

### Budget items
- **POST /api/v1/programs/milestones/{milestone}/budget-items**: ProgramSupplierController@budget_item_store (app/Http/Controllers/Program/ProgramSupplierController.php:232-325).
  - Completed: 403 `{error:'Funding setup is completed. Budget items cannot be added.'}`. Owns or applicant, else 403 `{message:'Unauthorized'}`.
  - Applicant: needs 'awaiting_applicant_revision' (403 'Budget items can only be added while the plan is being prepared or revised.') and `can_add_budget_items` (403 'You are not permitted to add budget items to this milestone').
  - Validation (JSON, :269-281):
    - `item_description` 'required|string|max:500'
    - `unit_cost` 'required|numeric|min:0'
    - `quantity` 'required|numeric|min:0.01'
    - `supplier_id` ['nullable', Rule::exists('milestone_suppliers','id')->where('milestone_id', <this>)]. This is the **link id**, not the directory id.
    - `purpose_type` 'nullable|in:capex,opex,services,mixed'
  - `total_cost` = unit_cost × quantity. If the running total > milestone amount: 422 `{message:'Validation failed.', errors:{total_cost:['Total budget items (390000) cannot exceed milestone amount (380000.00)']}}` (:288-296).
  - Success: 201 `{message:'Budget item added successfully', data:item}`.
- **GET .../budget-items** (:142-190): authorizeMilestone. Returns `{budget_items, summary:{milestone_amount,total_allocated,remaining_amount}, status:{budget_matches,suppliers_exist,mprv_ready (computed, not the column),current_status}}`.
- **DELETE .../budget-items/{budgetItemId}** (:192-229): owner (strict program.user_id), or an applicant with can_add_budget_items. 200 'Budget item deleted successfully.'
- Old `apiResource milestones/{milestone}/suppliers`:
  - index (:21-35) has **no auth check**;
  - update returns 405 'A supplier on a milestone is not edited. Remove it and assign the supplier again.';
  - destroy (:104-140): 200 'Supplier removed from milestone successfully.'

### Pre-agreements (S7.4, S7.5, NEG-18): MilestonePreAgreementController (app/Http/Controllers/Program/MilestonePreAgreementController.php)
`{type}` is one of mprv, mid_milestone, final_approval. All bodies are JSON.
- **POST /api/v1/programs/milestones/{milestone}/agreements/{type}/comment** (@comment :18-91)
  - Auth: applicant (int compare) or owns, else 403 `{error:'Unauthorized'}`. A bad type gives 422 `{error:'Invalid verification type'}`.
  - `comment` 'required|string|max:1000'. The text is sanitised: emails and phones are masked and spam words censored. JSON `{tj:'msg'|'agree'}` is supported.
  - The agreement is created by `firstOrNew` on the **first comment**; it is not created when templates are saved.
    - New agreement: `status` = **'submitted' if the applicant comments**, 'pending' if the owner does (:52-54).
    - Existing agreement and the applicant comments, unless it is final_rejected: status becomes 'submitted' and reviewed_by/reviewed_at are cleared (:55-61).
    - The owner commenting never changes the status.
  - Applicant commenting on an 'agreed' agreement while funding_setup_status is not 'awaiting_applicant_revision': 422 `{error:'This agreement has already been approved.'}` (:46-50).
  - Commenting on a **final_rejected** agreement: 200, and the status stays final_rejected.
  - Success: 200 `{message:'Comment posted successfully', data: agreement + comments.user}`.
  - Notifications: 'agreement.agreed' to the ProgramTeam when the applicant sends JSON agree; otherwise 'agreement.message' to the other party, throttled to one per agreement per recipient per 10 minutes via Cache::add (:100-168). Also broadcasts StepAgreementUpdated.
- **POST .../agreements/{type}/approve** (@approve :170-242)
  - Owns, else 403. `comment` 'nullable|string|max:1000'.
  - No row: 404 `{error:'No agreement found for this verification type'}`. Status other than 'submitted': 422 `{error:'Agreement cannot be reviewed. Current status: <s>'}`.
  - Sets status 'agreed', reviewed_by and reviewed_at; adds an 'approve' comment (default text 'Agreement approved.'); sets **milestone `{type}_ready` = true** (mprv_ready, mid_milestone_ready or final_approval_ready) (:215-224).
  - No notification.
  - Success: 200 `{message:'Agreement approved successfully', data}`.
- **POST .../agreements/{type}/reject** (@reject :247-355)
  - Owns, else 403. `rejection_reason` 'required|string|max:1000'. Same 404 and 422 checks as approve.
  - `rejection_count` + 1. When it reaches `RepeatedRejectionAudit::LIMIT` (2), status is 'final_rejected'; otherwise 'rejected'. reviewed_at is set; reviewed_by is not.
  - Response 200 `{message, final, rejection_count, data}`, wrapped as `data:{final,rejection_count,data}`.
    - message is 'Agreement rejected. Applicant can respond and resubmit.' or 'Agreement rejected a second time. It is settled, and this check will be audited by a project manager.'
  - First rejection: the applicant gets 'agreement.changes_requested'. Final rejection: 'verification.audit_needed_applicant' to the applicant and 'verification.audit_needed' to the team.
- **POST .../agreements/{type}/reopen** (@reopen :396-421)
  - Owns, else 403 `{message:'Only the program team can reopen this agreement.'}`. `reason` nullable.
  - 404 'No agreement found for this check.' Not final_rejected: 409 'Only an agreement rejected twice can be reopened.'
  - Sets status 'submitted'. Response 200 'Agreement reopened. Approve or reject it yourself.'
- **POST .../agreements/{type}/read** (@markRead :357-389): `last_read_comment_id` 'required|integer|min:1'. Returns 204.
- **GET /api/v1/programs/milestones/{milestone}/agreements** (@index :451-480)
  - Strict applicant or program.user_id; team members get 403.
  - Returns `{agreements:[... status:{value,...statusMeta}], all_agreed}`.

### Read helpers
- GET `/api/v1/programs/applications/{id}` (ProgramApplicationController@show :72-120) returns funding_setup_status as statusMeta.
- GET `/api/v1/programs/{program_id}/applications/awarded` (@awarded :825-850): owns, else 403 'Unauthorized.'. Returns `{applications}` for statuses awarded, in_monitoring and completed.
- GET `/owner/awarded-applications` (type 4 only) and `/my-applications/awarded` (type 1 only).
- GET `fund-release-request/{pitch_id}`: applicant only; notifies the team with 'program_fund_request'; returns 'Fund Requested.'
- Legacy: POST `/api/v1/programs/applications/{application}/award` (ProgramMilestoneController@award :152-200).
  - Requires status 'approved' and milestones. Sets 'awarded', awarded_amount = sum, and reserves the wallet (`total_reserved += sum`, `balance −= sum`).
  - It is the only code that raises total_reserved. It is not part of the round-finalize flow; do not use it.

---------------------------------------------------------------------

## 3. S8.1 / E-5: Escrow

### POST /api/v1/lipr/initiate-payment (payments.php:40)
- Handler: CheckoutMpesaController@initiate_payment (app/Http/Controllers/CheckoutMpesaController.php:78-144). Not wrapped.
- Validation (non-bulk, :262-269):
  - `amount` 'required|numeric' (the value is ignored for escrow)
  - `acc_number` 'required' (the payer's phone)
  - `purpose` 'required|string'
  - `amountKes` 'numeric|required_if:purpose,bids'
  - `purpose_text` 'required|string'
  - `listing_id` 'required|numeric' (**a milestone id**)
- Escrow purpose `program_disbursement_escrow` (:314-328):
  - The amount is `application.total_amount_requested ?? awarded_amount`. Once any milestone is released, it is the sum of the unreleased non-template milestones.
  - resultUrl is `LiprCallback::url('/lipr-callback/disbursement-escrow')`.
  - `program_owner_id !== me` gives 403 `{message:'Unauthorized'}` (exception code 403).
  - **No funding-setup or milestone-status check at initiation.**
- Other responses:
  - Not signed in: 401 'Unauthorized!'.
  - No platform wallet: 404 `{message:'Tujitume platform lipr account not found.'}`.
  - Amount ≤ 0: 422 'The amount to pay could not be worked out.'
- STK payload (:422-436): `{requestId:'stk-YmdHis-uniqid', resultUrl, timeoutUrl:<signed /lipr-callback/timeout>, metadata:{listingId}, wallet:<platform_lipr_wallet>, narration:<purpose>, recipients:[{amount:<KES>, account:<acc_number>}]}`.
- A refusal gives 422 `{message:'The M-Pesa payment could not start: <reason>.', liprResponse}`.
- On success, a pending LiprPayment row is written: `reference_id`=<ref>, `transaction_id`='PENDING-'+ref, purpose, amount, amount_usd (:150-181). Response 200 `{liprResponse:<stub reply>}`.
- Other purposes on the same endpoint:
  - `program_milestone`: direct per-milestone STK pay.
    - Requires owner (403 'Unauthorized'), `fund_release_status` 'approved' (422 'Milestone is not ready for fund release.') and sequence (422 'Earlier milestones must be completed and approved before paying this milestone.') (:296-313).
    - Callback `/lipr-callback/disbursement-direct` (MpesaCallbackController.php:133-264).
    - That callback sets the escrow flags, decrements `programs.available_amount`, needs a supplier link (else 500), and pays the supplier the net `mpesaGC` amount (fee deducted, unlike release-funds) or W2W to the applicant.
  - `program_milestone_bulk` and `/api/v1/lipr-disbursement-status-bulk` are broken legacy: they dereference null before the payment check, run usdToKes on KES, and write milestone status = 1. Do not use them.

### POST /api/lipr-callback/disbursement-escrow?sig=... (routes/api.php:32)
- Handler: MpesaCallbackController@callbackProgramDisburseToEscrow (app/Http/Controllers/Mpesa/MpesaCallbackController.php:268-331).
- A row for the reference already exists with `LOWER(status) <> 'pending'`: 200 `{message:'Callback already received'}` (:282-285).
- Records the payment, with the status **stored raw** ('Successful') (recordLiprPayment :665-687).
- Not 'successful' (case-insensitive): 200 'Callback received'. Nothing else changes.
- **When the `listingId` milestone's `fund_release_status !== 'approved'`**: the code logs 'LIPR PROGRAM CALLBACK: Already processed' and returns 200 'Callback received'. **The escrow is NOT recorded** (:295-304).
  - A later re-post of the same callback is then refused as 'Callback already received', so that payment can never become escrow.
- Otherwise the application gets escrow_funded=true, escrow_funded_reference=<ref>, escrow_funded_at=now, **escrow_amount = `total_amount_requested`** (:306-313). The program owner gets 'disbursement.escrow_funded' (:316-324).
- Any exception: 500.
- For APP-001 (all milestones require MPRV), M1 is 'locked' after activation. **Escrow must be paid after M1's MPRV is approved (S8.3).** Otherwise the money is recorded but never counted as escrow.

### POST /api/v1/lipr/disbursement-status (payments.php:49)
- Handler: MpesaPollingController@programDisbursementStatus (app/Http/Controllers/Mpesa/MpesaPollingController.php:678-754). JSON, not wrapped.
- `milestone_id` 'required|numeric|exists:program_milestones,id'; `referenceId` 'required'.
- Outcomes, in order:
  1. No LiprPayment for the reference: `{status:'pending', message:'Processing your payment...', updated_at}`.
  2. Payment status 'failed' (case-insensitive): `{status:'failed', message:'Payment failed or rejected.'}`.
  3. Milestone released and fund_released: `{status:'completed', message:'Payment completed successfully.'}`.
  4. Application not escrow_funded: `{status:'pending'}`.
  5. Payment 'successful', or milestone 'processing': `{status:'disbursing', message:'Payment received. Transferring to supplier...'}`.
  6. Otherwise: `{status:'pending', message:'Processing...'}`.
- After a successful escrow, polling therefore returns **'disbursing'**, not 'completed'.

---------------------------------------------------------------------

## 4. S8.2–S8.4 / NEG-19: MPRV and other verifications (MilestoneVerificationController, app/Http/Controllers/Program/MilestoneVerificationController.php)

Routes: `apiResource('milestones/{milestone}/verifications')` (programs.php:159). The name contains a path, so `->shallow()` has no effect.
- POST/GET `/api/v1/programs/milestones/{milestone}/verifications`.
- GET/PUT/PATCH/DELETE `/api/v1/programs/milestones/{milestone}/verifications/{verification}`: show, update and destroy are **empty stubs** that return 200 with an empty body (:299-318).

### POST /api/v1/programs/milestones/{milestone}/verifications (@store :44-294), multipart
- Auth: applicant only (`application.user_id !== auth()->id()` gives 403 `{error:'Unauthorized'}`) (:47-49).
- Validation (:68-77):
  - `conflict_of_interest_confirmed` 'required|boolean|accepted'
  - `funds_usage_confirmed` 'required|boolean|accepted'
  - `additional_declarations` 'nullable|string'
  - `verification_type` 'required|string|in:mprv,mid_milestone,final_approval'
  - `document` 'nullable|file|mimes:pdf,doc,docx,jpg,png,gif,jpeg|max:5120'
  - `answers` 'nullable|array'
- If `{type}_notes` holds JSON with `v:1` and `fields`, the required fields must be answered inside `additional_declarations` as JSON `{v:1,answers:{<id>:{value}}}` (validateConfiguredStepAnswers :787-833).
  - Messages: 'An answer is required for this question.', 'A file is required for this question.', 'Upload a file for each required file question.'
- Refusals, each 422 `{message:'Validation failed.', errors:{verification_type:[...]}}`:
  - The flag is not set: 'This verification is not required for the milestone.' (:86-95)
  - An earlier non-template milestone is not finished: "This milestone opens once Milestone {n} is complete." (ISSUE-30, :97-102; ProgramMilestone::waitingFor :96-106 and isFinished :80-89). Finished = released, plus final approval approved when required.
  - final_approval before release: 'Final approval opens once the funds for this milestone are released.' (:104-110)
  - MPRV when the milestone status is not pending/submitted/rejected: 'MPRV can only be submitted for pending or rejected milestones. Current status: <s>' (:112-116)
  - The latest submission of the type is pending/approved/audit_requested: 'This verification already has a submission that is pending or approved.' (:118-126)
- Per-question answers for `verification_questions` of that type (:128-197):
  - `answers[i][answer]` (≤10000), `answers[i][note]` (≤1000), `answers[i][dont_have]` (bool; requires a note), `answers[i][file]` (file_upload questions only, ≤5 MB).
  - Answers to unconfigured indexes: 'Answers may only be provided for configured questions.'
  - Answer files are stored under `files/programMilestoneVerifications/{milestone_id}`.
- **There is no is_template / activation check.** Before activation the milestone is still a template, and no non-template milestones exist to block it.
- Creates the verification with decision 'pending', attempt_number incremented, and submitted_by.
  - When `RepeatedRejectionAudit::required` (≥2 rejected/modification_requested of this type, or the agreement is final_rejected; app/Service/Program/RepeatedRejectionAudit.php:31-34), `audit_status`='needed'.
  - The document is stored under `files/programMilestoneVerifications/{milestone_id}`.
- For MPRV: milestone status 'submitted', mprv_ready=false (:230-234).
- Success:
  - Normal: 201 `{message:'<Label> submitted successfully. Program owner will review.', file:{}, s3:<path|'n/a'>, data:verification}`, wrapped as `data:{file,s3,data}`. Label is MPRV, 'Mid-milestone check' or 'Final approval'. The team gets '<type>.submitted' (for example 'mprv.submitted').
  - Audit needed: 201 `{message:'<Label> submitted. It was sent back twice before, so an independent project manager will audit it.', audit_needed:true, data}`, with notifications 'verification.audit_needed' and 'verification.audit_needed_applicant'.

### GET /api/v1/programs/milestones/{milestone}/verifications (@index :21-39)
- authorizeMilestone. Returns `{verifications:[... with auditor:id,first_name,last_name,image]}`, newest first.
- The rejection reason is visible as `decision_notes`. For MPRV it is also in `program_milestones.rejection_reason`.

### PATCH /api/v1/programs/verifications/{verification}/approve (@approve :320-402)
- `application.program_owner_id !== me` gives 403 `{error:'Unauthorized'}`. This covers applicants and team members.
- Waiting for audit (decision pending and audit_status needed): 422 `{message:'This check was sent back twice, so it needs a project manager audit first. Pick a project manager.', error:'audit_needed'}`.
- Decision not in pending/audit_requested: 422 `{error:'This verification has already been <decision>'}`.
- `decision_notes` 'nullable|string'.
- Sets decision 'approved', decided_by/decided_at and the ready flag.
- **MPRV, when `canReleaseInSequence()`** (every earlier non-template milestone released; ProgramMilestone.php:64-73): milestone status 'approved', fund_release_status 'approved', approved_by and approved_at.
- final_approval: `unlockNextMilestone` (:535-560), then `ApplicationCompletion::refresh`, and 'milestone.unlocked' to the applicant.
- The applicant gets 'milestone_verification.approved'.
- Messages: 'MPRV approved. Milestone ready for disbursement.' / 'MPRV approved. Milestone remains locked until earlier milestones are completed.' / 'Final approval approved.' / 'Mid milestone approved.'

### PATCH /api/v1/programs/verifications/{verification}/reject (@reject :408-472)
- Same auth and the same audit/decided checks as approve. `decision_notes` 'required|string'.
- Decision 'rejected'; ready flag false. For MPRV: milestone status 'rejected' and `rejection_reason` = notes. The applicant gets 'milestone_verification.rejected'.
- 200 'MPRV rejected. Business owner can fix issues and resubmit.' (others: '<Type> rejected.')

### PATCH .../verifications/{verification}/request-modification (@requestModification :475-528)
- `decision_notes` 'required|string|max:2000'. Decision 'modification_requested'. For MPRV the milestone status becomes 'rejected'.
- 200 'Modification requested. The applicant can update and resubmit this verification.'

### PATCH .../verifications/{verification}/request-audit (@requestAudit :608-670)
- Owns (team allowed), else 403. Decision must be 'pending', else 422 'This verification has already been <d>'.
- `auditor_id` ['required','integer', Rule::exists('users','id')->where('user_type_id', 3)]; `decision_notes` nullable.
- Sets decision 'audit_requested', auditor_id, audit_started_at, audit_status 'pending', and **milestone status 'audit_requested'** for any check type. The auditor gets 'mprv.audit_requested'.
- 200 'Audit requested. Project Manager has been assigned.'
- Approve is allowed straight from audit_requested; no auditor report is needed.

### Project manager audit actions (optional)
- PATCH `.../verifications/{v}/pay-audit|skip-audit|cancel-audit` (ProjectManagerAuditController programPay/programSkip/programCancel). `reason` nullable max 1000.
- POST `/api/v1/pm-audits/program/{verification}/respond`: `action` 'required|in:accept,decline', `fee` 'nullable|numeric|min:0|max:10000000'.
- POST `/api/v1/pm-audits/program/{verification}/report`: `recommendation` 'required|in:approve,reject', `notes` 'required|string|min:10|max:5000'.
- These are in routes/api/v1/milestones.php:23-35.

### Unlock rules (important)
- `unlockNextMilestone` runs on completion approval and final_approval approval (MilestoneVerificationController.php:535-560).
- `ProgramMilestone::unlockNextWhenFinished` runs on the supplier callback (ProgramMilestone.php:112-129).
- Both move the next milestone from `locked` to `approved`/`approved` when **`!mprv_required || mprv_ready`**.
- `mprv_ready` is also set to true by the **pre-agreement** approval (MilestonePreAgreementController.php:215-224). So in hybrid plans every later milestone is auto-approved for release without its MPRV.
  - Its MPRV submission is then refused: 'MPRV can only be submitted for pending or rejected milestones. Current status: approved'.
  - `ApplicantMilestones` treats mprv_ready as "ready to submit MPRV" (app/Service/Pending/Scenarios/Applicant/ApplicantMilestones.php:24), which confirms the meanings conflict.

---------------------------------------------------------------------

## 5. S9: Release and disbursement

### POST /api/v1/programs/milestones/{milestone}/release-funds (programs.php:356), JSON
- Handler: ProgramDisbursementController@releaseFunds (app/Http/Controllers/Program/ProgramDisbursementController.php:403-597).
- Checks, in this order:
  1. `type` 'required|string|in:pay_from_escrow,pay_from_wallet' (:408-410). This runs before auth, so a non-owner without `type` gets 422.
  2. `program.user_id !== me`: 403 `{message:'Unauthorized.'}` (:412-414). Team members also get 403.
  3. pay_from_escrow: needs `escrow_funded` and a LiprPayment for `escrow_funded_reference` with status in ['completed','SUCCESSFUL'], else 422 'Funds not yet in escrow. Please complete payment first.' (:417-428). See 0.5 about SQLite.
  4. `fund_release_status !== 'approved'`: 422 'Milestone is not ready for fund release. Current status: <s>' (:430-434).
  5. Sequence: 422 'Earlier milestones must be completed and approved before releasing funds for this milestone.' (:436-440).
  6. Route = first link's payment_route, or 'direct_to_applicant'. direct_to_applicant without `applicant.lipr_wallet`: 422 'The applicant has no M-Pesa (LIPR) wallet set up yet, so this milestone cannot be paid to them. Ask them to set one up, or add a supplier to the milestone.' (:445-449)
  7. pay_from_wallet:
     - no organisation main account: 422 `OrganizationMainWallet::MISSING` = "Your organization wallet is not set up yet, so program payments cannot be sent. A Super Admin can set it up under Organization wallet.";
     - no program wallet: 422 'This program has no wallet yet, so funds cannot be released.';
     - balance < amount + fee: 422 'The program wallet balance (KES X) does not cover this release of KES Y plus the KES Z fee. Top up the program wallet and try again.' (:458-474)
- Inside one DB transaction (the LIPR call happens inside it, :478-554):
  - **direct_to_supplier**: `ProgramDisbursementService::disburse($milestone,$amountKes,$type,$feeKes)` (app/Service/LiprMpesa/ProgramDisbursementService.php:216-301).
    - Source wallet: Setting `platform_lipr_wallet` for escrow, or the organisation main account for wallet (MISSING otherwise).
    - Re-checks approval and sequence. Needs a program wallet ('This program has no wallet yet, so funds cannot be released.').
    - Creates a Disbursement: amount = milestone amount, fee_amount = fee for wallet (0 for escrow), wallet_id, recipient_type 'supplier', `supplier_id` = **milestone_suppliers id**, payment_method 'mpesa_mobile', currency KES, status pending, authorized_by.
    - `disburseToSupplier` (:29-67): 'Milestone supplier not found' / 'Source wallet not configured.' / validateDisbursement 'Disbursement is not in pending state' / **'Supplier is not active'** (all code 422).
    - routePayment by `supplier_directories.payment_method` (:71-111):
      - mpesa_mobile → disbursementToMobile(lipr_mobile_number ?? phone);
      - mpesa_paybill → toPaybill(paybill_number, paybill_account);
      - mpesa_till → toTill(till_number);
      - bank_transfer → toBankTransfer (dummy);
      - mpesa_lipr → toLiprWallet;
      - other → exception.
      - Null paybill or till fields cause a TypeError and a 500.
    - pay_from_wallet only: program wallet `balance −= amount + fee`, `total_disbursed += amount` at initiation (:279-283).
    - A LIPR refusal returns `{success:false,message}`, which becomes 422 with the plain-sentence message.
  - **direct_to_applicant**: `LiprW2W::send(amount, applicant.lipr_wallet, <platform_lipr_wallet | org main account>, $milestone)`.
    - Creates a Disbursement (recipient business_owner, mpesa_mobile, pending) and POSTs `/partners/v1/wallets/transfer` with resultUrl `/lipr-callback/transfer-to-supplier` and metadata.listingId = milestone id.
    - pay_from_wallet: wallet balance −= amount+fee, total_disbursed += amount; disbursement fee_amount set (:519-525).
    - Errors: 'Payer wallet not found.' / 'Receiver wallet not found.'
  - **split**: 422 'Unsupported payment route: split'.
  - Then:
    - milestone `fund_release_status` 'processing', `status` 'disbursing';
    - disbursement 'processing', payment_reference = reference;
    - two `transactions` rows (type 'program_milestone', method 'lipr', status 'settled'), one for the program owner and one for the applicant (:542-543);
    - `BalanceService::updateBalance(+amount,'lipr')` (balances plus balance_logs 'deposit' 'settled') goes to the supplier's linked account if `supplierDirectory->user` exists, **otherwise to the applicant**, even on the supplier route (:545-553).
- After commit:
  - supplier route with a directory email: email **'Your Payment Is on the Way'** (view `programs.disbursement_supplier_processing`, data recipientName/supplier_name/amount/payment_reference, **no confirm link**) to the directory email (:559-572);
  - 'disbursement.created' to the applicant and the program owner (:575-583).
- Success: 200 `{message:'Funds release initiated successfully.', reference}`, wrapped as `data:{reference}`. An exception with code 422 gives 422 `{message}`; anything else gives 500.
- **The paybill and till payout requests** (LiprPaymentService.php:68-105) use `resultUrl = <signed /lipr-callback>` (generic), have **no metadata/listingId**, and a malformed timeoutUrl (`/lipr-callback?sig=…/timeout`).
  - Paybill recipients: `[{amount, account: trim(paybill_account), businessNumber: trim(paybill_number)}]`.
  - Till recipients: `[{amount, account: till_number}]`.
  - mpesa_mobile and mpesa_lipr use `/lipr-callback/transfer-to-supplier` with listingId (:42-66, :129-148).

### POST /api/lipr-callback/transfer-to-supplier?sig=... (routes/api.php:29)
- Handler: MpesaCallbackController@callbackForProgramDisburseToSupplier (:334-454). Keyed by `metadata.listingId` (the milestone), not by reference.
- Records a LiprPayment (status lowercased, purpose 'program_milestone', payer = program_owner_id).
- Milestone already released or fund_released: run unlockNextWhenFinished, return 200 'Callback received' (no double effect) (:358-363).
- **Success** (:371-420):
  - milestone `fund_release_status` 'released', `status` 'completed', `fund_released` true;
  - `unlockNextWhenFinished`, which also opens the next milestone when this one has no final approval;
  - `ApplicationCompletion::refresh`;
  - the **latest** disbursement becomes 'completed' with disbursed_at and supplier_id;
  - no program-wallet change;
  - 'disbursement.completed' to the applicant and the team;
  - 'disbursement.supplier_confirmed', carrying `confirmation_token = sha256(disbursement.id . created_at . app.key)`, **only if `supplierDirectory->user` exists** (`user_id` set, :405-419).
- **Failure** (:423-446):
  - milestone back to 'approved'/'approved';
  - the latest disbursement becomes 'failed';
  - only on the first failure (`$firstFailure`), `updateBalanceMinus` on the credited account;
  - **the program wallet is not restored**;
  - 'disbursement.failed' (reason 'Supplier transfer failed') to the team.
- The confirm-link email view builds `config('app.api_url') . 'program/disbursements/' . $disbursement_id . '/supplier-confirm?token=' . $confirmation_token` (resources/views/programs/disbursement_supplier_confirmed.blade.php:18).
  - The default `api_url` is 'http://127.0.0.1:8000/api/' (config/app.php:33), which gives `/api/program/...` **without `/v1`**. The real route is `/api/v1/program/...`.
  - api_url must end at `/api/` for LiprCallback, so one of the two is always wrong.

### POST /api/lipr-callback?sig=... (generic, routes/api.php:24)
- MpesaCallbackController@callback (:95-129) only records or updates the LiprPayment and returns 200 'Callback received'.
- **The paybill and till supplier payouts end here, so their milestone is never released by a callback.**

### POST /api/lipr-callback/timeout: logged only, 200 'Callback received' (:88-93).

### GET /api/v1/program/disbursements/{disbursement}/supplier-confirm?token=... (public)
- Handler: ProgramDisbursementController@supplierConfirm (:73-101).
- Bad token: 403 `{message:'Invalid confirmation token'}`.
- Already confirmed: 200 `{message:'Already confirmed'}`.
- Otherwise: `supplier_confirmed`=true, 'disbursement.completed' to the program owner, 200 `{message:'Receipt confirmed successfully. Thank you!'}`.
- The token can be computed: `hash('sha256', $d->id . $d->created_at . config('app.key'))`, where `created_at` is the model's string form `Y-m-d H:i:s`.

### Manual disbursement actions (PATCH, program group)
- **/api/v1/programs/disbursements/{disbursement}/mark-completed** (@markCompleted :135-245)
  - Strict program_owner_id, else 403 `{error:'Unauthorized'}`.
  - Already completed: 200 'Disbursement already marked as completed'. Status not pending/processing: 422 'Can only complete pending or processing disbursements. Current status: <s>'.
  - Validation: `receipt_file` 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240', `referenceId` 'nullable|string|max:100'.
  - With referenceId:
    - unknown: 200 `{status:'pending'}` (wrapped data `{updated_at}`; the transaction is left open);
    - payment completed: exception → 500;
    - status ≠ 'processed': exception → 500.
    - **Do not send referenceId.**
  - Sets the disbursement completed, disbursed_at and supplier_id.
  - When no pending/processing disbursements remain: milestone released / status 'completed' / fund_released, then `ApplicationCompletion::refresh`.
  - **No next-milestone unlock and no wallet change.**
  - Notifications: 'disbursement.completed' (applicant + team) and 'milestone.funds_released' (applicant).
  - 200 `{message:'Disbursement marked as completed', data}`.
- **.../mark-failed** (@markFailed :256-324)
  - `failure_reason` 'required|string'.
  - Disbursement 'failed'; wallet `total_reserved += amount`, `total_disbursed −= amount`; balance unchanged. **The milestone is not reverted** (it stays processing/disbursing).
  - 'disbursement.failed' to the team. 200 'Disbursement marked as failed. Funds returned to reserved.'
- **.../reverse** (@reverse :330-399)
  - Only from 'completed', else 422 'Can only reverse completed disbursements. Current status: <s>'. `reversal_reason` 'required|string'.
  - Status 'reversed', failure_reason 'REVERSED: <reason>'; wallet `total_reserved += amount`, `total_disbursed −= amount`; **balance not restored**.
  - Milestone `fund_release_status` released becomes 'processing'; status and fund_released are unchanged. No LIPR call.
  - 'disbursement.reversed' to the applicant and the team. 200 'Disbursement reversed. Funds returned to wallet.'
- GET `/api/v1/programs/milestones/{milestone}/disbursement-data` (@disbursementData :42-70): authorizeMilestone. Returns `{milestone, pitch, wallet, budget_summary{milestone_amount,total_allocated,remaining_amount,item_count}}`.
- `apiResource milestones/{milestone}/disbursements` (programs.php:172): **index and store do not exist**, so they give a BadMethodCallException and a 500. show, update and destroy are empty stubs.
- The ProgramDisbursementService markCompleted/markFailed/reverse helpers (:115-188) are **never called**.
- ProgramWalletController reserve/releaseReserve (:246-293) are **not routed**.

---------------------------------------------------------------------

## 6. S10: Completion

### POST /api/v1/programs/milestones/{milestone}/completions (@store_completion :693-784), multipart
- Applicant only (strict), else 403 `{error:'Unauthorized'}`.
- Milestone status not in approved/disbursing/completed/completion_rejected: 422 `{error:'Completion can only be submitted for approved or disbursed milestones. Current status: <s>'}`.
- `fund_release_status !== 'released'`: 422 `{error:'Funds must be fully released before submitting completion. Current status: <s>'}`.
- Validation:
  - `completion_report` 'required|string'
  - `delivery_notes` 'nullable|string'
  - `proof_files` 'nullable|array'
  - `proof_files.*` 'file|max:5120'
  - plus the final_approval_notes configured fields (validateConfiguredStepAnswers on delivery_notes).
- Files go to `files/programCompletionProofs/{milestone_id}`, saved as a JSON-encoded list. attempt_number is incremented. Decision 'pending'.
- **Milestone status becomes 'completed'** and completed_at is set at submission. The team gets 'completion.submitted'.
- 201 `{message:'Completion submitted successfully. Program owner will review.', data}`.
- There is no check that a pending completion already exists: a second submission creates another row.

### GET /api/v1/programs/milestones/{milestone}/completions (@index_completions :674-691)
- program_owner_id or user_id, else 403. Returns `{data:[... ordered by attempt desc]}`. Shows `decision_notes` (the reject reason).

### PATCH /api/v1/programs/completions/{completion}/approve (@approve_completion :839-913)
- Strict program_owner_id, else 403. Decision not pending: 422 `{error:'This completion has already been <d>'}`. `decision_notes` nullable.
- Completion approved. Milestone status **'completion_approved'**, completion_approved_by and completion_approved_at.
- `unlockNextMilestone` (see 4), `ApplicationCompletion::refresh`, 'completion.approved' (+ 'milestone.unlocked').
- Message: 'Completion approved. Milestone complete! ' followed by 'All milestones complete!' / 'Next milestone unlocked.' / 'Next milestone unlocked for MPRV; funds remain locked until MPRV is approved.'

### PATCH /api/v1/programs/completions/{completion}/reject (@reject_completion :919-973)
- `decision_notes` 'required|string'. Decision 'rejected'. Milestone status 'completion_rejected'. The applicant gets 'completion.rejected' (with the reason).
- 200 'Completion rejected. Business owner can fix issues and resubmit.'

### Application completion rule (app/Service/Program/ApplicationCompletion.php:21-110)
- Applies only when the application is awarded, in_monitoring or completed.
- A milestone is finished when it is released and, if it has `final_approval_required`, either its status is completion_approved or an approved final_approval verification exists (ProgramMilestone::isFinished :80-89).
  - **Milestones without final approval are finished on release**; their completion report is optional for the status.
- All milestones finished: 'in_monitoring'.
- Then 'completed' only when every M&E checkpoint is verified (and at least one exists) or monitoring was closed.
- On 'completed': completed_at is set, 'application.completed' goes to the applicant and 'application.completed_owner' to the team.
- refresh is called by:
  - the supplier callback success;
  - markCompleted;
  - final_approval approval;
  - completion approval;
  - checkpoint verification;
  - close-monitoring.

### POST /api/v1/programs/applications/{application}/close-monitoring (MonitoringCloseController@close :20-47)
- Owns, else 403 'Unauthorized.'. `note` 'nullable|string|max:1000'.
- 422 for any of: 'Only a funded application has monitoring to close.' / 'This application is already completed.' / 'Every milestone must be paid and approved before monitoring can be closed.'
- Sets monitoring_closed_at/_by, then refresh. Message: 'Monitoring closed. The application is completed.' or "Monitoring closed with {n} checkpoint(s) not verified. The application is completed." with `data:{status, open_checkpoints}`.

### Program completion (Q-PROGDONE)
- **No code sets `programs.status = 'completed'`.**
- UpdateProgramStatus only sets 'open' and 'closed' (app/Console/Commands/UpdateProgramStatus.php:38-50).
- The overview's effectiveStatus shows 'awarded' when all rounds are finalized and an application is awarded, in_monitoring or completed (app/Http/Controllers/Program/ProgramApplicationsOverviewController.php:310-327).

---------------------------------------------------------------------

## 7. Notification and email map (this slice)

All of these use ProgramNotificationService::send, giving in-app plus email per recipient, unless the entry says "email only".

| Event | Recipients | Trigger |
|---|---|---|
| funding_plan.sent_to_applicant | applicant | PO submit-plan |
| funding_plan.submitted | ProgramTeam | applicant submit-plan |
| funding_plan.changes_requested | applicant | request-changes |
| funding_plan.activated | applicant | activate |
| agreement.message / agreement.agreed | other party / team | comment (throttled 10 min) |
| agreement.changes_requested | applicant | first agreement reject |
| verification.audit_needed(_applicant) | team / applicant | final agreement reject; audit-needed submission |
| agreement.answered | applicant | PO edits note reviews |
| mprv.submitted / mid_milestone.submitted / final_approval.submitted | team | verification store |
| milestone_verification.approved / .rejected / .modification_requested | applicant | PO decisions |
| mprv.audit_requested | auditor | request-audit |
| milestone.unlocked | applicant | final approval or completion approval with a next milestone |
| disbursement.escrow_funded | program owner | escrow callback |
| disbursement.created | applicant + program owner | release-funds (direct-pay callback also adds the supplier user) |
| "Your Payment Is on the Way" (email only, programs.disbursement_supplier_processing) | supplier directory email | release-funds, supplier route |
| disbursement.completed | applicant + team | supplier callback success, mark-completed; also the program owner on supplier-confirm |
| disbursement.supplier_confirmed (confirm link) | supplier's linked account only | supplier callback success |
| disbursement.failed | team | failure callback, mark-failed |
| disbursement.reversed | applicant + team | reverse |
| milestone.funds_released | applicant | mark-completed |
| completion.submitted / .approved / .rejected | team / applicant / applicant | completion endpoints |
| application.completed / application.completed_owner | applicant / team | refresh reaches 'completed' |
| "{orgName} has added you as a supplier" (email only, programs.supplier_welcome) | supplier email | supplier store |
| supplier.added (account) or "You Have Been Added to a Milestone" (email only, programs.supplier_added) | supplier | assign-suppliers |

---------------------------------------------------------------------

## 8. A step order that works with the current code (hero APP-001, hybrid)

1. **S7.1** PO: `POST …/applications/{A}/planning-mode {"planning_mode":"hybrid"}`.
2. **S7.2** PO: `POST …/applications/{A}/milestones/templates`, three times:
   - M1 `{title:"Equipment procurement", description, amount:380000, sequence_order:1, target_completion_date:D+170, mprv_required:true, allowed_edits:["title","description","estimated_completion_date","expected_outcomes","can_add_suppliers","can_add_budget_items"]}`;
   - M2 285000 with mprv + mid_milestone_required;
   - M3 285000 with mprv + final_approval_required and no allowed_edits.
   - Result: funding_setup_status in_progress.
   - If two MPRV files are wanted (A.9), add `verification_questions:[{type:"mprv",questions:[{question:"Quotation",type:"file_upload"},{question:"Supplier invoice",type:"file_upload"}]}]`.
3. **S7.3** PO: `POST …/supplier-directory` twice:
   - S1 `{legal_name:"Agri Equipment Kenya Ltd", phone, email, payment_method:"mpesa_paybill", mpesa_paybill_number:"400200", mpesa_paybill_account:"GL-001"}`;
   - S2 `{legal_name:"SolarWorks East Africa Ltd", phone, email, payment_method:"mpesa_till", mpesa_till_number:"5123456", mpesa_account_reference:"<required>"}`.
   - Then `POST …/milestones/{M1}/assign-suppliers {supplier_id:S1, payment_route:"direct_to_supplier", quoted_amount:380000, assignment_type:"primary"}`, the same for M2 → S2 (285000), and nothing for M3.
   - Budget items for M1: `{item_description:"Cold-chain trailers", unit_cost:150000, quantity:2, supplier_id:<M1 link id>}` and `{item_description:"Temperature sensors", unit_cost:80000, quantity:1}`.
   - NEG-17: a third item of 10000 gives 422 total_cost; deactivate a spare supplier and assign it, giving 422; a paybill supplier without an account gives 422 on mpesa_paybill_account.
4. **S7.4** Applicant comments on M1.mprv, M2.mprv, M2.mid_milestone, M3.mprv and M3.final_approval. All become 'submitted'.
5. **S7.5** PO approves M1.mprv, M2.mprv, M3.mprv and M3.final_approval (status agreed, ready flags set).
   - PO rejects M2.mid_milestone with "Provide the supplier delivery timeline." (rejected, count 1). The applicant comments (submitted). PO approves (agreed).
   - **NEG-18** on APP-003 (hybrid, M1 mprv): applicant comment → reject → applicant comment → reject (final_rejected, count 2) → applicant comment returns 200 → activate **succeeds**, unless some other required type is still unagreed.
6. PO: `POST …/milestones/submit-plan` gives 'awaiting_applicant_revision'.
7. **S7.6** Applicant: `PATCH …/milestones/templates/{M1}` as JSON `{title:"..."}` gives 200.
   - `{amount:1}` gives 403 'You are not allowed to edit: amount'.
   - Multipart (text fields only, no `document`) gives 200.
8. **S7.7** Applicant: submit-plan gives 'awaiting_owner_review'. Again gives **400**. A PATCH now gives 403 'Milestones can only be edited while the plan is being prepared or revised.'
9. **S7.8** PO: request-changes `{revision_notes:"..."}` gives 'awaiting_applicant_revision'. The applicant PATCHes and submits again ('awaiting_owner_review').
   - NEG: applicant activate gives 403. A pending agreement gives 422 (shown on another app or milestone).
   - PO activate: completed; all three milestones is_template=false and fund_release_status 'locked'; status 'pending'; awarded_amount 950000.
10. **S8.2** Applicant: `POST …/milestones/{M1}/verifications` (multipart) with `verification_type=mprv`, `conflict_of_interest_confirmed=1`, `funds_usage_confirmed=1`, `additional_declarations="Quotes from two suppliers attached."`, and `document=quotation.pdf` or `answers[0][file]`/`answers[1][file]`. Gives 201, decision pending.
11. **S8.3** PO: `PATCH …/verifications/{v}/approve` gives M1 approved/approved.
12. **S8.1 (moved here)** PO: `POST /api/v1/lipr/initiate-payment {amount:950000, acc_number:"2547…", purpose:"program_disbursement_escrow", purpose_text:"Escrow", listing_id:M1}`.
    - The simulator posts the callback to `/api/lipr-callback/disbursement-escrow?sig=…`. Result: escrow_funded, escrow_amount 950000.
    - Polling gives 'disbursing'.
13. **S9.1** PO: `POST …/milestones/{M1}/release-funds {type:"pay_from_escrow"}` gives 200 `{data:{reference}}`.
    - M1 processing/disbursing; disbursement processing; the applicant's balance is credited 380000 (S1 has no account).
    - The stub receives a paybill payout with resultUrl = generic `/lipr-callback`.
14. **S9.2** Settle M1, either way:
    - (a) PO `PATCH …/disbursements/{d}/mark-completed` (no body): M1 released. M2 stays locked, so the M2 MPRV can then be submitted and decided, which is S8.4's M2 part. Or
    - (b) The simulator posts a success to `/api/lipr-callback/transfer-to-supplier?sig=…` with `metadata.listingId=M1`: M1 released and **M2 auto-approved** (MPRV bypass).
15. **S10.1/S10.2 for M1**: completion `{completion_report:"Equipment delivered and commissioned.", proof_files[]}` gives 201, then PO approve.
    - Approving it unlocks M2 through mprv_ready, so submit M2's MPRV **before** this if S8.4 must be shown.
16. M2 and M3 follow the same pattern. M3 has no supplier and pays the applicant by W2W, so its real callback works.
    - M3 final approval: `POST verifications {verification_type:"final_approval", …}` after M3 is released, then approve.
    - The application becomes 'in_monitoring'. `close-monitoring` (or the S11 checkpoints verified) makes it 'completed'.

---------------------------------------------------------------------

## 9. MISMATCHES vs design

| Step | Expected (design) | Actual (code) | file:line |
|---|---|---|---|
| S7.1 | Enum values to be confirmed; implied 422 on a bad value | Values `locked`/`hybrid` (default locked). An invalid value returns **500** 'Something went wrong, please try again later.' because the ValidationException is caught by `catch (\Exception)`. funding_setup_status is not touched. | ProgramApplicationController.php:793-795, 814-822; migration 2025_04_03_092741…:90 |
| S7.2 | is_template=true; sum 950,000; response lists flags | is_template true, status 'pending', fund_release_status 'locked'. Flags are echoed as sent; on later reads they are 1/0 (no casts). No sum check at creation (only `≤ total_amount_requested` at activation). Date field is `target_completion_date`. The supplier_id path is broken (ModelNotFound gives 404). | ProgramMilestoneController.php:282-305, 316-320, 676-680; ProgramMilestone.php:32-36 |
| S7.3 | S2 till needs only the till number; welcome emails | `mpesa_account_reference` is **required for till**; `phone` and `email` are required for every supplier. Budget item `supplier_id` is the **milestone_suppliers link id**. Welcome email ✓; an assign email only when the supplier has no account. | SupplierDirectoryController.php:253-254, 294-299, 362-376, 1027-1041; ProgramSupplierController.php:276-279 |
| NEG-17 | 422 for items over the milestone, inactive supplier, paybill without account | ✓ all 422. Inactive gives `{success:false,message:'This supplier is deactivated…'}`; items give errors.total_cost; paybill gives errors.mpesa_paybill_account (Laravel default text) | ProgramSupplierController.php:292-295; SupplierDirectoryController.php:946-953, 279-284 |
| S7.4 | agreements `pending` | An applicant's first comment creates the agreement as **'submitted'**. 'pending' only when the PO comments first. | MilestonePreAgreementController.php:52-54 |
| S7.5 | M2.mid rejected (count 1) → `pending` → `agreed` | rejected (count 1) → **'submitted'** when the applicant responds → agreed. Approve and reject require 'submitted'. Ready flags are set on approve ✓. Activation in hybrid also needs M2.mprv, M3.mprv and M3.final_approval agreed. | MilestonePreAgreementController.php:55-61, 194-199, 215-224; ProgramMilestoneController.php:687-707 |
| NEG-18 | Second rejection final_rejected, count 2 ✓; comment → 422; activation blocked naming the milestone | final_rejected / count 2 ✓. A comment afterwards returns **200** and the status stays final_rejected. **Activation is not blocked**: final_rejected counts as settled (DECISION-8). Only the applicant's submit-plan is blocked (422 'Submit the outstanding…'). | MilestonePreAgreementController.php:46-63, 276-286; ProgramMilestoneController.php:696-699, 1055-1060 |
| S7.6 | Applicant edits; forbidden → 403 naming the field; after submit → 403 | ✓ 403 'You are not allowed to edit: amount' and 403 after submit. But the applicant can edit **only in 'awaiting_applicant_revision'**, which needs the PO's submit-plan first; in_progress gives 403 too. A multipart `document` part is a forbidden field unless 'document' is in allowed_edits (A.8 leaves it out). | ProgramMilestoneController.php:441-449, 479-502, 836-838 |
| S7.7 | awaiting_owner_review; already submitted → 422 | Status ✓. Re-submit gives **400** 'The funding plan is not awaiting applicant submission.' Submission also needs every required agreement submitted or agreed. | ProgramMilestoneController.php:841-843, 861-870 |
| S7.8 | Activation sets milestone status=approved and fund_release_status=pending | Milestone **status unchanged ('pending')**. fund_release_status = 'approved' only for the first milestone without MPRV, otherwise **'locked'** ('pending' is not an enum value). For APP-001 all three are locked. Activation does not require awaiting_owner_review. 'revision_requested' is never used; request-changes sets awaiting_applicant_revision. NEG 422 (hybrid only) ✓ and 403 ✓. awarded_amount is set at activation. | ProgramMilestoneController.php:653-655, 712-730, 936-955 |
| S7.9 | Five awardees ready for escrow | A first milestone without MPRV is 'approved' at activation, so escrow works at once. With MPRV it is locked until the MPRV is approved. | ProgramMilestoneController.php:712-716 |
| S8.1 | escrow_funded; escrow_amount = sum of all milestones; PO notified; polling `completed` | Escrow is paid through `POST /api/v1/lipr/initiate-payment` with purpose `program_disbursement_escrow` and listing_id = a **milestone**. **The callback is ignored unless that milestone is 'approved'** (for APP-001 M1 is locked until the MPRV is approved), and a later repeat is refused, so that payment is never counted. escrow_amount = **total_amount_requested** (950,000 equals the plan only because of the data). PO notified ✓. Polling gives **'disbursing'**, never 'completed'. Duplicate gives 'Callback already received' ✓. | CheckoutMpesaController.php:314-328; MpesaCallbackController.php:282-313; MpesaPollingController.php:713-731 |
| E-5 | FINDING if only the first milestone is counted | Not the first milestone: `total_amount_requested` (or the unreleased remainder once something is released). It is not a sum of milestones. | CheckoutMpesaController.php:318-323; MpesaCallbackController.php:312 |
| S8.2 | quotation and invoice PDFs plus notes | Only one `document` field (≤5 MB). A second file only through `answers[i][file]` for a configured file_upload question. The notes go in `additional_declarations`. Two `accepted` declarations are required. | MilestoneVerificationController.php:68-77, 128-197 |
| S8.3 | fund_release_status=approved; applicant notified | ✓ when every earlier milestone is released; 'milestone_verification.approved' | MilestoneVerificationController.php:357-378 |
| S8.4 | Reject M2 MPRV, resubmit, approve; M3 audit then approve; M2 and M3 approved | **Impossible at S8**: M2/M3 MPRVs are refused until the earlier milestone is finished ("This milestone opens once Milestone 1 is complete."). After M1 is released by a callback, or M1's completion is approved, **M2 is auto-approved** through the pre-agreement `mprv_ready`, and its MPRV is refused ('…Current status: approved'). The reject field is `decision_notes`. request-audit needs `auditor_id` (user_type_id 3) and sets milestone status 'audit_requested'. Approve works straight from audit_requested. | MilestoneVerificationController.php:97-116, 428-446, 549-555, 625-647; ProgramMilestone.php:112-126; MilestonePreAgreementController.php:215-224 |
| NEG-19 | MPRV before activation → 422; applicant approves → 403; approve twice → 422 | Before activation gives **201** (no activation check). Approving it before activation is dangerous: activation then resets fund_release_status to 'locked', and the milestone can never be unlocked. 403 ✓ (team members get 403 too). Twice gives 422 'This verification has already been approved' ✓ | MilestoneVerificationController.php:44-126, 324-336; ProgramMilestoneController.php:712-721 |
| S9.1 | processing; disbursement processing; fee per code; polling `disbursing` | ✓ processing/disbursing and disbursement processing. Fee = amount × (tujitume_fee% + 1.5%), **only for pay_from_wallet**, paid by the program; the supplier gets the full amount. Polling gives **'pending'** ('Processing your payment...') until a callback writes the LiprPayment. | ProgramDisbursementController.php:455-456, 519-539; MpesaPollingController.php:690-699 |
| S9.2 | released; disbursement completed; wallet reserved −amount, disbursed +amount; PO and applicant notified; supplier email with confirm link; polling `completed` | **BLOCKER for S1 (paybill) and S2 (till)**: their payout resultUrl is the generic `/lipr-callback` with no listingId, which only records the payment, so the milestone stays 'processing'. Workaround: mark-completed, or post to `/lipr-callback/transfer-to-supplier`. **total_reserved is never changed**. total_disbursed and balance move only for pay_from_wallet, at initiation; escrow releases touch no wallet. The confirm-link notice goes **only to a supplier with a linked account**, and the link misses `/v1`. Notified ✓. Polling 'completed' ✓ once released. | LiprPaymentService.php:68-105; MpesaCallbackController.php:95-129, 371-420; ProgramDisbursementService.php:279-283; disbursement_supplier_confirmed.blade.php:18; config/app.php:33 |
| S9.3 | supplier_confirmed=true; idempotent; bad token 403 | ✓ ('Receipt confirmed successfully. Thank you!' / 'Already confirmed' / 403 'Invalid confirmation token') | ProgramDisbursementController.php:73-101 |
| S9.4 | Failed → milestone approved, PO notified, retry works; reversal restores wallet totals and sets `reversed` | A failure callback (only via transfer-to-supplier) reverts the milestone ✓ and notifies the team ✓, but **does not restore the program wallet**, so a pay_from_wallet retry charges again. For the till supplier S2 a failure never reaches that handler. mark-failed does **not** revert the milestone (the retry gives 422 '…Current status: processing'). Reverse: 'reversed' ✓, but `total_reserved += amount`, `total_disbursed −= amount`, **balance not restored**; the milestone goes released → 'processing'. | MpesaCallbackController.php:423-446; ProgramDisbursementController.php:285-293, 353-368 |
| S9.5 | Duplicates: exactly one transfer and one ledger set | Duplicate success ✓: released short-circuit, one LiprPayment row per reference, transactions written at initiation. Risk: the callback is keyed by milestone, not reference, so a late failure callback after a retry fails the **retry's** disbursement and reverts the milestone. | MpesaCallbackController.php:358-368, 427-436; ProgramDisbursementController.php:542-543 |
| NEG-20 | 422 each; non-owner 403 | ✓ messages (section 5). Inactive supplier gives 422 'Supplier is not active'. Order: `type` validation runs before the owner check (a non-owner without a type gets 422). The owner check is strict `program.user_id`, so team members get 403. | ProgramDisbursementController.php:408-474; ProgramDisbursementService.php:210-212 |
| S10.1 | Completion pending (notes + files) | ✓ decision 'pending'. The field is `completion_report`; files go in `proof_files[]`. The milestone status becomes 'completed' at submission. | MilestoneVerificationController.php:718-762 |
| S10.2 | M1 `completed` and M2 unlocked; reject reason visible; after M3 the application is `completed` | On approve the milestone becomes **'completion_approved'**. M2 unlocks on approval only if it is still locked (with a supplier callback it was already unlocked at M1's release). The reason is visible as `decision_notes` ✓. After the last milestone the application becomes **'in_monitoring'**; 'completed' needs every checkpoint verified or close-monitoring. Milestones without final approval are finished on release, so completion approval is not needed for the status. | MilestoneVerificationController.php:870-881, 938-950; ApplicationCompletion.php:41-47; ProgramMilestone.php:80-89 |
| S10.3 | Program `completed` when all awardees are completed | **Nothing sets programs.status='completed'.** | UpdateProgramStatus.php:38-50; ProgramApplicationsOverviewController.php:310-327 |
| NEG-21 | 422; 403; 422 | ✓ 'Funds must be fully released before submitting completion. Current status: approved' (or the status message); 403 'Unauthorized'; 422 errors.decision_notes | MilestoneVerificationController.php:698-714, 845-847, 938-940 |
| A.8 | S2 till has only a number; allowed_edits list | Till needs `mpesa_account_reference`; suppliers need phone and email. allowed_edits strings ✓; `can_add_suppliers`/`can_add_budget_items` gate the applicant's supplier and budget calls. An applicant editing M3 (no allowed_edits) gets 403 'No editable fields available for this milestone.' | SupplierDirectoryController.php:294-299; ProgramMilestoneController.php:484-490 |
| A.9 | MPRV files quotation.pdf + supplier-invoice.pdf; M2 rejection reason; completion notes | Second file only through a configured question (see S8.2). The M2 reason goes in `decision_notes` (only possible if M2 is not auto-approved). Completion notes go in `completion_report`. | as above |
| Q-RELEASE | Per-milestone vs bulk route; does escrow count all? | Per milestone: `POST /api/v1/programs/milestones/{m}/release-funds {type}`. Alternative direct STK: initiate-payment purpose `program_milestone` (callback disbursement-direct; the supplier gets the net amount after fees). Bulk (`/api/v1/lipr-disbursement-status-bulk`, `programs/program-milestone-release-bulk`, `programs/program-milestone` Stripe) is legacy or broken. Escrow counts total_amount_requested. | CheckoutMpesaController.php:185-240, 296-313; MpesaCallbackController.php:133-264 |

---------------------------------------------------------------------

## 10. Other risks found (not tied to one design step)

1. **The mprv_ready conflation** means later milestones skip their MPRV (section 4, unlock rules). This is likely a bug.
2. Release with no supplier account credits the **applicant's** balance for a supplier payout (ProgramDisbursementController.php:545-553). The failure callback reverses it the same way.
3. LIPR calls run inside DB transactions (releaseFunds :478-554; disburse is in the same transaction). A slow stub holds locks. If the transfer succeeds and a later statement fails, the DB rolls back while the money has moved.
4. mark-completed does not run unlockNextWhenFinished, unlike the callback (ProgramDisbursementController.php:203-207).
5. requestAudit sets milestone status 'audit_requested' even for final_approval checks, and approving that check does not reset it (MilestoneVerificationController.php:646, 358-363).
6. assign-suppliers accepts any directory entry, with no ownership check (SupplierDirectoryController.php:929). The old `milestones/{m}/suppliers` index has no auth.
7. Disbursements index/store give 500. Verification show/update/destroy are empty-body 200 stubs. Deal-room show has a route parameter mismatch (likely broken).
8. Bank-transfer payouts send hardcoded dummy recipient data as `to_till` (LiprPaymentService.php:107-127). Paybill and till timeoutUrls are malformed. Null paybill or till fields give a TypeError and a 500.
9. The disbursement `payment_method` is always 'mpesa_mobile' (ProgramDisbursementService.php:264). Reports cannot tell paybill from till.
10. AwardedApplicationList maps awaiting_* setup statuses to not_started in its SQL (app/Service/Program/AwardedApplicationList.php:29). The deal-room list status may look wrong during S7.
11. Escrow `pay_from_escrow` matches the status case-sensitively on SQLite (see 0.5).
