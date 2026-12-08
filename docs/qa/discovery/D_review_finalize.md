# D: Round review, AI pipeline, scoring, finalize, reviewer payments

Scope: S5.1 to S5.7, NEG-13, NEG-14, S6.1, E-4, NEG-15, S6.2, NEG-16, S13.1, S13.5, E-7, S13.8 and Appendix A.7. E-6 notes are included too.
Source of truth: the working tree at `d:\Projects\Tujitume Split\tujitume-api` on 2026-12-06. Every path is relative to the repo root. Line numbers come from the current working tree.
No repo files were changed while writing this.

---------------------------------------------------------------------------------------------------

## 0. Rules that apply to every endpoint below

**Routing**
- All program endpoints live under `/api/v1/programs/...`.
- `routes/api.php:53` opens `prefix('v1')`. Line 64 adds the group `auth:sanctum, extend-token, throttle:api, format.dates`. Line 87 requires `routes/api/v1/programs.php`, whose group is `prefix('/programs')->middleware(['program','program.response'])`.
- LIPR callbacks have no `v1`: `/api/lipr-callback/...` (`routes/api.php:23-51`, middleware `lipr.callback`).
- A request with no token gets 401 from Sanctum.

**`program` middleware** (`app/Http/Middleware/Api/ProgramMiddleware.php`)
- A user of type 4 whose KYC is not verified gets 403 "KYC verification is required to access program functionality."
- It then runs `OrganizationPermission::check` (`app/Service/Organization/OrganizationPermission.php`).
- Role abilities (lines 31-38):
  - owner and super_admin: `*`
  - editor: view, create, edit, review
  - viewer: view
  - internal_reviewer: view, review
  - none: nothing
- A user with no organization role passes through. That covers applicants and external reviewers of type 6.
- Which ability each route needs (lines 180-210):
  - REVIEW_ROUTES (lines 78-86) need `review`: `applications/{application}/scores`, `rounds/{round}/reviewers/accept`, `rounds/{round}/reviewers/decline`, `rounds/{round}/applications/{application}/start-review`, `applications/{application}/ai-review/findings`, `ai-findings/{finding}`, `reviewer-orders/{order}/deliver`.
  - Any DELETE needs `delete`.
  - Other GETs need `view`.
  - Any other POST or PATCH needs `edit`, or `create` when the last path segment contains create or store.
- A denied request gets 403 `{"success":false,"code":"forbidden","message":"Your role doesn't allow this action.","error":"Your role doesn't allow this action."}`.
- **Consequence:** internal reviewers A and B must be organization members with role `editor` or `internal_reviewer`. A `viewer` gets this 403 on accept, start-review, scores and deliver.

**`program.response` middleware** (`app/Http/Middleware/Api/StandardizeProgramMutationResponse.php:18-53`)
- It only touches POST, PUT, PATCH and DELETE JSON responses that have no `success` key. GET responses are passed through raw.
- Status 400 or higher becomes `{"success":false,"message": <message ?? error ?? "Request failed.">,"errors": <errors ?? error ?? null>}`.
  - **Every other key is dropped.** That includes `required`, `available`, `shortfall`, `tie`, `participation` and `undecided_applications`.
- Status below 400 becomes `{"success":true,"message": <message ?? error ?? "Request completed.">,"data": X}`.
  - Remove `message` and `status` first. If `data` is then the only key left, X is that `data` value. Otherwise X is the whole remaining object, or null.
- A thrown ValidationException becomes 422 `{"success":false,"message":"Validation failed.","errors":{field:[msg,...]}}`.
- Example: a controller returns `{"error":"Unauthorized"}` with 403 on a POST. The client receives `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`.

**Who counts as owner** (`app/Service/Program/ProgramAccess.php:37-53`, `ProgramAccess::owns`)
- `program.user_id` equals the caller.
- Or the caller is a type-4 user in the program's organization who is the organization owner, or whose role is one of `super_admin`, `super-admin`, `admin`, `editor` or `viewer`.
- Some endpoints use the stricter test `program.user_id === auth id` instead. Each place is flagged below.

**Emails and in-app notifications**
- `ProgramNotificationService::send` (line 44) calls `EmailService::send`, which calls `Mail::send($view, ...)` with a raw view, not a Mailable.
  - `Mail::fake()` does **not** capture these.
  - Use the `array` mailer and read `app('mailer')->getSymfonyTransport()->messages()`. This pattern is used in `tests/Feature/Programs/Rounds/RoundFinalizationTest.php`.
- In-app notifications are rows in the `notifications` table:
  - columns `receiver_id`, `text`, `link`, `type='program'`;
  - `text` is `"{title}\n{message}"`.
- The AI system user never receives notifications.

**Test environment** (`phpunit.xml`)
- sqlite `:memory:`, QUEUE `sync`, MAIL `array`, CACHE `array`.
- `ProgramTestCase` provides:
  - an org owner of type 4 with verified KYC and a gold subscription;
  - an applicant of type 1 and a reviewer of type 6;
  - a published program with wallet balance 100000;
  - a published manual round 1 and one submitted application.

**External calls the harness must stub (all reached in this slice)**
1. **LLM.** Use `app()->instance('ai_review.client.groq', $fake)`. `ProviderRouter::make` uses the bound instance. A ready-made fake is `tests/Feature/Programs/AiReview/FakeLlmClient.php`; see section 3.10.
2. **LIPR W2W.** Use `app()->instance(\App\Service\LiprMpesa\LiprW2W::class, $mock)`.
   - Without it, `sendReviewerPayment` runs `LiprAuthService::authorize()` and a raw curl `POST {services.lipr.base_path}/partners/v1/wallets/transfer` (`app/Service/LiprMpesa/LiprW2W.php:131-191`).
   - Example of the binding: `tests/Feature/Programs/StartReviewPayoutTest.php:70-73`.
3. **CurrencyConverter.** `MpesaCallbackController::callbackForReviewerPayment` (`app/Http/Controllers/Mpesa/MpesaCallbackController.php:458-468`) method-injects it and calls `KesToUsd()`. That does a **live curl to `https://api.frankfurter.dev/v2/rates?base=KES`** (`app/Service/Balance/CurrencyConverter.php:7-45`).
   - On a curl error it returns the error *string*. `$kesToUsd * $amount` then throws a TypeError, which is not caught by `catch (\Exception)`, so the request returns 500.
   - Bind the same fake the repo uses elsewhere (`tests/Feature/Business/BusinessAuditFeeTest.php:24`):
     `app()->instance(CurrencyConverter::class, new class extends CurrencyConverter { public function __construct() {} public function UsdToKes() { return 130; } public function KesToUsd() { return 1 / 130; } });`
4. **Storage.** `DocumentExtractor` reads every uploaded file from `Storage::disk('s3')` (`app/Service/AiReview/DocumentExtractor.php:29`). Use `Storage::fake('s3')` and store the R2 uploads there.

---------------------------------------------------------------------------------------------------

## 1. Reviewer assignment (S5.1, S13.8)

### 1.1 Storage
- **`round_reviewers` pivot** (migration `2026_02_27_064842_create_round_reviewers_table.php`):
  - columns: `reviewer_type` (internal or external), `max_apps_assigned`, `assigned_percentage`, `expertise_tags` (json), `reviewer_fee`, `fee_type`, `fee_currency`, `acceptance_status`, `accepted_at`, `queue_position`, `review_started_at`.
  - `fee_currency` is ENUM('kes','usd') with default 'kes' (line 32).
- **`reviewer_orders`** (`app/Models/ReviewerOrder.php`, migration `2026_09_01_000000`): one `round_review` order per pivot row.
  - work_status: pending, assigned, in_progress, delivered, modification_requested, approved, rejected.
  - payment_status: unpaid, pending, leg1_processing, completed, failed.
  - currency: KES or USD.
- **`reviewer_application_assignments`** has `unique(round_id, application_id)` (migration `2026_09_07_030534`).
  - **This means exactly one reviewer per application per round.** Several scores on one application can only come from the owner scoring as well (section 5).
  - status: unassigned, assigned, in_review, completed.
  - Model hooks: `creating` fills `reviewer_order_id`; `created` and `deleted` call `refreshRoundReviewFee`.

### 1.2 POST /api/v1/programs/rounds/{round}/reviewers → `RoundReviewerController@store`
Location: `app/Http/Controllers/Program/Rounds/RoundReviewerController.php:109`. Route: `routes/api/v1/programs.php:261` (`apiResource(...)->shallow()`).

**Authorization and early checks**
- Not owner by `ProgramAccess::owns`: 403 `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`.
- Round has `assignment_type === 'owner_only'` (which ai_only rounds force): 422 "Only the owner reviews this round, so no Business Coaches can be assigned."

**Validation, verbatim** (lines 928-941)
```
'order_type' => 'required|in:round_review',
'reviewer_type' => 'required|in:internal,external,third_party',
'user_id' => 'required|exists:users,id',
'max_apps_assigned' => 'nullable|integer|min:1',
'assigned_percentage' => 'nullable|integer|min:1|max:100',
'expertise_tags' => 'nullable|array',
'reviewer_fee' => 'nullable|numeric|min:0',
'fee_type' => 'nullable|in:flat,per_application',
'fee_currency' => 'nullable|string|max:10',
'reviewer_payment_basis' => 'nullable|in:per_application,flat_round_fee',
'minimum_apps_to_get_paid' => 'nullable|integer|min:1',
'reviewer_payment_max_applications' => 'nullable|integer|min:1',
```

**Derived rules** (lines 943-1041)
- **Self-assignment** (`user_id` equals the caller): fee is 0, no minimum, the pivot is accepted at once, and no notification is sent.
- **fee_type**: `per_application` when `reviewer_payment_basis=per_application`; `flat` when `flat_round_fee`; otherwise `fee_type ?? 'flat'`.
- **minimum** = `minimum_apps_to_get_paid ?? reviewer_payment_max_applications`.
- **Missing minimum**: applies when the reviewer is not self, and either (`reviewer_payment_enabled` is truthy or `reviewer_fee` > 0) or `reviewer_type` is third_party.
  - flat: 422 with `errors.minimum_apps_to_get_paid` = ["Set the minimum number of applications the reviewer must score to qualify for the flat round fee."]
  - per_application: the minimum defaults to 1.
- **Minimum above `max_apps_assigned`**: 422 `minimum_apps_to_get_paid` ["The minimum paid application count cannot exceed the reviewer assignment limit."]
- **third_party**:
  - fee of 0 or less: "A third-party provider is paid for their work. Set a fee greater than zero."
  - user not type 3 or not in the organization's provider list: "Add this service provider to your list in Reviewer Management first."
  - duplicate: "This provider is already assigned to this round"
- **internal**:
  - fee_type is forced to flat;
  - revoked organization role: "This reviewer is deactivated. Activate them from Reviewer Management first.";
  - duplicate: "Reviewer already assigned to this round".
- **external duplicate**: not checked. It hits the pivot unique key and returns 500 `{"success":false,"message":"Something went wrong.","errors":null}`.
- **Percentages** (manual method only, line 1027): if the existing total plus the new value exceeds 100, 422 "Total assigned percentage would exceed 100%. Currently {X}% assigned."
  - **Percentages are never used for distribution anywhere in the code.**

**Side effects**
- **Pivot row** (lines 1043-1059):
  - reviewer_type is 'internal' or 'external' (third_party is stored as external);
  - reviewer_fee is 0 for internal or self, otherwise the request fee;
  - `fee_currency` = request `fee_currency` ?? `program.currency` ?? `config('app.currency','KES')`;
  - acceptance_status is 'pending' (or 'accepted' for self).
  - **SQLite risk:** an enum on SQLite becomes a case-sensitive CHECK constraint. 'KES' or 'USD', including the default taken from `program.currency`, fails it and the request returns 500. MySQL accepts any case. **The harness should send `"fee_currency":"kes"` or `"usd"` in lower case.**
- **ReviewerOrder** (lines 1061-1085):
  - order_type 'round_review';
  - `fee_amount` is 0 for self, internal or per_application, otherwise the pivot `reviewer_fee`;
  - fee_type and `minimum_apps_to_get_paid` as derived above;
  - work_status 'assigned', acceptance_status 'pending', payment_status 'unpaid';
  - `deadline` = round `close_date`;
  - **`currency` is hard-coded to 'KES'**, whatever `fee_currency` says.
- **Notification** `round.scoring_assigned` to the reviewer (not for self). It carries `proposed_fee` (0 for internal) and `fee_currency`.

**Response**
- 201 `{"success":true,"message":"Business Coach assigned successfully","data":{"user_id","name","image","reviewer_type","max_apps_assigned","acceptance_status"}}`.
- `reviewer_type` is 'third_party' when the user is type 3.

### 1.3 GET /api/v1/programs/rounds/{round}/reviewers → `@index`
Location: line 31.
- Not owner: 403 `{"error":"Unauthorized"}` (raw, since it is a GET).
- 200 `{"data":[{"user_id","name","email","image","reviewer_type","max_apps_assigned","minimum_apps_to_get_paid","reviewer_fee","fee_type","fee_currency","reviewer_payment_basis","acceptance_status","expertise_tags"}]}`.

### 1.4 POST /api/v1/programs/rounds/{round}/reviewers/accept → `@accept`
Location: line 250; route line 265. No body. Needs the `review` ability.

**Errors**
- Caller not on the round: 404 → `{"success":false,"message":"You are not assigned to this round","errors":"You are not assigned to this round"}`.
- Already accepted: 422 "Already accepted".
- Any other status that is not pending: 422 "This assignment is no longer awaiting a response."
- **The round's status is not checked.** Accepting a draft or unpublished round works.

**Inside one transaction**
1. `queue_position` = number of accepted reviewers + 1.
2. Pivot set to accepted with `accepted_at`.
3. The order's acceptance_status set to accepted. A missing order throws RuntimeException and returns 500 "Something went wrong."
4. `assignApplicationsToReviewer` runs (section 1.8).
5. `refreshRoundReviewFee()` runs on every round_review order in the round.
6. Wallet check:
   - required = sum of `fee_amount` over accepted orders whose payment is not completed;
   - available = program wallet balance;
   - no currency conversion.
   - If short, `reviewer.accepted_insufficient_funds` goes to the owner. This does **not** block the accept.

**After commit**
- `round.scoring_assigned` (with `assignment:'total'`) goes to each coach whose set of applications changed: "You now have N application(s) to review in {round} of {program}. Open Applications to see them."
- Then `reviewer.accepted` goes to the owner.

**Response**: 200 `{"success":true,"message":"Assignment accepted.","data":{"queue_position":N}}`.

### 1.5 POST /api/v1/programs/rounds/{round}/reviewers/decline → `@decline`
Location: line 352; route line 266.
- Not on the round: 404 "Not assigned to this round".
- Not pending (including already accepted): 422 "This assignment is no longer awaiting a response."
- Effects: pivot and order acceptance_status set to 'declined'; `reviewer.declined` sent to the owner.
- Response: 200 `{"success":true,"message":"Assignment declined.","data":null}`.

### 1.6 POST /api/v1/programs/rounds/{round}/reviewers/{reviewer}/assign-applications → `@assignApplications` (manual method only)
Location: line 398; route line 267. `{reviewer}` is a users.id.

**Errors, in order**
- Not owner: 403 "Unauthorized".
- `assignment_method !== 'manual'`: 422 "Manual application assignment is only available in manual assignment method."
- Round not published: 422.
  - finalized: "This round is finalized, so applications can no longer be assigned to Business Coaches. Assigning is only possible while the round is open."
  - draft: "This round is not published yet. Publish it first, then you can assign applications to Business Coaches."
  - anything else: "Applications can only be assigned to Business Coaches while the round is open. This round is {status}."

**Validation**
```
'application_ids'   => 'required|array|min:1',
'application_ids.*' => 'integer|exists:program_applications,id',
```

**Further checks**
- No pivot for that user: 422 "The selected user is not a Business Coach for this round."
- Pivot not accepted: 422 "The Business Coach must accept the request before applications can be assigned."
- Any id whose `current_round_id` is not this round: 422 "Each application must belong to this round."
- Application already scored, advanced or not_selected: RuntimeException, which returns 500 "Something went wrong."
- Application already held by **another** reviewer: unique key violation, which returns 500.

**Effects**
- An order is created if none exists or the existing one is approved.
- An assignment row is created per application (status assigned).
- Application `round_status='assigned'`; `assigned_reviewer_id` is set if it was empty.
- `refreshRoundReviewFee()` runs on all orders.
- `round.scoring_assigned` (with `assignment:'applications'`, `max_apps:n`) goes to the reviewer.

**Response**: 200 `{"success":true,"message":"{n} application(s) assigned to the Business Coach.","data":{"assigned":n}}`.

**Note:** each call assigns to **one** reviewer. S13.8's "one direct call" for A=4 and B=3 needs **two** calls, one per reviewer.

### 1.7 DELETE /api/v1/programs/rounds/{round}/applications/{application}/assignment → `@unassignApplication`
Location: line 541; route line 268. Needs the `delete` ability.

**Errors**
- Not owner: 403 "Unauthorized".
- Round finalized: 422 "This round is finalized, so assignments can no longer be changed."
- Application not current in this round: 422 "This application is not in this round."
- No assignment: 404 "This application is not assigned to a Business Coach."
- Any score exists, or the assignment is completed: 422 "A Business Coach has already scored this application, so it can no longer be taken back."

**Effects**
- Assignments are deleted.
- round_status goes from assigned or under_review back to 'submitted'; `assigned_reviewer_id` becomes null.
- Fees are refreshed.
- Each affected reviewer gets in-app text "Application taken back\nAn application in {round} of {program} was taken off your list. Open Applications to see what is left."

**Response**: 200 "The application is no longer assigned to a Business Coach."

### 1.8 Automatic distribution: `assignApplicationsToReviewer` (lines 765-807). It runs ONLY inside accept (1.4).
- **manual** method: does nothing.
- **Which applications are dealt**: `current_round_id = round` and `round_status IN ('draft','submitted','under_review')`, with no ordering, so database order applies.
  - Draft R2 applications (advanced but not yet submitted) **are** included.
  - 'assigned' is excluded.
- **Reviewers**: the accepted pivots, ordered by `queue_position` (the order in which they accepted).
- **round_robin** (`assignRoundRobin`, line 828): the reviewer who just accepted takes **every** application not yet assigned.
  - With `match_expertise` on, only the ones that match their tags, or that match nobody.
  - Later reviewers only get what is still unassigned.
- **load_balanced** (`assignLoadBalanced`, lines 862-921):
  1. Deletes **all** assignments in the round with status 'assigned' (not started).
  2. Re-deals every application that is not started.
  3. With `match_expertise` off (default false, migration `2026_11_26_000501`): chunk size = `ceil(n/k)`, and reviewer number i (by acceptance order) gets chunk i.
  4. With `match_expertise` on: each application goes to the least-loaded reviewer whose tags fit it, or to everyone if nobody fits. Load counts only in_review and completed work, plus what this loop deals. Ties go to acceptance order.
- **`max_apps_assigned` caps are ignored by both methods.**
- **Neither method sets the application's `round_status` to 'assigned'** (manual assignment does). It only sets `assigned_reviewer_id`.
- **S5.1 worked example** (7 applications in R2; A, B and C accept in that order; match_expertise off):
  - after A accepts: A=7;
  - after B accepts: chunk 4, so A=4, B=3;
  - after C accepts: chunk 3, so **A=3, B=3, C=1**.
  - The cap of 2 for C is not the constraint here. The 3/3/1 split is the chunking.
  - With `match_expertise=true` and either all reviewers fitting or none fitting: **A=3, B=2, C=2**, still with no cap check.
- **Timing is critical.** Nothing else ever assigns R2 applications:
  - R2 submit (`ProgramRoundController@submitRound`, `ProgramRoundController.php:1814`): no assignment.
  - R2 publish (`ApplicationRoundProgressController@publish`, line 270): no assignment.
  - Accepting an application into R2 (`ProgramApplicationController@accept`, line 623): no assignment.
  - Reviewers who accepted **before** the 7 applications entered R2 never receive them.
  - Load-balanced has no way to re-deal except another reviewer accepting.

### 1.9 New first-round applications
- `ProgramApplicationController.php:512` runs inside `store_application`, at submission time, for the application's current round, which is the first round.
- It calls `autoAssignNewApplication` (line 1032), but only when `assignment_type !== 'owner_only'` and the method is round_robin or load_balanced.
- It picks the least-loaded accepted reviewer (by total assignment count, ties by queue position), filtered by expertise if that is on.
- It ignores caps, sets `round_status='assigned'`, and sends `round.scoring_assigned` with `max_apps:1`.
- Knocked-out applications are skipped.

### 1.10 Reviewer list endpoints (GET, raw JSON)
These return the paged ReviewerLists shape when `page`/`per_page`, `export`, `search`, `filters` or `sort` is passed (`app/Service/Program/ReviewerLists.php:64`).
- **`GET /api/v1/programs/rounds/{round}/my-applications`** → `@myAssignedApplications` (line 732; route 270).
  - Returns `{"data":[ assignment row + "round":{...,"program":{...}} + "application":{..., "program", "currentRound", "roundAnswers"(this round), "roundDocuments"(this round), "scores"(mine, this round)} ]}`.
  - Assignment row fields: id, round_id, reviewer_id, reviewer_order_id, application_id, status, assigned_at, started_at, completed_at.
- **`GET /api/v1/programs/reviewer/assigned-rounds`** → `@rounds` (line 702; route 259).
  - Returns `{"rounds":[round + program + questions + applications(round_status in pending, assigned, submitted, under_review, scored) + roundAnswers + roundDocuments + scores(mine)]}`.
  - **It lists ALL of the round's applications, not only the ones assigned to this reviewer.**
- **`GET /api/v1/programs/reviewer/assigned-requests`** → `@myAssignedRequests` (line 187; route 273).
  - Returns `{"assignment_requests":[RoundReviewer + programRound.program + reviewerOrder]}`.
- **`GET /api/v1/programs/reviewer/assignment-counts`** → `@assignmentCounts` (line 208; route 274).
  - Returns `{"pending_requests","to_review","not_started","in_review","completed","reviewed","awaiting","assigned_checkpoints","total"}`.

---------------------------------------------------------------------------------------------------

## 2. POST /api/v1/programs/rounds/{round}/applications/{application}/start-review → `RoundReviewerController@startReview` (S5.5, NEG-13)
Location: line 614; route line 269. No body. Needs the `review` ability.

**Checks, in order**
1. `round.isAiOnly()`: 422 "This round is reviewed by AI only. There is nothing for a Business Coach to start."
2. No assignment for (round, application, caller): 403 "This application is not assigned to you".
3. `RoundParticipation::for(app, round)['submitted']` is false: 422 "This applicant has not submitted {round_name} yet. You can start the review once they submit."
   - Round 2 and later need a history `submitted_at`, a submitted-type round_status, or a moved-on outcome.
4. Pivot missing or not accepted: 422 "Accept the round assignment before starting review."
5. Assignment status 'completed': 422 "Already reviewed".
6. **Wallet check** (`checkWalletFundsForReviewers`, lines 1103-1124). **Skipped for `reviewer_type === 'internal'`.**
   - required = sum of `fee_amount` over round_review orders that are accepted, not completed in payment, and not rejected in work.
   - available = `program.wallet.balance`. **There is no USD to KES conversion.** The order currency is always 'KES'.
   - If short: `reviewer.accepted_insufficient_funds` goes to the owner (with currency = program currency), then the controller returns 422 `{"error":"Insufficient program wallet funds to cover reviewer fees, program owner notified .","required":R,"available":A,"shortfall":S}`.
   - **After the middleware the client only sees** `{"success":false,"message":"Insufficient program wallet funds to cover reviewer fees, program owner notified .","errors":"Insufficient program wallet funds to cover reviewer fees, program owner notified ."}`. The three numbers are gone.
   - There is no LIPR wallet check (comments at lines 625-626 and DECISION-2 at 648-649).

**Effects on success**
- Assignment becomes `in_review` with `started_at`.
- **The order's `work_status` is set to `in_progress` with no condition.** That also overwrites delivered or modification_requested if a reviewer starts another application later.
- Pivot `review_started_at` is set if it was null.

**Response**: 200 `{"success":true,"message":"Review started.","data":{assignment row}}`.

**Note:** start-review is **not** required before scoring. `ApplicationScoreController` does not check it.

---------------------------------------------------------------------------------------------------

## 3. AI review pipeline (S5.2, S5.4, S13.1, S13.5, E-6)

### 3.1 When a review is dispatched
`AiReviewDispatcher::safely` (`app/Service/AiReview/AiReviewDispatcher.php:18`) or `dispatchFor` (line 29) is called from:
- `ProgramApplicationController` store, around line 527 (first-round application);
- `ProgramRoundController@submitRound`, line 1885 (R2 submit);
- `AiReviewController` rerun, resume and rerun-attention;
- `ai-reviews:sweep` and `ai-reviews:work`.

Conditions:
- `round.usesAi()` (review_method ai_assisted or ai_only);
- `config('ai_review.enabled')`;
- round not finalized;
- application is not "automated". Automated means the generator emails `testuser\d*@example\d*.com` (`app/Service/Misc/AutomatedAccounts.php:22-29`). `@flow.test` is fine.

Steps:
- Older reviews are marked `stale` when `ReviewInputBuilder::quickHash` changes. The hash covers answers, files, questions, `ai_review_config`, `scoring_criteria`, `review_method` and `prompt_version`.
- Then `firstOrCreate(application, round, input_hash)` with status `queued` and `mode` = review_method.
- If the round is stopped (`ai_review_paused_at`), the review stays `queued`.
- Otherwise:
  - `BackgroundWork::needed()` (`app/Service/AiReview/BackgroundWork.php:39-42`) is true only when the queue is sync and **not** running unit tests. In that case it spawns `ai-reviews:work {round}`.
  - Otherwise it dispatches `RunApplicationAiReviewJob`.

### 3.2 Job
`app/Jobs/RunApplicationAiReviewJob.php`:
- ShouldQueue and ShouldBeUnique, with `uniqueId` = `ai-review-{id}`;
- queue = `config('ai_review.queue')`, from env AI_REVIEW_QUEUE, default 'ai-review';
- tries 0, timeout 240, retryUntil +2 days;
- calls `release(seconds)` when the runner asks for it.

With the **sync** queue (tests), the job runs inline inside the HTTP request that triggered it (for example the R2 submit). A `release()` on a SyncJob does **not** re-run it. The review simply stays `queued` until `ai-reviews:sweep` or `ai-reviews:work` runs.

### 3.3 Input (`app/Service/AiReview/ReviewInputBuilder.php`)
- **Questions**: the round's custom questions, excluding knockout ones, ordered by display_order.
- **Answers**:
  - text answers are trimmed to `max_answer_chars` (4000);
  - each becomes source `{type:'answer', id: <application_round_responses.id>, label: <question text>}`.
- **Documents**:
  - files attached to answers (source_type `answer_file`, id = response id, label and declared type = **question text**);
  - `round_required_documents` (source_type `round_document`, label = original_filename or document_type, declared type = document_type);
  - at most `min(config max_documents_per_application = 8, round.ai_review_config.document_rules.max_documents ?? 100)`; anything over gets the issue "Document not read (limit of {max} documents per application): {label}".
- **Extraction** (`DocumentExtractor::extract`, line 21):
  - **Exclusion check:**
    - `isExcluded(declaredType)` or `isExcluded(label)` uses the slug of the text plus `str_contains` against `excluded_document_types`, which defaults to `id,national_id,passport,kyc,tax_pin,identity,id_document` (`config/ai_review.php:57`).
    - **Any label or question text whose slug contains "id" is excluded.** Examples: "Provide…" (prov**id**e), "evidence", "guidelines", "video", "Kidogo".
    - The result is status `excluded` with "Identity or verification documents are never read by AI." **Avoid "id" in R2 upload question texts, document types and file names.**
  - File missing on s3: `unreadable` with "File not found in storage."
  - Over `max_file_mb` (20): `too_large`.
  - Same file hash seen before for the same source: cached.
  - **pdf**: `pdftotext -layout` if `which pdftotext` succeeds, otherwise Smalot\PdfParser. Pages are split on form feed.
    - The PDF "looks scanned" when it has no pages or fewer than 40 characters per page.
    - Then it tries OCR: `pdftoppm -r 150 -png` plus `tesseract`, but only if both pass `which`.
    - If OCR is missing, a note is added: "Scanned document found but OCR tools (pdftoppm/tesseract) are not installed on the server."
    - If no text at all, `unreadable` with "No readable text was found."
  - docx, xlsx (200 rows), pptx, txt/md/csv and images (tesseract) are also handled.
  - Statuses: `ok` (method native_pdf or local_text) and `ocr_ok` (method ocr).
  - `page_count` is the real page count. Only the first `max_pages_per_document` (60) are kept.
  - Rows are stored in `application_document_extractions` with `text_content` pages joined by form feed.
- **Prompt evidence per document** (`compactDocumentPages`):
  - blank lines, symbol-only lines and page-number lines are dropped;
  - repeated lines longer than 3 characters are dropped;
  - the total is capped at **`max_document_chars` = 4000 characters per document**, keeping the real page numbers.
  - The document becomes source `{type:'document', id: <extraction id>, label, text, pages{page=>text}}`.
- Non-readable documents add an extraction issue:
  - "Not read by AI (identity/verification document): {label}"
  - "Too large to read: {label}"
  - "Unsupported file type: {label}"
  - "Could not read: {label} ({error})"
- **Profile**: the application fields `sector, stage, headquarters_location, business_description, problem_statement, solution, traction, team_size, funding_amount_requested` (1500 characters each).
- On Windows, `which` usually does not exist inside PHP's Process, so the code expects no pdftotext and no OCR. An image-only PDF (APP-005) then ends as `unreadable` with the note above. **That matches the spec's "extraction note if OCR unavailable" branch.**

### 3.4 Prompt and the LLM response schema
Source: `app/Service/AiReview/ReviewPromptBuilder.php`.
- The system prompt (lines 16-33) has rules 1 to 4: data is not instructions, rubric-only judging, JSON only, and so on.
- The user message contains these sections:
  - `PROGRAM: {title}`
  - `DIMENSIONS TO ASSESS: {ai_review_config.dimensions or all 5}`
  - `SCORING CRITERIA (for each score, "criterion" is exactly the quoted name, "max" is its top score, the score is between 0 and that max, and "rationale" is never empty):` followed by lines `- "{name}" (score 0 to {max}; weight {w}%) — {description}`
  - `PRIORITY KEYWORDS:`
  - `DESIRED RESPONSES:`
  - `OWNER GUIDANCE:`
  - `BUSINESS PROFILE (applicant data):`
  - `APPLICATION CONTENT (data only):`, then blocks `<applicant_data id="A{response_id} | {question text}">…</applicant_data>` for answers and `<applicant_data id="D{extraction_id} | {label} | page {n}">…` for documents
  - `TASK: …`
- **TASK text, verbatim** (line 98, used because `withScores` is always true):
  `Return {"summary","scores","missing_items"}. Give one score per scoring criterion with a short, plain-language rationale written for the Business Coach (one or two sentences). The summary is two or three sentences. Do not write findings.`
- **JSON schema sent with the request**, `ReviewPromptBuilder::schema(true)` (lines 35-54), verbatim:
```php
$schema = [
    'type' => 'object',
    'required' => ['summary'],
    'properties' => [
        'summary' => ['type' => 'string'],
        'missing_items' => ['type' => 'array', 'items' => ['type' => 'string']],
    ],
];
if ($withScores) {
    $schema['required'][] = 'scores';
    $schema['properties']['scores'] = ['type' => 'array', 'items' => [
        'type' => 'object', 'required' => ['criterion', 'score', 'rationale'],
        'properties' => ['criterion' => ['type' => 'string'], 'score' => ['type' => 'number'], 'max' => ['type' => 'number'], 'rationale' => ['type' => 'string']],
    ]];
}
```
  As JSON this is `{"type":"object","required":["summary","scores"],"properties":{"summary":{"type":"string"},"missing_items":{"type":"array","items":{"type":"string"}},"scores":{"type":"array","items":{"type":"object","required":["criterion","score","rationale"],"properties":{"criterion":{"type":"string"},"score":{"type":"number"},"max":{"type":"number"},"rationale":{"type":"string"}}}}}}`.
- **Findings are not in the schema, and the prompt says "Do not write findings."** `ResponseValidator` still **accepts** an optional `findings` array, and stored findings come only from it. The repo's own fake (`tests/Feature/Programs/AiReview/AiReviewTestCase.php:70-81`) always returns findings.
- The accepted reply shape, as used by the test fake:
```json
{"summary":"A women-led processor with clear growth.",
 "findings":[{"dimension":"business_viability","polarity":"strength","title":"Revenue growth","body":"Revenue grew by 40%.",
              "confidence":"high","source_type":"answer","source_id":<response id>,"quote":"women-led maize processing company"}],
 "scores":[{"criterion":"Impact","score":8,"rationale":"Serves 200 farmers"},{"criterion":"Viability","score":7,"rationale":"Growing revenue"}],
 "missing_items":[]}
```
  For a document finding use `"source_type":"document","source_id":<extraction id>,"page":<n>`.
- Long input is map-reduced. The map prompt is `ReviewPromptBuilder::map` (line 107) and returns `{"facts":[{"fact","page","quote"}]}`. In tests `context_tokens=200000`, so this does not happen.

### 3.5 Validation, repair, ScoreGuard and quote checks (`app/Service/AiReview/AiReviewAnalyzer.php`)

**`ResponseValidator` rules**
- `summary`: required, non-empty string.
- `findings`: optional. When present:
  - `dimension` must be in `business_viability, program_alignment, market_opportunity, operational_readiness, traction` or `data_quality`;
  - `polarity` must be in `strength, risk, gap, inconsistency, info`;
  - `title` and `body` are required;
  - `source_type` must be null or one of `answer|document|program|custom_field`;
  - answer and document need `source_id` and `quote`;
  - `confidence`, if given, must be low, medium or high.
  - Normalized: title to 200 characters, quote to 300, `source_id` to digits only (so "A12" and "D7" work), page to int.
- `scores`: an array of `{criterion:string, score:numeric}`.
  - The criterion matches the rubric name exactly (case-insensitive), or as the name followed by a separator.
  - **Rubric issues**: unknown criterion, score outside 0..max, empty rationale, missing criterion.
- `missing_items`: strings, each up to 300 characters.

**Repair** (lines 95-113)
- Schema errors **or** rubric issues trigger exactly **one** repair call (`ReviewPromptBuilder::repair`, line 115). That call appends the previous reply plus "Your reply was invalid: {errors}. Reply again with corrected JSON only."
- If errors remain after the repair: `UnexpectedValueException` "The model did not return a valid report after one repair: …"
- If only rubric issues remain: scores are capped or zero-filled, and the review later goes to `needs_attention`.
- A **string** pushed into FakeLlmClient is invalid JSON. **One repair consumes the next queued reply.** So APP-004 ("invalid JSON once") needs 2 replies.

**ScoreGuard** (`app/Service/AiReview/ScoreGuard.php`, line 35)
- Only acts on criteria whose name matches email, phone or name words.
- Scores 0 for a malformed value, full credit for name/phone "provided" criteria, partial credit for a free-webmail company email.
- Irrelevant for the A.7 criteria unless they are named like that.

**Quote checks** (lines 125-156)
- Each finding with `source_type` answer or document is "cited".
- `QuoteVerifier::find(ref, sources)` then `verify(quote, ref, sources)`:
  - lower-cases the quote, maps quote and dash characters, keeps only letters and digits;
  - a quote shorter than 6 normalized characters fails;
  - checks the cited page first, then the whole source text;
  - has an OCR-tolerant form (rn→m, 0→o, 1→l, i→l, 5→s, 8→b).
- **It checks against the compacted, redacted prompt text** (4000 characters per document; repeated header lines and page-number lines removed). A fake quote taken from later in a long document, or containing an email or phone number, will **not** verify.
- `quality` = `{"verified_quote_ratio": cited ? round(verified/cited,3) : 1.0, "cited_findings", "verified_findings", "schema_repairs": 0|1, "redactions"}`.
- A low ratio never fails the review. AiOnlyReviewTest shows a ratio of 0 is still `ready` and still scored.

### 3.6 Statuses, failure and retry (`app/Service/AiReview/AiReviewRunner.php`; `ApplicationAiReview` statuses: queued, extracting, analyzing, ready, failed, needs_attention, stale, paused_credits)

**Main sequence** (lines 39-147)
1. Skip when the review no longer applies: not AI, round finalized, application moved round, or the hash changed (then status `stale`).
2. Status `extracting`, attempts + 1.
3. **Commercial gate** (section 4). If it says pause: status `paused_credits`, `error` = the gate message, attempts − 1, stop.
4. Build the input. On failure: `fail("Application content could not be prepared.")`.
5. Run `DeterministicChecker`. Save `deterministic_checks` and `missing_items`, set `extraction_notes` = {notes, documents[{label,status,method,pages}], issues}, set status `analyzing`.
6. `analyze(..., withScores = true)`.
   - **`AiUnavailableException` with a wait** (rate or quota cooldown): status `queued`, attempts − 1, `release(max(30, wait + rand(0..20)))`.
   - **`AiUnavailableException` without a wait** (provider error, no consent, disabled, too large): status `needs_attention` with `completed_at`. No AI charge. The error text:
     - default: "The AI provider could not be reached. Only the automatic checks ran. Press Run again in a few minutes."
     - quota: "The AI provider is busy or has reached its limit for now. …"
     - no_consent: "Your organization has not yet confirmed that applicant data may be sent to the AI provider. …"
     - disabled: "AI review is switched off on this platform. …"
     - no_provider: "No AI provider is set up for this organization. …"
     - too_large: "This application has more content than the AI provider can read at once, …"
     - auth error: "The AI provider rejected its credentials."
   - **`UnexpectedValueException`** (invalid JSON after repair, or BAD_REQUEST): `fail("The AI answer could not be used. " . msg)`.
   - **Any other error**: `fail("The AI review hit an unexpected error.")`.
   - **`fail()`** (line 173): while `attempts < 3` (config retries): status `queued` with `error`, `release(backoff[30,120,600][attempts-1] + rand(0..15))`. Otherwise status `failed` with `completed_at`.
7. `store()` (line 149):
   - deletes open AI findings, then creates `application_ai_findings` with `author_type='ai'`, status `open`, `source_type`, `source_ref{type,id,page,label,file_path|response_id,...}`, `page`, `quote`, `quote_verified`;
   - sets the review to `status='ready'`, with provider, model, summary, `suggested_scores` (the raw model scores after ScoreGuard), and `suggested_total`;
   - `suggested_total` = `AiScoringService::map` → `RubricCalculator`. It is **null unless every rubric criterion is matched by exact trimmed name**;
   - also sets missing_items (the merged list), quality, usage `{tokens_in,tokens_out,calls}`, `completed_at`.
8. **ai_only**: `AiScoringService::scoreApplication` (`app/Service/AiReview/AiScoringService.php:56`).
   - `ApplicationScore::updateOrCreate` keyed on (application, round, reviewer = AI system user `ai-reviewer@system.tujitume.com`, `user_type_id` null).
   - Writes `source='ai'`, `ai_review_id`, the clamped scores (a missing criterion becomes 0), and the total.
   - Then `ScoreAverager::apply`, which sets `round_status='scored'`, `average_score` and `is_eligible_to_advance`.
   - **The AI never changes `status`** (it stays `pending`).
9. Rubric issues after the repair: status `needs_attention` with error "The AI scores did not fully fit the rubric, so they were capped to each range (and any missing criterion recorded as 0). Check them before relying on this review: …". An ai_only application is still scored.
10. **Not ai_only (ai_assisted)**: `reportReady(round, assigned reviewer of this application ?: program owner)` (lines 139-143).
    - **ai_assisted creates NO `application_scores` rows.**

**Provider failover** (`AiReviewAnalyzer::call`, lines 267-321)
- AUTH: cooldown 3600 plus an auth notice.
- QUOTA: cooldown max(retryAfter, 3600).
- RATE_LIMITED: cooldown max(retryAfter, 60).
- BAD_REQUEST: UnexpectedValueException.
- SERVER_ERROR or anything else: cooldown `provider_cooldown_seconds` (300), and the provider is skipped.
- With only one provider (tests: `fallbacks=[]`), a single SERVER_ERROR means this review goes to **`needs_attention`, not a retry**, and **groq is in cooldown for 300 s**.
- Every **later** review within those 300 s finds no client with a wait, so it becomes `queued` and is released. On a sync queue that release is a no-op.
- So an "error-once" on one application leaves the following applications `queued` until the harness moves time on by 300 s or more and runs `ai-reviews:sweep`.
- **Do not use `ai-reviews:work` in the harness.** It calls real `sleep(5..120)` up to 30 times per stuck review (`app/Console/Commands/AiReviewsWork.php:60-66`).

### 3.7 ai_assisted, ai_only and human precedence
- **`AiRoundSettings`** (`app/Service/AiReview/AiRoundSettings.php`), via PATCH `/api/v1/programs/rounds/{round}`:
  - `review_method` rule `sometimes|in:manual,ai_assisted,ai_only`; `confirm_ai_only` rule `sometimes|boolean`.
  - After publish: 422 `review_method` "The review method cannot be changed after the round is published."
  - ai_only without `confirm_ai_only=true`: 422 `confirm_ai_only` "Confirm that you want AI-only review (confirm_ai_only must be true)."
  - ai_only forces `assignment_type='owner_only'`. Reviewers then cannot be added (422, see 1.2), so there are no orders and no fee wallet check.
  - The commercial `ai_choice` hook can block the switch.
- **`ScoreAverager::average`** (`app/Service/Program/ScoreAverager.php:15-26`): if any row has source null or 'human', only human rows are averaged; otherwise all rows.
- **Human scores are rejected in ai_only rounds** (`ApplicationScoreController.php:44-46`): 422 "This round is scored by the AI only, so scores cannot be entered or changed by hand."
  - **So E-7 (a human score on APP-006 in the AI-only variant) cannot be done over HTTP.** The precedence code exists but has no entry point in ai_only.
  - In ai_assisted rounds there are no AI rows, so precedence never matters.

### 3.8 Notifier batching and the hourly sweep
**`AiReviewNotifier`** (`app/Service/AiReview/AiReviewNotifier.php`)
- `reportReady` adds 1 to the cache counter `ai:ready:pending:{round}:{user}` and then calls `flushReviewer`.
- `flushReviewer` sends `ai_review.reports_ready` with `count` = the counter, **only** if `Cache::add("ai:ready:sent:{round}:{user}", 15 min)` succeeds.
- **Result:** the first report for a reviewer is sent at once with count 1. Later ones in the same 15 minutes pile up and go out at the next `ai-reviews:sweep` once the 15 minutes have passed.
- The AI system user is never notified.
- The recipient is **the reviewer assigned when the review finishes**, otherwise the **program owner**. If R2 applications are not yet assigned when the R2 submit triggers the AI, every "reports ready" goes to the PO.

**`ai-reviews:sweep`** (`app/Console/Commands/AiReviewsSweep.php`, scheduled hourly in `app/Console/Kernel.php:27`)
- Covers rounds that are ai_assisted or ai_only, not draft, not finalized, and not stopped.
- `submitted` = applications in the round with round_status in `AI_REVIEWABLE_STATUSES` = `['submitted','assigned','under_review','scored']` (`ProgramApplication.php:131`), excluding automated ones.
- In order:
  1. Paused_credits reviews whose credits have returned (`commercial.ai_review_resume` hook) go back to queued and are dispatched.
  2. Queued reviews are dispatched (500 at a time), and applications with no review get one.
  3. Failed reviews with `attempts < 3` are re-queued.
  4. **ai_assisted:**
     - flush the batched notices for every assigned reviewer and for the owner;
     - once everything is ready and `ai_review_notified_at` is null, send `ai_review.reports_ready` to the owner, **but only if `assignment_type==='owner_only'`**;
     - then set `ai_review_notified_at`.
  5. **ai_only:** sends at most once (guarded by `ai_review_notified_at`), and only when all of these hold:
     - `now()->startOfDay() > (review_period_end ?? close_date)->startOfDay()`, which means **from the day after** review_period_end;
     - nothing is in flight (unreviewed, queued, extracting or analyzing);
     - `submitted > 0`.
     - Then:
       - if every application is `scored` and its latest review is `ready`: `ai_review.round_scored` to the owner. Title "Round Scored by AI". Message "{round} has been scored by AI. Please review and finalize." Email subject "Round Scored by AI — Review and Finalize".
       - otherwise: `ai_review.round_attention` with "The round has been scored by AI, but these applications need manual scoring: {names}. Please finalize after scoring them." **Manual scoring is impossible in ai_only (3.7).**
       - A review that is scored but in `needs_attention` (rubric issues) is treated as a problem.
  6. Capacity watch: sends `ai_review.round_attention` once when pending × 2 exceeds the provider's remaining requests.

### 3.9 AI endpoints (`app/Http/Controllers/Program/Ai/AiReviewController.php`)
Owner = `ProgramAccess::owns`. "Assigned" = has a `reviewer_application_assignments` row. In the table, `→` means "returns" and `msg` stands for the message text.

| Method and URI (prefix /api/v1/programs) | Controller@method:line | Who | Validation | Success |
|---|---|---|---|---|
| POST `ai-privacy-ack` | privacyAck:27 (route 55) | org owner, super_admin, admin, editor; anyone else → 403 "Only an organization owner, admin or editor can do this." | `'confirm' => 'required\|accepted'` | Provider not configured → 422 "The AI provider is not configured." Otherwise 200 "Acknowledgment recorded." data `{"provider","acknowledged_at"}`; sets organizations.ai_data_ack_at, ai_data_ack_by, ai_data_ack_provider |
| GET `rounds/{round}/ai-reviews` | roundOverview:51 (56) | owner; else 403 "Unauthorized." | – | `{"data":{"review_method","counts","applications":[{"application_id","applicant_name","status","suggested_total","verified_quote_ratio","error","completed_at"}],"provider","model","privacy_gate_satisfied","capacity","estimated_completion","review_notified_at","capacity_notified_at"}}` |
| GET `rounds/{round}/ai-reviews/activity` | roundActivity:91 (57) | owner | – | `{"data":{"state","counts":{"total","done","working","waiting","attention","not_run"},"now","next","stalled","stopped","not_counted","queue","queue_more","recent","done_list","attention_list","seconds_per_application","estimated_finish_at","estimated_seconds_left","paused_for_seconds","daily_limit_reached","provider","model","privacy_gate_satisfied","server_time"}}` |
| GET `rounds/{round}/ai-reviews/items` | roundItems:232 (58) | owner | `tab` required, one of pending, success, attention; `per_page` one of 10, 25, 50, 100; `search`; `export`; `with_round` | `{"data":{"export_truncated","items":[{"application_id","applicant_name","status","at","seconds","suggested_total","error","summary","findings_count","missing_count","checks_failed","provider","model","started_at","completed_at"}],"meta"}}` |
| POST `rounds/{round}/ai-reviews/rerun-attention` | rerunAttention:345 (61) | owner | `application_ids` optional array, max 500 | 202 "AI review started again." data `{"queued","remaining"}` |
| POST `rounds/{round}/ai-reviews/stop` | stop:395 (60) | owner | – | 200 "AI review stopped." data `{"stopped_at"}` |
| POST `rounds/{round}/ai-reviews/resume` | resume:415 (59) | owner | – | 202 "AI review continues." data `{"started","background"}`. Does **not** resume `paused_credits` reviews; the sweep or the commercial hook does that. |
| POST `applications/{application}/ai-review/rerun` | rerun:487 (63, throttle 6/min) | owner; else 403 "Unauthorized." | – | Not an AI round → 422 msg "This round does not use AI review." Finalized → 422 msg "This round has been finalized." AI disabled → 422 msg "AI review is not switched on." A ready review (current prompt_version) → 422 msg "The AI has already scored this application. If a score looks wrong, change it yourself." Extracting or analyzing → 422 msg "The AI is already working on this application." Otherwise 202 "AI review queued." data `{"review_id","status"}` |
| GET `applications/{application}/ai-review` | show:521 (62) | owner, or assigned reviewer | – | Round not AI → 404 `{"message":"This round does not use AI review."}`. Other users → 403 `{"message":"You do not have access to this application."}`. No review → 200 `{"data":null,"message":"No AI review has run for this application yet."}`. Otherwise `{"data":AiReviewResource}` (below) |
| POST `applications/{application}/ai-review/findings` | storeFinding:540 (64) | owner, or assigned reviewer | `'dimension' => 'required\|in:business_viability,program_alignment,market_opportunity,operational_readiness,traction,data_quality'`, `'polarity' => 'required\|in:strength,risk,gap,inconsistency,info'`, `'title' => 'required\|string\|max:200'`, `'body' => 'required\|string\|max:5000'` | No review → 422 "There is no AI review to add a finding to yet." Otherwise 201 "Finding added." data = finding (`origin:"human"`, `author_user_id`) |
| PATCH `ai-findings/{finding}` | updateFinding:567 (67) | owner, or reviewer assigned to the finding's application | `'action' => 'required\|in:confirm,dismiss,override'`, `'body' => 'required_if:action,override\|nullable\|string\|max:5000'`, `'reviewer_note' => 'required_if:action,override\|nullable\|string\|max:2000'` | Finalized → 422 "This round has been finalized." Override of someone else's **human** finding → 403 "You can only change your own findings." confirm → status `confirmed`; dismiss → `dismissed`; override → `overridden`, `original_body = original_body ?? body`, `body` = new. All three set `reviewed_by`, `reviewed_at`, `reviewer_note`. 200 "Finding updated." data = finding |

**`AiReviewResource::make`** (`app/Service/AiReview/AiReviewResource.php`)
- Review: `{"id","status","mode","origin":"ai","provider","model","prompt_version","outdated","summary","suggested_scores":[{...,"origin":"ai"}],"suggested_total","deterministic_checks","missing_items","extraction_notes","quality","error","completed_at","findings":[...],"questions_and_answers","criteria_reviews":[{"criterion","description","score","max_score","weight_percent","weighted_points","rationale","question","origin"}]}`.
- Finding (line 134): `{"id","origin": author_type ("ai"|"human"),"dimension","polarity","title","body","confidence","status","quote","quote_verified","source":{"type","id","label","page","url","question_id"},"original_body","reviewed_by","reviewed_at","reviewer_note","author_user_id"}`.

### 3.10 Driving the fake LLM
- `FakeLlmClient::complete` (`tests/Feature/Programs/AiReview/FakeLlmClient.php:32-42`) takes the next item from one **global** queue, or `$default` when the queue is empty.
  - An array is returned as JSON.
  - A string is returned as invalid JSON.
  - An LlmException is thrown.
  - A `Closure(LlmRequest)` is called.
  - Nothing queued and no default: throws SERVER_ERROR 'no scripted reply'.
  - Every reply reports 100 tokens in and 50 out.
- Configuration the harness needs (copy `AiReviewTestCase::enableAi`, lines 31-41):
  - `ai_review.enabled=true`, `default_provider=groq`, `fallbacks=[]`, `external_calls_disabled=false`;
  - `providers.groq.api_key='test-key'`, `allow_applicant_data=true`, `trains_on_data=false`, `context_tokens=200000`;
  - `limits=['rpm'=>1000,'tpm'=>1000000,'rpd'=>100000,'reset_tz'=>'UTC']`.
  - **Or** POST `ai-privacy-ack` (`PrivacyGate::satisfied`).
- Per-application replies:
  - Use one `$fake->default = fn(LlmRequest $r) => ...`. Find the application from the `A{response id}` block ids in `$r->messages[1]['content']`, and find document extraction ids from `D{id}`.
  - Keep a small state map so APP-004 returns a string once and then valid JSON.
  - Make the APP-003 fabricated quote ≥ 6 alphanumeric characters long so it is "cited but not verified".

---------------------------------------------------------------------------------------------------

## 4. Commercial gate and metering during AI review (S5.3, E-6)

**Hooks**
- Hooks are bound in `CommercialServiceProvider::bindHooks` (`app/Modules/Commercial/CommercialServiceProvider.php:67-105`).
- Each one returns its default (no gate, no metering) unless `config('commercial.enabled')`.
- Defaults: COMMERCIAL_ENABLED=false, COMMERCIAL_METERING=false, COMMERCIAL_ENFORCEMENT=off.

**Gate** (`app/Modules/Commercial/Metering/AiReviewMetering.php:46`)
- Called as `CreditGate::authorize(orgId, 'application_review', 1, ['reference_key' => 'ai_review:{id}:{hash16}:{started_at YmdHis}'])`. Only the **review** is reserved, never pages.
- If not allowed: `['pause' => message]`, and the review becomes `paused_credits`. For ai_only rounds there is also a one-time deadline notice.
- `CreditGate::authorize` (`app/Modules/Commercial/Credits/CreditGate.php:41`) **allows with no reservation** when:
  - commercial is disabled, or there is no org or no contract;
  - **enforcement is `off`**;
  - the organization is internal.
- Otherwise it reserves credits. When credits run out:
  - awaiting first payment: pause;
  - control `admin_approval`: one open continuation request plus `pending_approval`;
  - capped PAYG: allowed until the cap;
  - hard stop: pause with `credits_exhausted`.
- Pause messages:
  - credits_exhausted: "AI actions are paused because your AI credits are used up. Add credits in Billing & AI usage to continue."
  - pending_approval: "…An administrator can approve more credits in Billing & AI usage."

**Meter** (line 65): one `application_review` event per run, 1 unit.
- status `success` when the review is ready or needs_attention **and** the AI was called. Status `failed` when nothing usable came back but `ai_usage_logs` exist. Status `cancelled` when nothing ran, which releases the reservation.
- Tokens come from `ai_usage_logs` (100 in and 50 out per fake call).
- **Document events:**
  - action `ocr_page` when the method is ocr, otherwise `document_analysis`;
  - units = `page_count`;
  - idempotency key `doc_extract:{file_hash}:{orgId}`, so **each file is counted once per organization, ever**.
- **Billable actions** (seed migration `database/migrations/2026_12_01_000004_seed_commercial_reference_data.php:18-22`):
  - **only `application_review`** is billable;
  - `document_analysis` and `ocr_page` are **not** billable, so they cost 0 credits;
  - there is no `document_page` action.
- Credits per review come from `RateCards::credits`: contract `credit_terms['credits_per_unit']` first, otherwise the rate-card line. Nothing is seeded, so the value comes from the contract or proposal.
- Default policy (seed): alerts 70/85/100, control `admin_approval`, reservation TTL 30 minutes, no charge for retry, failure, internal_test or system.

**Usage class** (`app/Modules/Commercial/Metering/UsageClassifier.php:17-25`)
- `system` when a system flag is set.
- `internal_test` for an internal or demo organization, or for generator test data.
- `failure` when status is not success.
- `retry` **only** when a `customer` event already exists for the same review id and input hash (`already_delivered`). `retry_of` is never passed by AI review metering.
- Otherwise `customer`.
- **A run that succeeds after a failed attempt is `customer`, so it is charged.** The failed attempt is `failure` (0 credits).
- With a single provider, "error-once" goes to `needs_attention` and is metered as `failure`. There is no automatic retry run at all (3.6).

---------------------------------------------------------------------------------------------------

## 5. Scoring: POST /api/v1/programs/applications/{application}/scores → `ApplicationScoreController@store` (S5.6, NEG-14, E-7)
Location: `app/Http/Controllers/Program/Rounds/ApplicationScoreController.php:33`; route line 299. Needs the `review` ability. The round is **always `application.currentRound`**; there is no round in the URL.

**Checks, in order**
1. No current round: 422 `{"error":"Application not in an active round"}`.
2. `round.isAiOnly()`: 422 "This round is scored by the AI only, so scores cannot be entered or changed by hand."
3. Round `status==='finalized'`: 422 "This round has been finalized. Scores can no longer be submitted or changed."
4. Not submitted (`RoundParticipation`): 422 "This applicant has not submitted {round} yet, so it cannot be scored. You can score it once they submit." The `participation` key is dropped by the middleware.
5. Actor:
   - `isProgramOwner = round.program.user_id === auth id` (strict; org team members are **not** owners here).
   - Reviewer = has a `round_reviewers` row, accepted or not.
   - Anyone else: 403 `{"error":"Unauthorized"}`, which arrives as `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`.
6. Extra checks for non-owners:
   - `now()->startOfDay() > (review_period_end ?? close_date)->startOfDay()`, or no date at all: 422 "The review period has ended; applications can no longer be scored." Scoring is therefore allowed **up to and including** the review_period_end day.
   - No assignment row for (round, application, caller): **403 "This application is not assigned to you for review."**
   - Latest round_review order missing, approved or rejected: 422 "This Business Coach order is no longer open for scoring."
   - The owner skips all of these and can score **any** application in the round at any time before finalize, without an assignment.

**Validation, verbatim** (lines 94-101)
```
'criterion_scores'             => 'required|array',
'criterion_scores.*.criterion' => 'required|string',
'criterion_scores.*.score'     => 'required|numeric|min:0',
'criterion_scores.*.comment'   => 'nullable|string',
'overall_comment'              => 'nullable|string',
'from_ai'                      => 'nullable|boolean',
```
- Failure gives 422 `{"success":false,"message":"Validation failed.","errors":{...}}`.
- Every name in `round.scoring_criteria` must appear exactly. Otherwise 422 "Missing scores for criteria: A, B" (names joined with ", ").
- **Unknown extra criteria are accepted and ignored.** They count with weight 0 in weighted mode but **are** added in simple_total mode.
- **There is no upper bound and no score_range check.** A score of 150 against a range of 100 is accepted, and the total can exceed 100.

**Total** (`app/Service/Program/RubricCalculator.php`)
- `weighted`: `round(Σ (score / max) × 100 × weight/100, 2)`.
  - `max = score_range` if numeric (at least 1); otherwise the last number in `scoreRange`/`score_range` strings such as "0-10"; otherwise 100.
- `simple_total`: `round(Σ score, 2)`. This is the default when `rubric_mode` is null.
- `pass_fail`: the percentage of criteria with a score above 0.

**Write**
- `ApplicationScore::updateOrCreate` keyed on (application, round, reviewer=caller), with `criterion_scores`, `total_score`, `overall_comment`, `scored_at`, `source='human'`, `ai_action`, `ai_review_id`.
- `ai_action` is computed only when `from_ai` is true:
  - `approved` when every submitted score equals round(clamp(AI score)), every comment equals the AI rationale, and `overall_comment` equals the AI summary;
  - otherwise `edited`.
- **The same scorer posting again updates the row and gets 201 again.** No duplicate row is created (unique key on application, round, reviewer).
- `application_scores.total_score` is decimal(5,2).

**Aggregation**
- `ScoreAverager::apply` (lines 29-46):
  - `average_score` = round(avg(total_score of human rows, or all rows if there are no human rows), 2);
  - `round_status='scored'` **on the first score**;
  - `is_eligible_to_advance` = `avg >= score_threshold` (score_threshold mode), true (fixed_quota and manual), false otherwise.
- **The eligibility flag is frozen at scoring time.** Changing `score_threshold` afterwards does not recompute it, yet finalize needs both avg ≥ threshold **and** the flag (section 7).
- The caller's assignment becomes `completed` with `completed_at`.

**`updateReviewerOrderAfterScore`** (lines 215-254)
- An order in `assigned` moves to `in_progress`.
- `refreshCompletedRoundReviewFee()`: for per_application, fee = rate × completed.
- Auto-deliver when either of these holds and the order is in assigned or in_progress:
  - **paid**: fee > 0, minimum > 0 and completed ≥ minimum (minimum = `minimum_apps_to_get_paid ?? assigned count`);
  - **unpaid**: fee ≤ 0, assigned > 0 and completed ≥ assigned.
- Effect: `work_status='delivered'`, `delivered_at`, and **`reviewer.scoring_complete`** to every ProgramTeam member. Title "Round Scoring Complete". Message "{reviewer} finished scoring {round}. Check the results and finalize the round." Subject "Round Scoring Complete — Ready to Finalize".
- The owner's own scores also run this, against the owner's order if one exists.

**Response**: 201 `{"success":true,"message":"Score submitted successfully","data":{"rubric_mode","total_score","average_score","ai_action"}}`.

**Unexpected errors**: 500 "Something went wrong."

**Do not use** POST `rounds/{round}/applications/auto-score` (route 359). It writes random test scores.

---------------------------------------------------------------------------------------------------

## 6. Reviewer orders (S5.7) (`app/Http/Controllers/Program/ReviewerOrderController.php`)
`canDecide` (line 394) = `ProgramAccess::owns(program)` **and** the organization `edit` ability.

| Method and URI (prefix /api/v1/programs) | Controller@method:line (route) | Who | Validation | Errors | Success / effects |
|---|---|---|---|---|---|
| GET `reviewer/orders` | myOrders:26 (288) | reviewer (own) | – | – | `{"data":[order + "fee_amount","applications":[{"application_id","business_name","status","assigned_at","started_at","completed_at","total_score"}],"completed_application_count","minimum_apps_to_get_paid","paid_threshold_met","work_status":{"value","label","color"},"payment_status":{"value","label","color"}]}` |
| GET `rounds/{round}/reviewer-orders` | roundOrders:79 (280) | owner; else 403 `{"error":"Unauthorized"}` | – | – | same rows plus `reviewer` and `round` |
| GET `owner/reviewer-orders` | ownerOrders:113 (281) | owner | – | – | paged OwnerOrderList |
| POST `reviewer-orders/{order}/deliver` | deliver:120 (282) | the order's reviewer; else 403 "Unauthorized" | `'delivery_note' => 'nullable\|string\|max:1000'` | site_visit → 422 "Submit the site visit report to deliver this order."; status not in_progress or modification_requested → 422 "Cannot deliver from current status: {status}" | `work_status='delivered'`, `delivery_note`, `delivered_at`; `reviewer.work_delivered` to the program owner (subject "Business Coach Work Submitted for Review"); 200 "Work marked as delivered. Program owner notified." data = order |
| POST `reviewer-orders/{order}/request-modification` | requestModification:175 (283) | canDecide; else 403 | `'modification_note' => 'required\|string\|max:1000'`, `'flagged_items' => 'nullable\|array\|max:100'`, `'flagged_items.*.field_id' => 'required\|string\|max:100'`, `'flagged_items.*.label' => 'required\|string\|max:500'`, `'flagged_items.*.note' => 'required\|string\|max:240'` | not delivered → 422 "Can only request modification on delivered work" | `work_status='modification_requested'`, `modification_note`, `flagged_items`; `reviewer.modification_requested` to the reviewer (title "Modification Requested", subject "Modification Requested — Action Required"); 200 "Modification requested. The Business Coach has been told." data = order |
| POST `reviewer-orders/{order}/approve` | approve:249 (284) | canDecide | – | site_visit → 422; not delivered → 422 "Can only approve delivered work"; round_review before the review period ends (`now()->startOfDay() > end->startOfDay()` is false) → 422 "Business Coach work can only be approved after the review period ends."; fee > 0 and completed < minimum → 422 "The Business Coach has not reached the minimum paid application count." | `work_status='approved'`, `approved_at`; `reviewer.work_approved` to the reviewer (title "Work Approved 🎉"); 200 "Work approved successfully." **Payment is not started here.** |
| POST `reviewer-orders/{order}/reject` | reject:298 (285) | canDecide | `'rejection_reason' => 'required\|string\|max:1000'` | round_review only, status delivered, in_progress or assigned, after the review period | 200 "Business Coach work rejected." |
| GET `reviewer-orders/{order}/payment-status` | paymentStatus:368 (286) | `program.user_id === me` (strict) or the order's reviewer; else 403 `{"error":"Unauthorized"}` | – | – | `{"payment_status","message","updated_at"}`. Messages: unpaid "Payment not initiated."; pending "Processing payment..."; leg1_processing "Payment received. Transferring to reviewer..."; completed "Payment completed successfully."; failed "Payment failed. Please retry."; other "Processing..." |

**The S5.7 loop as the code supports it**
1. The last required score triggers auto `delivered` and **`reviewer.scoring_complete`** to the team (5).
2. The PO requests a modification: `modification_requested`, and the reviewer gets `reviewer.modification_requested`.
3. B can re-score (POST scores updates the row). That is allowed because the order is not approved or rejected and the review period is still open.
4. **Re-scoring does NOT re-deliver.** Auto-deliver only fires from assigned or in_progress. B must **POST `reviewer-orders/{order}/deliver`**, which gives `delivered` again and sends **`reviewer.work_delivered`** to the owner. That is a different event from step 1.

**Status colours** (`config/status.php`)
- reviewer_order: pending neutral, assigned warning, in_progress warning, delivered info, modification_requested warning, approved success, rejected danger.
- reviewer_payment: unpaid neutral, pending warning, leg1_processing warning, completed success, failed danger.

---------------------------------------------------------------------------------------------------

## 7. Finalize (S6.1, E-4, NEG-15, S13.5)

### 7.1 POST /api/v1/programs/rounds/{round}/finalize → `ProgramRoundController@finalize`
Location: `app/Http/Controllers/Program/Rounds/ProgramRoundController.php:909`; route line 300. Needs the `edit` ability. The body is ignored (`decisions` is not read).

**Checks, in order**
1. Not `ProgramAccess::owns`: 403 → `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`. An organization `viewer` is blocked earlier by the middleware with the "Your role doesn't allow this action." 403.
2. Already finalized: 422 → `{"success":false,"message":"Round already finalized","errors":"Round already finalized"}` (line 918).
3. Status draft: 422 "This round is still a draft. Finish setting it up and publish it before it can be finalized."
4. If `now()->startOfDay() <= (review_period_end ?? close_date)->startOfDay()`: 422 "This round can only be finalized after the review period ends on {j M Y}." With no date at all: "Set a review period end date before finalizing this round."
   - **Finalize works from the day after review_period_end.**

**Manual branch** (`advancement_mode ?? 'manual'` is `'manual'`, lines 936-984)
- Applications with `current_round_id=round` and round_status in submitted, assigned, under_review, scored or draft count as undecided.
  - 1 undecided: 422 "1 application still needs a decision. Accept or reject it before finalizing this round."
  - n undecided: 422 "{n} applications still need a decision. Accept or reject each one before finalizing this round."
- Not the final round and no next round: 422 "Create round {n+1} before finalizing this round, so the applicants who advance have somewhere to go."
- Then:
  - `rejectUnderCapReviewerOrders`;
  - status finalized;
  - if this is the final round: program `awarded` and `program.awarded` to the team;
  - `startReviewerPayments`;
  - 200 data `{"advanced": <history outcome advanced|awarded>,"not_selected":0,"payments":{...}}`.
- This covers NEG-15 "finalize R1" (Q-ROUND1FIN): R1 finalizes once every R1 application is decided and the review period is over.

**Scored branch** → `finalizeScoredRound` (line 1009). Runs in one transaction; any `\Exception` returns 500 "Something went wrong, please try again later."
1. Applications with round_status null, draft, submitted, assigned or under_review become `not_selected` with status `rejected`. History note: "Review period ended without a completed score".
2. Applications with `round_status='scored'` are re-run through `KnockoutEvaluator`. Those that fail become not_selected with status rejected and note "failed knockout".
3. Not final round and no next round: 422 "Create round {n+1} before finalizing this round, …"
4. `selectByRule` (line 1294):
   - **score_threshold**: eligible = `(float)average_score >= (float)score_threshold && is_eligible_to_advance`.
   - If `max_advancing > 0` and there are more eligible than the cap, `applyCap` (line 1332) runs:
     - ranks by average descending;
     - with `tie_breaker_rule` `secondary_metric`, breaks ties by `match_score`;
     - cut = the average of the cap-th application.
   - A tie straddling the cut with `tie_breaker_rule` `manual` (the default, `?: 'manual'`) returns 422 `tieMessage` (line 1387): "{n} applicants tie at {score} and only {slots} place(s) are left, so the round cannot choose between them. Open the round setup and pick a tie-breaker (let all tied applicants through, or rank them by match score), or decide them yourself." The `tie` object is dropped by the middleware.
   - With `allow_over_cap`, every tied application goes through.
   - **fixed_quota**: the top `max_advancing ?: 10`.
5. `maxAwardees = program.max_awardees ?? floor(total_program_amount / funding_per_business)` (line 1074). If `max_awardees` is null and `funding_per_business` is 0 or null, this is a DivisionByZeroError, which is an Error and not caught, so the request returns 500.
6. For each advanced application:
   - `round_status='advanced'`, `assigned_reviewer_id=null`, status pending becomes approved.
   - **Final round:**
     - over maxAwardees: not_selected, rejected, note "max limit";
     - otherwise `status='awarded'`, **`awarded_amount = program_milestones()->sum('amount')`**, which is 0 before funding setup (lines 1115-1117). **`//$app->awarded_at = now();` is commented out** (line 1119). History outcome `awarded`, note "Manually awarded".
   - **Not final:** `closeAndCreate` (history row for the next round with outcome `in_progress`), `current_round_id` set to the next round, `round_status='draft'`, `average_score=null`, `is_eligible_to_advance=false`, `knockout_status='pending'`.
7. Every other not-selected application becomes round_status not_selected, status rejected, with history note **"low avg score"**. **This includes applications dropped by the cap**, even though they were above the threshold.
8. If final round: program `status='awarded'`, then **`program.awarded` to the ProgramTeam (first send, line 1171)**.
9. Round `status='finalized'`, `rejectUnderCapReviewerOrders` (line 1214), commit.
   - That sets `work_status='rejected'` with reason "Minimum paid application threshold was not met before round finalization." on orders that are not approved or rejected, have fee > 0, and have completed < minimum.
10. `startReviewerPayments` (8.1), then `RoundFinalizationService::sendFinalizationNotifications` (`app/Service/Program/RoundFinalizationService.php`):
    - not final round: `round.advanced` to each advanced applicant;
    - `round.not_selected` to each not-selected applicant;
    - final round with awardees: `application.awarded` to each awarded applicant (`amount` = awarded_amount, which is 0, so the message says "funding"), then **`program.awarded` to the ProgramTeam a second time** (line 58).
11. Response 200: `{"success":true,"message":"Round finalized successfully","data":{"advanced":N,"not_selected":M,"payments":{"started":n,"sent":n,"problems":[...]}}}`.
    - `isFinalRound` (line 119): single_round is always final; multi_round is final when `round_number >= total_rounds`.

**History rows** (`app/Service/Program/RoundHistoryService.php`)
- `update()` (line 47) only updates the existing row for (application, current round): `exited_at`, `outcome`, `average_score`, `outcome_notes`.
- `closeAndCreate()` (line 22) closes the row as advanced and creates the next one.

### 7.2 GET /api/v1/programs/rounds/{round}/finalize-preview → `@finalizePreview`
Location: line 1432; route line 207.
- Owner only, else 403 `{"message":"Unauthorized"}`.
- Returns `{"data":{"reviewer_pay":{"currency","reviewers":[{"order_id","reviewer_id","work_status","payment_status","name","fee_type","reviewer_type","rate","assigned","scored","minimum_apps_to_get_paid","amount","state","has_wallet"}],"pay_now","wallet_balance","shortfall"},"mode","rubric_mode","rule","is_final_round","destination","blockers","warnings","can_finalize","advanced":[{"id","name","score"}],"not_selected","undecided","tie"}}`.
- `state` is one of paid, no_fee, ready, awaiting_approval, below_cap, waiting.
- `rule` (`ruleText`, line 1399): "Applicants with an average of {t} or more are awarded, up to {max}, highest scores first. Everyone else is not selected." When not final, "move to the next round" replaces "are awarded".

### 7.3 Lists after finalize (`ApplicationRoundProgressController`)
- GET `rounds/{round}/applications/active` (line 428), `/advanced` (line 443) and `/not_selected` (line 471); routes 209-211.
- **They do no authorization check** beyond the middleware.
- They return `{"round_id","round_name","type","total","applications":[...]}`.
- `advanced` selects history outcome `advanced`, so **final-round awardees (outcome `awarded`) are not listed there.**
- GET `rounds/{round}/applications` (`ProgramRoundController@applications`, line 198) returns `{applications, stats}`.

### 7.4 E-4: awarded_amount and awarded_at
- At finalize, `awarded_amount` = the sum of `program_milestones.amount` for the application, which is **0** because milestones do not exist yet. `awarded_at` stays **null**.
- Both are set later by funding activation (`ProgramMilestoneController` activateTemplates, around lines 723-729): `awarded_amount = $totalAmount`, `awarded_at = $application->awarded_at ?? now()`.

---------------------------------------------------------------------------------------------------

## 8. Reviewer payments and callbacks (S6.2, NEG-16)

### 8.1 How payments start
They start in one of two ways:
- automatically inside finalize, for orders **already approved**;
- POST `/api/v1/programs/rounds/{round}/reviewer-payments` → `ProgramRoundController@startPayments` (line 1264; route 208). No body.
  - Not owner: 403 "Unauthorized".
  - Round not finalized: 422 "Finalize the round first. Business Coach payments start when it is finalized."
  - Returns 200 `{"success":true,"message":<text>,"data":{"started":sent,"result":{"started","sent","problems":[...]}}}`.
  - Message text: "Nothing is ready to pay. Reviewers must meet their paid application threshold and have their work approved first." when nothing was sent and there are no problems. Otherwise "1 reviewer payment was sent over LIPR." or "{n} reviewer payments were sent over LIPR." or "No payment could be sent.", followed by the problem texts.

**`ReviewerPaymentService::payApprovedRoundOrders`** (`app/Service/Program/ReviewerPaymentService.php:21`)
- Selects orders that are `round_review`, `work_status='approved'`, `fee_amount > 0`, and payment_status unpaid or failed.
- **Internal reviewers (fee 0) are never selected.**

**`pay()`** (line 53), inside a transaction with row locks. Problem messages:
- already paid: "{name} has already been paid."
- payment pending: "{name}'s payment is already being processed."
- not approved: "{name}'s work is not approved for payment."
- no fee: "{name} has no fee to pay."
- below minimum: "{name} has not completed the minimum number of applications required for payment. {c} completed, {r} required."
- **no `users.lipr_wallet` on the reviewer:** "{name} has no LIPR wallet set up yet, so they cannot be paid. We have reminded them to set one up." It also sends `reviewer.payout_setup_needed`.
- no `organizations.lipr_wallet` (org main account): "Your organization wallet is not set up yet, so program payments cannot be sent. A Super Admin can set it up under Organization wallet." (`OrganizationMainWallet::MISSING`)
- no program wallet: "This program has no wallet yet, so {name} cannot be paid from it."
- balance below the amount: "The program wallet balance (KES x) is too low to pay {name} KES y. Top it up and try again."

When all checks pass:
- `payment_status='pending'`.
- Then `LiprW2W::sendReviewerPayment(amount, reviewerWallet, orgMainAccount, order)`.
- If it returns `success` false: `payment_status='failed'`, problem "Something went wrong while sending this payment. Please try again."
- If it throws: `failed`, problem "The payment could not be started. Please try again."
- On success: `reviewer.payment_initiated` to the reviewer ("Payment for your work on {round} was started.").

**The W2W request body** (LiprW2W.php:161-171):
`{"requestId":"stk-{YmdHis}-{uniqid}","resultUrl": LiprCallback::url('/lipr-callback/reviewer-payment'),"timeoutUrl": LiprCallback::url('/lipr-callback/timeout'),"metadata":{"listingId": <order id>},"fromWallet": <org main account>,"toWallet": <reviewer lipr_wallet>,"amount": <fee_amount>,"narration":"Mobile Money Transfer"}`.

**What the code does NOT have**
- No STK push.
- No PO phone number.
- No second leg.
- `leg1_processing` is never set.
- No currency conversion: a "100 USD" fee is paid as KES 100.

### 8.2 POST /api/lipr-callback/reviewer-payment → `MpesaCallbackController@callbackForReviewerPayment`
Location: `app/Http/Controllers/Mpesa/MpesaCallbackController.php:458`; route `routes/api.php:37`.

**Signature** (`VerifyLiprCallback`, `LiprCallback`)
- Applies when `services.lipr.verify_callbacks` is true (the default).
- Requires `?sig=` = `LiprCallback::signature('/lipr-callback/reviewer-payment')`. That is an HMAC-SHA256 of the path without `/api`, keyed with `services.lipr.callback_secret ?: app.key`.
- Missing or wrong signature: 403 "Invalid callback signature." See `tests/Feature/Payments/LiprCallbackSignatureTest.php`.

**Payload**
- Parsed by `extractCallbackData` (line 641) and `extractListingId` (line 562).
- Shape: `{"requestId":"...","metadata":{"listingId":<orderId>},"transaction":{"reference":"REF","id":"TX","transactionStatus":"Successful","amount":100}}`.

**Flow**
1. `CurrencyConverter::KesToUsd()`. This is a live HTTP call; stub it (section 0).
2. `recordLiprPayment(reference, …)`: `firstOrNew` by `reference_id`.
3. `ReviewerOrder::findOrFail(listingId)`. A missing order throws ModelNotFoundException, caught, and returns 500.
4. Order `payment_status==='completed'`: 200 `{"message":"Already processed"}`. This is the idempotent case: no second debit.
5. Status `'successful'` (lower-cased):
   - the order becomes `payment_status='completed'`, `paid_at`, `work_status='approved'`, `approved_at`;
   - **program wallet `balance -= callback amount`, `total_disbursed += callback amount`**;
   - reviewer balance gets `updateBalance(reviewer, amount, 'reviewer_payment')`;
   - transactions: owner `reviewer_payment_sent` and reviewer `reviewer_payment_received`, both gateway `lipr`, reference = transaction reference;
   - `reviewer.payment_completed` to the reviewer (title "Payment Received 💰", message "{currency amount} for {program} was sent to your wallet.", subject "Payment Received Successfully").
6. Any other status:
   - `payment_status='failed'`;
   - `reviewer.payment_failed` to the owner (title "Payment Failed", message "Paying {reviewer} for {program} failed. Open Orders to retry.", subject "Business Coach Payment Failed — Action Required").
   - To retry, POST `reviewer-payments` again; failed orders are picked up again.
7. Response 200 `{"message":"Callback received"}`. These callback routes have no `program.response` middleware.
- The callback does not check that a payment was ever started. A signed "Successful" callback for an unpaid order marks it paid.

**Broken leg-2 route**
- POST `/api/lipr-callback/reviewer-payment-leg2` (`routes/api.php:38`) points at `callbackForReviewerPaymentLeg2`, **which does not exist** (grep finds only the route).
- A correctly signed POST returns 500. An unsigned one returns 403.

### 8.3 Polling
- GET `reviewer-orders/{order}/payment-status` (section 6).
- Sequence in code: unpaid → pending (after `pay()`) → completed or failed (after the callback). `leg1_processing` never appears.

---------------------------------------------------------------------------------------------------

## 9. Notifications in this slice (`app/Service/Notification/ProgramNotificationService.php`; messageFor starts at line 244)

| Event | Recipient | Title | Message (template) | Email subject |
|---|---|---|---|---|
| round.scoring_assigned | coach | – | `assignment:'total'` → "You now have N application(s) to review in {round} of {program}. Open Applications to see them." | – |
| reviewer.accepted | owner | Business Coach Accepted Assignment | "{reviewer} accepted the review assignment for {round} in {program}." | Business Coach Accepted Assignment |
| reviewer.declined | owner | – | – | – |
| reviewer.accepted_insufficient_funds | owner | Funds Required to Start Reviews | (shortfall text: required, available, shortfall, currency) | Deposit Funds to Start Program Reviews |
| ai_review.reports_ready | assigned reviewer or owner (batched) | AI Reports Ready | "{count} AI report(s) are ready for {round} in {program}. Open an application to see the AI's suggested scores, change anything you disagree with, then submit." | AI Review Reports Ready |
| ai_review.round_scored | owner | Round Scored by AI | "{round} has been scored by AI. Please review and finalize." | Round Scored by AI — Review and Finalize |
| ai_review.round_attention | owner | AI Review Needs Your Attention | "AI review for {round} needs attention: {issue}" | AI Review Needs Your Attention |
| reviewer.scoring_complete | ProgramTeam | Round Scoring Complete | "{reviewer} finished scoring {round}. Check the results and finalize the round." | Round Scoring Complete — Ready to Finalize |
| reviewer.work_delivered | owner | Business Coach Work Submitted | – | Business Coach Work Submitted for Review |
| reviewer.modification_requested | reviewer | Modification Requested | – | Modification Requested — Action Required |
| reviewer.work_approved | reviewer | Work Approved 🎉 | – | Business Coach Work Approved |
| round.advanced | applicant | Advanced to Next Round | "You moved on to {round} of {program}. Open your application to complete this round." | You Advanced to the Next Round! |
| round.not_selected | applicant | Round Update | "Your application was not selected to continue after {round} of {program}. Thank you for taking part." | Program Round Update |
| application.awarded | applicant | Program Awarded! 🎉 | "Congratulations! {program} awarded you {amount, or 'funding' when 0}. Open your funding plan to set up your milestones." | Congratulations! Program Awarded |
| program.awarded | ProgramTeam (**sent twice** in scored finalize) | Awardees Selected | "All rounds of {program} are finished and {n} awardee(s) were selected. Open the deal room to start funding setup." | Program Awardees Selected - Funding Setup Ready |
| reviewer.payment_initiated | reviewer | Payment Initiated | "Payment for your work on {round} was started." | – |
| reviewer.payment_completed | reviewer | Payment Received 💰 | "{currency amount} for {program} was sent to your wallet." | Payment Received Successfully |
| reviewer.payment_failed | owner | Payment Failed | "Paying {reviewer} for {program} failed. Open Orders to retry." | Business Coach Payment Failed — Action Required |
| reviewer.payout_setup_needed | reviewer | Set Up Payouts To Be Paid | (`email_message`: "Your payment for this program is ready, but you have no M-Pesa (LIPR) wallet set up. Open Settings and set up payouts so the program can pay you.") | Set up payouts to receive your payment |

A dash (–) means the text was not captured verbatim; read it in messageFor if needed.

---------------------------------------------------------------------------------------------------

## 10. A.7 checked against the code

**Settings the numbers need**
- R2 `rubric_mode='weighted'`.
- `scoring_criteria` = five `{name, weight, score_range:100}` items with weights 30/20/20/20/10. An omitted `score_range` also means 100.
- `advancement_mode='score_threshold'`, `score_threshold=65`, `max_advancing=5`.
- The default `tie_breaker_rule` is fine because no tie occurs.
- Program `max_awardees` 5, or `floor(5,000,000 / 1,000,000)` = 5.
- **Set the threshold before any score**, because `is_eligible_to_advance` is frozen at scoring time (section 5).

**Human scores** (weighted, all checked by hand)
- APP-001: 87.7 and 84.1 → 85.9
- APP-002: 79.8 and 75.8 → 77.8
- APP-004: 76.6
- APP-007: 73.0
- APP-003: 69.6
- APP-006: 67.2
- APP-005: 57.8
- All match A.7.
- The two-score averages exist only because the **PO** scores APP-001 and APP-002. A second reviewer cannot be assigned (unique key).

**S6.1 selection**
- Eligible (≥ 65 and flag true): 001, 002, 004, 007, 003, 006 = 6, which is above the cap of 5.
- Cut = 69.6 (5th place). Only one application is at 69.6, so there is no tie.
- Advanced: 001, 002, 004, 007, 003. Not selected: 006 (by cap) and 005 (below threshold).
- **This matches the spec.** APP-006's history note will say "low avg score", not cap.

**AI totals** (`suggested_total` in ai_assisted, real scores in ai_only)
- 85.8, 77.8, 74.6, 75.0, 65.6, 62.6, 59.2. All match A.7.
- ai_only finalize: advanced 001, 002, 007, 004, 003; not selected 006 and 005 (below 65). **This matches.**

**E-7**
- 72/70/72/68/70 → 70.6, which would rank APP-006 5th and push APP-003 (65.6) out by the cap.
- **It cannot be entered over HTTP in an ai_only round** (422, section 3.7).

---------------------------------------------------------------------------------------------------

## 11. Order of steps that works with the current code (harness hints)
1. Assign A and B as `internal` (fee 0) and C as `external` with `reviewer_fee: 100`, `fee_type: flat`, `minimum_apps_to_get_paid` ≤ C's real share, and `fee_currency` **lower case**.
2. **Have the reviewers accept only after S4.3**, once the 7 applications are in R2 as `draft`. Accept order A, B, C gives a 3/3/1 split. Reviewers who accepted earlier get nothing.
3. Then S4.8 submit. The AI runs inline on the sync queue, and "reports ready" goes to the assigned coach.
   - Avoid the error-once on the first application; put it last, or move time on by 300 s and run `ai-reviews:sweep` afterwards.
4. Make sure every R2 application is submitted before scoring. Score on or before the `review_period_end` date (the owner may score later).
5. Run start-review before scoring only if the S5.5 wallet behaviour is under test. Only C (external) triggers the wallet check.
6. Move to the day after `review_period_end`. Approve the delivered orders (C's is the only one with a fee), then finalize. Payment for approved orders starts inside finalize; otherwise call POST reviewer-payments.
7. Fake the callback with a signed URL, after binding the CurrencyConverter fake.

---------------------------------------------------------------------------------------------------

## 12. MISMATCHES vs design

| Spec step | Expected (design) | Actual (code) | Where |
|---|---|---|---|
| S5.1 | Load-balanced split over the 7 submitted apps, within caps, 3/2/2 | Chunks of `ceil(7/3)` in acceptance order give **A=3, B=3, C=1**. `max_apps_assigned` is ignored. 3/2/2 only happens with `match_expertise=true`, still with no cap check. **FINDING.** | RoundReviewerController.php:862-921 |
| S5.1 | Distribution happens over the submitted R2 apps | Distribution runs **only when a reviewer accepts**, over apps already in the round (draft, submitted or under_review). Nothing assigns on R2 submit, publish or advance. Reviewers who accepted before S4.3 never get R2 apps. **BLOCKER** unless they accept after S4.3, or a manual round is used. | RoundReviewerController.php:765-807; ProgramRoundController.php:1814-1929; ApplicationRoundProgressController.php:270; ProgramApplicationController.php:623 |
| S5.1 | Auto-assigned apps show as `assigned` | Load-balanced and round-robin only set `assigned_reviewer_id`. `round_status` stays draft or submitted. | RoundReviewerController.php:828-921 |
| S5.1 | One assignment per app | Confirmed by `unique(round_id, application_id)`, which also makes multi-reviewer scoring impossible. Only the owner can add a second score. | migration 2026_09_07_030534 |
| S5.2 | Findings tagged `ai` with source links | The prompt says "Do not write findings" and the schema has no findings, so a real model returns none. The validator still accepts them, so a fake can return them. | ReviewPromptBuilder.php:35-54, 98 |
| S5.2 | Reviewers notified once per batch | The first report is sent at once (count 1); the rest are batched for 15 minutes and flushed only by the hourly sweep. The notice goes to the **owner** when the app has no reviewer yet. | AiReviewNotifier.php:22-43; AiReviewRunner.php:139-143 |
| S5.2 | Quote ratio ≥ 0.8 | Quotes are checked against compacted, redacted text: 4000 characters per document, repeated header and page-number lines removed. Quotes from later pages fail. | ReviewInputBuilder.php:116-118,134-174; AiReviewAnalyzer.php:125-156 |
| S5.2 | APP-005 goes through OCR | Only if `which pdftoppm` and `which tesseract` succeed (unlikely on Windows). Otherwise status `unreadable` with the note "Scanned document found but OCR tools (pdftoppm/tesseract) are not installed on the server." | DocumentExtractor.php:76-145,320-330 |
| S5.2 / E-6 | `error-once` causes a provider failure and then a retry | With one provider, SERVER_ERROR gives **`needs_attention` (no retry)** and a 300 s cooldown, so the **next** apps stay `queued` (no re-run on the sync queue) until time passes and the sweep runs. | AiReviewAnalyzer.php:274-321; AiReviewRunner.php:88-112; ProviderRouter.php:39-54 |
| S5.3 | 36 credits per app (20 review + 8 pages × 2), reserve and consume pairs | Only `application_review` is billable. `document_analysis` and `ocr_page` cost 0 and are counted once per file hash per org. The gate reserves the review only. With enforcement `off` (default) there is **no reservation**, and with commercial disabled there is no metering at all. | seed migration 2026_12_01_000004:18-22; AiReviewMetering.php:46-131; CreditGate.php:41 |
| E-6 | Retry attempt is `retry` class with 0 credits | `retry` only when a customer event already exists for the same review and input. A success after a failed attempt is `customer`, so it is charged. | UsageClassifier.php:17-25 |
| S5.5 / NEG-13 | 422 with required, available and shortfall | The controller sends them, but `program.response` **drops** them; the client sees only the message. Internal reviewers skip the check. No USD→KES conversion. | RoundReviewerController.php:655-678,1103-1124; StandardizeProgramMutationResponse.php:36-45 |
| S2.7 / S5.5 | C fee "100 USD" | Order `currency` is hard-coded 'KES'. Pivot `fee_currency` ENUM('kes','usd') rejects 'USD' or 'KES' on SQLite, giving 500. | RoundReviewerController.php:1055,1083; migration 2026_02_27_064842:32 |
| NEG-14 | Score above range gives 422 | **Accepted (201).** There is no max or score_range check, and the total can exceed 100. | ApplicationScoreController.php:94-119 |
| NEG-14 | Scoring an app not in the round gives 422 | There is no round in the URL; the app's current round is used. A non-member reviewer gets **403** "Unauthorized". A member who is not assigned gets **403** "This application is not assigned to you for review.". A finalized round gives 422. | ApplicationScoreController.php:37-81 |
| NEG-14 (Q-REVSCORE) | Record whether a non-assigned reviewer can score | **No:** 403. The program owner (`program.user_id` only) can score any app with no assignment, even after the review period, until finalize. | ApplicationScoreController.php:62-90 |
| S5.6 | Several scorers average | Possible only as owner plus the assigned reviewer. Averages are correct for A.7. `is_eligible_to_advance` is frozen at scoring time. | ScoreAverager.php:29-46 |
| S5.7 | Delivered automatically when all assigned apps are scored | Fee-0 reviewers: when all are done. **Paid reviewers: when the minimum is reached**, even if some assigned apps are unscored. | ApplicationScoreController.php:224-253 |
| S5.7 | B resubmits and re-delivers | Re-scoring does not re-deliver; it needs an explicit POST `reviewer-orders/{order}/deliver`. The PO notification differs: first `reviewer.scoring_complete` to the team, then `reviewer.work_delivered` to the owner. | ApplicationScoreController.php:241-243; ReviewerOrderController.php:120-172 |
| S5.5 (risk) | start-review leaves delivered orders alone | start-review sets the order to `in_progress` unconditionally, which can undo `delivered` or `modification_requested`. | RoundReviewerController.php:685 |
| S6.1 | `awarded_at` set at finalize | **Not set**; the line is commented out. It is set later at funding activation. | ProgramRoundController.php:1119; ProgramMilestoneController.php ~723-729 |
| S6.1 | One PO "awardees selected, funding setup ready" | `program.awarded` is sent **twice** to every ProgramTeam member. | ProgramRoundController.php:1171; RoundFinalizationService.php:58 |
| S6.1 | APP-006 not selected "by cap" | Selection is correct, but the history note is "low avg score" for cap drops as well. | ProgramRoundController.php:1148-1163 |
| S6.1 (risk) | Awarded apps listed as advanced | GET `.../applications/advanced` reads history outcome `advanced`; awarded apps (outcome `awarded`) are missing. | ApplicationRoundProgressController.php:443 |
| E-4 (Q-AWARDEDAMT) | Check `awarded_amount` | It is **0** at finalize (sum of milestones that do not exist yet) and is set at funding activation. **FINDING.** | ProgramRoundController.php:1115-1117 |
| NEG-15 | Finalize again 422; non-owner 403; R1 per Q-ROUND1FIN | 422 "Round already finalized" ✓. 403 "Unauthorized" ✓. R1 (manual) finalizes once all R1 apps are decided, a next round exists, and today is after review_period_end. | ProgramRoundController.php:913-984 |
| S6.1 / S13.5 timing | Finalize and "scored" notice once the review period has passed | Finalize, approve and the ai_only sweep notice work only from **the day after** `review_period_end` (startOfDay comparisons). Scoring is allowed through that day. | ProgramRoundController.php:927-933; ReviewerOrderController.php:357-363; AiReviewsSweep.php:91-93 |
| S6.2 | Pay A, B and C: STK from PO phone 254700000001, callback 1, W2W, callback 2, then completed; polling pending → leg1_processing → completed | **One leg only**: W2W from the org main LIPR account (`organizations.lipr_wallet`) to the reviewer `users.lipr_wallet`. No STK, no phone, no second leg; `leg1_processing` is never set; the leg2 route method is **missing** (500). Internal A and B have fee 0, so **only C is paid**. Orders must be **approved** first (approve only after the review period). | ReviewerPaymentService.php:21-160; LiprW2W.php:131-171; routes/api.php:38 |
| S6.2 (risk) | The callback works offline | The callback makes a live call to api.frankfurter.dev (`KesToUsd`). Without a stub, a curl error leads to a TypeError and 500. | MpesaCallbackController.php:458-468; CurrencyConverter.php:7-45 |
| NEG-16 | Reviewer with no wallet gives 422 | **200** with a `problems` entry plus a `reviewer.payout_setup_needed` notice. Retry is POST `reviewer-payments` after setting `users.lipr_wallet`. | ReviewerPaymentService.php:95,120-128; ProgramRoundController.php:1264-1286 |
| NEG-16 | STK failure (…002) gives failed then retry | There is no STK. The equivalents are a W2W refusal (`failed`, problem text) or a non-successful callback (`failed` plus `reviewer.payment_failed`). Failed orders are retried by POST `reviewer-payments`. | ReviewerPaymentService.php:145-151; MpesaCallbackController.php:538-548 |
| NEG-16 | Duplicate callback, no double transfer | ✓ 200 "Already processed" once the order is completed. | MpesaCallbackController.php:479-482 |
| S13.1 | No reviewers, no orders, no fee wallet check; AI rows `source=ai`, `scored` | ✓ ai_only forces `owner_only` (adding a reviewer gives 422), start-review gives 422, and the AI row's reviewer is the AI system user. | AiRoundSettings.php; RoundReviewerController.php:116-118,620-622; AiScoringService.php:56-70 |
| S13.5 | Move the clock to `review_period_end`, run the sweep, get ONE "round scored by AI, please finalize" | One `ai_review.round_scored` ("Round Scored by AI\n{round} has been scored by AI. Please review and finalize."), but **only from the day after** review_period_end, with nothing in flight and every app scored with a ready review. Otherwise an "attention" notice asking for manual scoring, which ai_only forbids. | AiReviewsSweep.php:90-129 |
| E-7 | Human score on APP-006 (70.6) replaces the AI score | **Blocked:** 422 "This round is scored by the AI only, so scores cannot be entered or changed by hand." Precedence exists only in `ScoreAverager`. | ApplicationScoreController.php:44-46; ScoreAverager.php:15-26 |
| S13.8 manual | Percentages A=60, B=40; one assign call gives A 4 and B 3 | Percentages are only checked to be ≤ 100 in total and are never used. Manual assignment needs one call **per reviewer**, accepted reviewers, and a published round. | RoundReviewerController.php:398-531,1027-1041 |
| S13.8 round-robin | Assignment follows acceptance order; new apps are routed per spec | The reviewer who accepts takes **all** waiting apps; later reviewers get only new arrivals. New **first-round** applications go to the least-loaded reviewer (not strict rotation). Nothing routes apps into a later round. | RoundReviewerController.php:828-860; ProgramApplicationController.php:1032-1100 |

---------------------------------------------------------------------------------------------------

## 13. Other risks seen in this slice
- **Unique-key 500s.** A duplicate external reviewer on a round (store) and manually assigning an app held by another reviewer both return 500 "Something went wrong." instead of 422.
- **Document exclusion by substring.** `isExcluded` matches "id" anywhere in the slug, so labels such as "Provide your business plan" are never read by the AI (DocumentExtractor.php:332-341).
- **Privacy of lists.** `reviewer/assigned-rounds` returns every application in the round, with answers and documents, to any accepted reviewer (RoundReviewerController.php:702-728). The active, advanced and not_selected round lists have no owner check.
- **Tie details hidden.** On a finalize tie the 422 keeps only the message text; the `tie` object is dropped by the middleware.
- **Division by zero.** `finalizeScoredRound` with `max_awardees` null and `funding_per_business` 0 or null raises DivisionByZeroError (an Error, not an Exception), which returns 500.
- **Unsafe callback.** The reviewer-payment callback marks any listed order paid without checking that `pay()` started it. It debits the program wallet by the callback amount, not the order fee.
- **Untrusted test.** `tests/Feature/ReviewerPaymentTest.php` asserts colours, messages and a 403 that do not match the current code. Do not use it as a reference.
- **Two owner tests.** `ProgramAccess::owns` (team roles, including viewer) and the strict `program.user_id ===` test (scores, payment-status) disagree. An organization editor who did not create the program counts as a "reviewer" in scoring, so they need a pivot row or get 403.
