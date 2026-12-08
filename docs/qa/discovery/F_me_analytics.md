# F: Monitoring and evaluation, site visits, analytics

Scope: S11.1 to S11.7, S12.1 and Appendix A.9. Related notes on S10.2, S10.3 and S6.2 are included where the code affects them.
Source of truth: the working tree at `d:\Projects\Tujitume Split\tujitume-api` on 2026-12-06. Every path is relative to the repo root, and line numbers come from the current working tree.
No repo files were changed while writing this.

The date examples assume the default `config/flow_test.php` d0 of `2027-03-01 09:00` UTC. That gives:
- D+175 = 2027-08-23
- D+180 = 2027-08-28
- D+205 = 2027-09-22
- D+260 = 2027-11-16
- D+262 = 2027-11-18

---------------------------------------------------------------------------------------------------

## 0. Rules that apply to every endpoint below

### 0.1 Routing
- `routes/api.php:53` opens `prefix('v1')`. Line 65 adds `auth:sanctum, extend-token, throttle:api, format.dates`. Line 87 requires `routes/api/v1/programs.php`.
- `routes/api/v1/programs.php:50` adds `prefix('/programs')->middleware(['program','program.response'])`.
- The M&E group is `prefix('monitoring')` (programs.php:362-399). Every M&E URI therefore starts with **`/api/v1/programs/monitoring/`**.
- LIPR callbacks have no `v1`: `/api/lipr-callback/...`, middleware `lipr.callback` (routes/api.php:23-51).
- Throttle: 120 requests per minute per user id, or per IP when signed out (`app/Providers/RouteServiceProvider.php:29-31`). The `api` group also has `SubstituteBindings` and `ParseMultipartFormData`.
- Route-model binding:
  - `{app}` and `{application}` bind ProgramApplication.
  - `{checkpoint}` binds MECheckpoint, `{submission}` MESubmission and `{file}` MESubmissionFile.
  - `{visit}` binds MESiteVisit, `{order}` ReviewerOrder and `{program}` Program.
  - An unknown id gives 404 `{"success":false,"code":"not_found","message":"Resource not found."}` (app/Exceptions/Handler.php:59-66).
- No token gives 401 `{"message":"Unauthenticated."}` (Handler.php:75).

### 0.2 `program` middleware (`app/Http/Middleware/Api/ProgramMiddleware.php:20-54`)

This middleware runs first, before `program.response`, so its refusals are never rewrapped.

**KYC gate.** A user with `user_type_id 4`, organization role `super-admin` and KYC not verified gets 403 `{"message":"KYC verification is required to access program functionality.","status":403}`.

**Role check.** It then calls `OrganizationPermission::check($request,'programs')` (`app/Service/Organization/OrganizationPermission.php:222-238`).

Who passes:
- A user with no company role (`roleOf` is null) passes and is governed only by the controller. That covers the applicant, a Business Coach with no organization, and someone on another account with no organization.
- PERSONAL_ROUTES (lines 54-62) are open to every active role:
  - `monitoring/checkpoints/{checkpoint}/submit`
  - `monitoring/site-visits/{visit}/accept`
  - `monitoring/site-visits/{visit}/propose-fee`
  - `monitoring/site-visits/{visit}/decline`
  - `monitoring/site-visits/{visit}/submit`

Role abilities (lines 31-38):

| Role | Abilities |
|---|---|
| owner, super_admin | everything (`*`) |
| editor | view, create, edit, review |
| viewer | view |
| internal_reviewer | view, review |
| none | nothing |

Ability needed per request (`abilityFor`, lines 180-210):

| Request | Ability |
|---|---|
| DELETE | `delete` |
| GET | `view` |
| other POST or PATCH | `edit` |

No M&E path is in REVIEW_ROUTES (lines 78-86), so verify, request-changes and approve all need `edit`.

Refusals:
- A denied role gets 403 `{"success":false,"code":"forbidden","message":"Your role doesn't allow this action.","error":"Your role doesn't allow this action."}`.
- Role `none` gets the same shape with the message "Your access to this organization has been deactivated."

### 0.3 `program.response` (`app/Http/Middleware/Api/StandardizeProgramMutationResponse.php:18-53`)

What it touches:
- A `ValidationException` that leaves the controller becomes 422 `{"success":false,"message":"Validation failed.","errors":{field:[msg]}}`.
- It only rewrites POST, PUT, PATCH and DELETE JSON responses that have **no `success` key**. GET responses are left raw.

How it rewrites:
- **Status 400 or higher** becomes `{"success":false,"message": message ?? error ?? "Request failed.","errors": errors ?? error ?? null}`. Every other key is dropped.
  - A controller `{"error":"Unauthorized"}` 403 on a POST therefore becomes `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`.
  - A controller 500 `{"message":"Something went wrong, please try again later."}` becomes `{"success":false,"message":"Something went wrong, please try again later.","errors":null}`.
- **Status below 400:** remove `message` and `status`. If `data` is then the only key left, it becomes the data; otherwise the whole remainder does. The result is `{"success":true,"message":...,"data":...}`.

`ApiResponseResource` (`app/Http/Resources/ApiResponseResource.php:40-67`):
- `new ApiResponseResource($msg,$data,$status)` serializes as `{"success": status<400, "message": msg, "data": data, "status": status}` and sets the HTTP status.
- It is never wrapped again, because it already has `success` and `data`.
- Most M&E controllers return this. Where they do not, the raw shape is noted below.

### 0.4 Date formatting (`format.dates`)

Source: `app/Http/Middleware/FormatDatesForUser.php:15-37` and `app/Support/UserDateFormatter.php:79-127`.

**Keys affected.** Every JSON string under a key matching `/(?:^|_)(?:date|dob|deadline)(?:$|_)|(?:_at|_on)$/i` is rewritten.

**Dates.** `YYYY-MM-DD` values are written in the user's `user_settings.date_format`. The default `DD/MM/YYYY` gives `23/08/2027`.

**Timestamps.**
- Values starting `YYYY-MM-DD` followed by `T` or a space are written as `<format> H:i:s`.
- They are moved into the user's time zone, unless the value is exactly midnight UTC. The zone is `user_settings.timezone`, else the `X-Timezone` header, else Africa/Nairobi.

**Never rewritten.**
- `application_opens_at`, `application_closes_at`, `opens_at`, `closes_at`, `starts_at` and `ends_at` stay ISO.
- The key `at` does not match, so the wallet ledger's `at` stays ISO.

**M&E keys that are affected:** due_date, sent_at, start_date, created_at, updated_at, submitted_at, reviewed_at, delivered_at, approved_at, accepted_at, paid_at, fee_proposed_at, deadline, visit_date, date (success_metrics and evidence_coverage), applied_at, completed_at, monitoring_closed_at.

**Harness tip:** set `user_settings.date_format='YYYY-MM-DD'` and `timezone='UTC'` for the PO, the applicant and reviewer C. Otherwise assert in d/m/Y.

### 0.5 Two different "owner" tests

**`ProgramAccess::owns($program)`** (`app/Service/Program/ProgramAccess.php:37-53`) is true for:
- the program creator (`programs.user_id`);
- a `user_type_id 4` user in the program's organization who is the organization owner;
- or such a user holding a role in `['super_admin','super-admin','admin','editor','viewer']`.

It is used by: create, send, update and delete checkpoint; verify; request-changes; delete-submissions; assign; owner-orders; answer-fee; site-visit request-changes, approve, reject and retry; close-monitoring.

**Strict creator only** (`program->user_id === auth()->id()`), so other team members are refused:
- the checkpoint list (MEController.php:34);
- `showSiteVisit` (SiteVisitController.php:427);
- the analytics overview and impact (MEAnalyticsController.php:21,38);
- `paymentStatus` (ReviewerOrderController.php:372);
- `submit` and `deleteSubmissionFile` for organization respondents (MEController.php:368, 256);
- the `reviewer.work_delivered` notification, which goes to `program->owner` only (SiteVisitController.php:398).

**Harness rule:** the PO must be the program creator.

### 0.6 Notifications, storage, FX and LIPR

**Notifications.** `ProgramNotificationService::send(event, recipients, data)` writes an in-app `notifications` row and sends an email.
- The row has type `program` and text = title + "\n" + sentence.
- Controllers create the service with `new` (`app/Http/Controllers/Controller.php:36`), so it cannot be swapped in the container. Assert on `notifications` rows and the mail log.
- `ApplicationCompletion` uses `app(ProgramNotificationService::class)`.

**Storage.**
- Files go to the `s3` disk through `FileUploadService::saveFile` (`app/Service/File/FileUploadService.php:8-33`), at `<dir>/<uuid>.<ext>`.
- `MESiteVisitFileResource.php:20-22` calls `Storage::disk('s3')->temporaryUrl()` with **no try/catch**. If the disk cannot sign URLs, any response that includes site-visit files fails with 500.
- `MESubmissionFileResource.php:31-40` has a try/catch, so `file_url` is null on failure.

**FX.**
- `Controller::__construct` (Controller.php:46-48) resolves `CurrencyConverter` from the container and calls `UsdToKes()` on every request.
- The reviewer-payment callback also calls `KesToUsd()` (MpesaCallbackController.php:469).
- Note: `MEAnalyticsController` does not call `parent::__construct`.

**LIPR.**
- `ReviewerPaymentService` is method-injected into `approveOrder` and `retryPayment`. Its `LiprW2W` comes from the container.
- `LiprW2W::sendReviewerPayment` uses raw curl to `services.lipr.base_path` and creates `LiprAuthService` with `new`.
- Two ways to fake it: bind a fake `LiprW2W`, or use the sandbox stub. The stub answers `/partners/v1/auth/token` and transfers with `{"status":200}` (tests/Flow/Support/lipr-stub-server.php:54-106).

**Callback signature.**
- The URL carries `?sig=hash_hmac('sha256', '/lipr-callback/reviewer-payment', services.lipr.callback_secret ?: app.key)`, signed on the path after `/api` (`app/Service/LiprMpesa/LiprCallback.php:14-37`).
- `VerifyLiprCallback.php:16-24` refuses a bad signature with 403 `{"message":"Invalid callback signature."}`.
- Set `services.lipr.verify_callbacks=false` to skip the check.
- `tests/Flow/Support/LiprSimulator.php:47-63` builds the callback body from the stubbed request (requestId, transaction{id, reference, transactionStatus, amount, currency}, metadata).

### 0.7 Number types
- DECIMAL columns: MySQL returns strings, SQLite returns int or float. Examples:
  - `program_applications.awarded_amount` decimal(15,2) gives `"950000.00"` on MySQL. It has no cast.
  - `m_e_site_visits.gps_lat` decimal(10,7) gives `"-1.2921000"` on MySQL.
- `ReviewerOrder` casts `fee_amount`, `fee_kes` and `proposed_fee` to float (app/Models/ReviewerOrder.php:27-39). JSON `80.0`.
- `Disbursement.amount` is `decimal:2`, a string. A collection `sum()` of these gives a float, written in JSON as `950000.0`.
- `round()` results are floats: `66.7` and `100.0`. A branch with no data returns the int `0`.
- Laravel `assertJsonPath` uses `assertSame`, so compare with the exact type.

---------------------------------------------------------------------------------------------------

## 1. Enums and colours

### Checkpoints (`m_e_checkpoints`)

**status:** enum `pending` (default), `submitted`, `verified`, `changes_requested` (migration 2026_07_23_102444:30).
- API checkpoint lists return `ApiContract::statusMeta('me_checkpoint', s)` = `{value, label: Str::headline(value), color}` (`app/Support/ApiContract.php:29-39`).
- Colours from `config/status.php:72-74`:

  | value | label | color |
  |---|---|---|
  | pending | Pending | neutral |
  | submitted | Submitted | info |
  | changes_requested | Changes Requested | warning |
  | verified | Verified | success |

**type:** string(40). Validation allows `monitoring, reporting, meeting, site_visit, milestone_review, financial_audit, kpi_assessment, impact_evaluation, disbursement_approval, closure_review` (MEController.php:83). Anything else, for example `evaluation`, gives 422.

**respondent:** string(30), DB default `applicant`. Validation allows `applicant, organization, site_visit_officer`.

### Submissions and files
- **`m_e_submissions.status`:** enum `draft` (DB default; the API never writes it), `submitted`, `verified`, `changes_requested`. It is returned **raw** (MESubmissionResource.php:29).
- **`m_e_submission_files.file_type`:** `document, photo, video, photo_video, beneficiary_list, other` (`MESubmissionFile::FILE_TYPES`, MESubmissionFile.php:14; migration 2026_11_26_000101).

### Site visits (`m_e_site_visits`)
- **status:** enum `scheduled` (default), `completed`, `cancelled`. Returned **raw**.
- `config/status.php:76-78` has colours `me_site_visit` (info/success/danger), but no M&E response applies them.
- **assign_type:** enum `internal` (default), `external`, `third_party_audit`.

### Reviewer orders (`reviewer_orders`, migration 2026_09_01_000000)

| Column | Values |
|---|---|
| order_type | `round_review`, `site_visit` |
| fee_type | `flat`, `per_application` |
| currency | `KES` (default), `USD` |
| work_status | `pending`, `assigned` (DB default), `in_progress`, `delivered`, `modification_requested`, `approved`, `rejected` |
| acceptance_status | `pending`, `accepted`, `declined` |
| payment_status | `unpaid`, `pending`, `leg1_processing`, `completed`, `failed` |
| fee_status (string 30) | null, `pending_owner`, `accepted`, `declined` |

Colours:
- `reviewer_order`: pending neutral, assigned warning, in_progress warning, delivered info, modification_requested warning, approved success, rejected danger.
- `reviewer_payment`: unpaid neutral, pending warning, leg1_processing warning, completed success, failed danger.
- They are only applied in `GET /programs/reviewer/orders`. The site-visit resource returns raw values.

### Applications
- `program_applications.status` (migration 2026_11_27_000901): draft, pending, under_review, approved, rejected, waitlisted, awarded, in_monitoring, completed, withdrawn. It also adds `monitoring_closed_at` and `monitoring_closed_by`.
- Colours: awarded success, in_monitoring warning, completed success.

---------------------------------------------------------------------------------------------------

## 2. Checkpoints

### 2.1 GET /api/v1/programs/monitoring/applications/{app}/checkpoints → `MEController@indexCheckpoints` (MEController.php:31-70; route programs.php:364)

**Access:**
- Middleware ability `view`.
- The controller allows the **strict creator** (line 34), the applicant (`app.user_id`, line 35), or a member assigned a sent organization checkpoint of this app (lines 36-41).
- Anyone else gets 403 raw `{"error":"Unauthorized"}`. This is a GET, so it is not rewrapped.

**What each actor sees:**
- The creator sees all checkpoints, including unsent ones.
- The applicant sees only `respondent='applicant'` checkpoints that have `sent_at` set (line 49).
- An assignee sees only their checkpoints.
- Rows are ordered by `display_order` (default 0).

**200 response:**
```
{"success":true,"message":"Checkpoints fetched successfully","data":{
  "business_location": {"id","location","lat","lng"} | null,
  "checkpoints": [ MECheckpointResource ]},"status":200}
```

**MECheckpointResource** (`app/Http/Resources/Program/Monitoring/MECheckpointResource.php:15-44`):
- **Every field uses `whenHas`.** A key is omitted when the model has no such attribute. This matters for create (2.2).
- Keys:
  - `id, checkpoint_name, type`
  - `due_date` (Y-m-d, then format.dates)
  - `requirement, checkpoint_description`
  - `require_site_visit` (bool cast)
  - `meeting_required` (NOT cast: 0/1 from the DB)
  - `meeting_id, kpis_to_track, evidence_required, submission_fields, custom_submission_fields`
  - `display_order, respondent`
  - `assigned_to` (`{id,name}` or null)
  - `sent_at` (ISO, then format.dates)
  - `status` (statusMeta)
  - `submission`: MESubmissionResource when loaded, else null
  - `site_visit`: MESiteVisitResource when loaded, else null
- `should_notify_applicant` is not in the resource.

**MESubmissionResource** (MESubmissionResource.php:15-36):
- `id, written_report, kpi_actual_values, beneficiary_list, custom_field_values`
- `submitted_by` (`{id,name}`, only when `submitter` is loaded; the list loads it)
- `submitted_by_id`
- `status` (RAW)
- `reviewer_note, flagged_items`
- `reviewed_at, submitted_at` (ISO)
- `files` (MESubmissionFileResource: `id, file_type, file_path, original_filename, file_size, file_url, mime_type, created_at`)

**MESiteVisitResource** (MESiteVisitResource.php:33-80):
- `id, inspector, start_date, location, gps_lat, gps_lng, confirm_location (bool), objective, kpi_targets, data_collection_fields`
- `objectives_assessment, observed_actions, evidence_found, risk_notes, recommendation_notes, visit_comments`
- `status` (RAW), `assign_type, email`
- `reviewer`: `{id, first_name, last_name, email, image, lat, lng, service_location, price, service_name}`. The last five come from the reviewer's first `project_management` or `business_coaching` service.
- `checkpoint`: `{id, checkpoint_name, type, due_date (Carbon, so ISO midnight then format.dates "dd/mm/yyyy 00:00:00"), requirement, require_site_visit, status (RAW)}`
- `files`: MESiteVisitFileResource: `id`, `file_path` (**this is a temporary URL, not the path**), `original_filename, mime_type, created_at`
- `order`: `{id, work_status, acceptance_status, payment_status, fee_amount, currency, fee_status, proposed_fee, modification_note, flagged_items, delivered_at, approved_at}` or null

### 2.2 POST /api/v1/programs/monitoring/applications/{app}/checkpoints → `MEController@storeCheckpoint` (MEController.php:73-135; route programs.php:365)

**Request:** JSON (multipart also works; booleans then need `1` or `0`).

**Who:**
- Middleware `edit`: owner, super_admin and editor pass. Viewer and internal_reviewer get the forbidden 403.
- Then `ProgramAccess::owns`.
- Effective creators: the program creator, the organization owner, and super_admin, super-admin, admin or editor team members.
- Anyone else gets 403 `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`. That includes the applicant, a coach, or another organization.

**Rules, verbatim (lines 81-98):**
```
'checkpoint_name'          => 'required|string|max:255',
'type'                     => 'required|in:monitoring,reporting,meeting,site_visit,milestone_review,financial_audit,kpi_assessment,impact_evaluation,disbursement_approval,closure_review',
'respondent'               => 'sometimes|in:applicant,organization,site_visit_officer',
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
```

**Gotchas:**
- `should_notify_applicant` is **required whenever `require_site_visit` is present, even when it is `false`**. `false` counts as present for `required_with`.
- **Respondent default (line 102):** `respondent = given ?? (require_site_visit ? 'site_visit_officer' : 'applicant')`.
  - CP1 (`require_site_visit:true`) therefore defaults to `site_visit_officer`.
  - The applicant would then neither see CP1 nor be allowed to submit it (403).
  - **Send `"respondent":"applicant"` for CP1.**
- `send` defaults to **true** (line 103), so `sent_at=now()` at creation. The frontend creates with `send:false` and then calls `/send`.
- The shape of the items in kpis_to_track, evidence_required and submission_fields is not validated.
- No due-date rule: past dates are accepted.
- **No precondition on the application:** checkpoints can be created on any application status, not only funded ones. The tests create them on `pending` applications.

**Side effects:**
- Creates an `m_e_checkpoints` row. `status` is not written, so the DB default is `pending`.
- If sent and require_site_visit and should_notify_applicant: `applicant.site_visit_planned` to the applicant (title 'Site Visit Planned').
- If sent and respondent is `applicant`: `applicant.checkpoint_sent`. Title 'New Monitoring Checkpoint', text "A new monitoring checkpoint, {checkpoint_name}, is ready for you on {program}. Open it to see what to submit."

**201 response:**
```
{"success":true,"message":"Checkpoint created successfully","data":{MECheckpointResource},"status":201}
```
- **`data.status` is ABSENT.** The new model has no `status` attribute, and `whenHas` omits it. Read the status from the list (2.1).
- Keys for unsent fields are absent too. `assigned_to` is null. `submission` and `site_visit` are absent because they are not loaded.

**Errors:**
- 422 `{"success":false,"message":"Validation failed.","errors":{...}}`. An invalid type gives `"errors":{"type":["The selected type is invalid."]}`.
- Any other exception gives 500 `{"success":false,"message":"Something went wrong, please try again later.","errors":null}`.

### 2.3 POST /api/v1/programs/monitoring/checkpoints/{checkpoint}/send → `MEController@sendCheckpoint` (MEController.php:170-247; programs.php:368)

**Request:** JSON, body optional.

**Who:** middleware `edit`, then `owns`. Otherwise 403 'Unauthorized' (wrapped).

**Rules (lines 179-187):**
- `assigned_to`: `sometimes|nullable|integer`, plus `Rule::exists('organization_user_roles','user_id')` scoped to the same organization, `status='active'`, and not the program owner.
- If `assigned_to` is given and respondent is not `organization`: 422 "Only organization checkpoints can be assigned to a team member." (line 189).

**Effect:**
- Sets `sent_at` once. Sending again only changes the assignee.
- On first send:
  - `applicant.checkpoint_sent` (respondent applicant);
  - `applicant.site_visit_planned` (require_site_visit and should_notify_applicant);
  - `reviewer.site_visit_assigned` to the visit's reviewer if an order exists with `acceptance_status='pending'`.
- A newly assigned member gets `organization.checkpoint_assigned`.

**200 response:** `{"success":true,"message":"Checkpoint sent","data":{MECheckpointResource fresh, includes status},"status":200}`.

### 2.4 PATCH /api/v1/programs/monitoring/checkpoints/{checkpoint} → `MEController@updateCheckpoint` (MEController.php:271-321; programs.php:369)

**Who:** middleware `edit`, then `owns`.

**Rules (lines 279-292):** the same fields as create but `sometimes`, plus `'custom_submission_fields' => 'nullable|array'`. There is no `should_notify_applicant`, `meeting_*` or `send`.

**Effect:**
- Updates the checkpoint. There is **no status guard**: a verified checkpoint can be edited.
- If a visit exists and its order is not delivered or approved, the visit is re-copied:
  - `kpi_targets` from kpis_to_track;
  - `data_collection_fields` from submission_fields plus evidence_required;
  - `objective` from requirement;
  - location and GPS fall back to the business.
  - Earlier officer answers (`actual` and `value`) are kept by label, kpi or name (`keepAnswers`, lines 327-342).

**200 response:** 'Checkpoint updated successfully'. Errors are the same as 2.2.

### 2.5 DELETE /api/v1/programs/monitoring/checkpoints/{checkpoint} → `MEController@deleteCheckpoint` (MEController.php:345-355; programs.php:370)

**Who:** middleware `delete`, so an **editor gets 403 forbidden**. Then `owns`.

**Effect:**
- Hard delete, with **no status guard**.
- The FK cascades delete submissions and visits.
- `reviewer_orders.site_visit_id` is set null, leaving an orphan order even if it was paid.

**200 response:** `{"success":true,"message":"Checkpoint deleted successfully","data":{"checkpoint_id":N},"status":200}`.

### 2.6 GET /api/v1/programs/monitoring/assigned-checkpoints → `MEController@assignedCheckpoints` (MEController.php:142-168; programs.php:367)

Lists the caller's sent `organization` checkpoints, with no other access check.

**200 response:**
```
{"success":true,"message":"Assigned checkpoints fetched","data":{"checkpoints":[{"id","checkpoint_name","type","status"(RAW),"needs_action"(pending|changes_requested),"require_site_visit","due_date","sent_at","app_id","program_id","program_title","startup_name"}]},"status":200}
```

---------------------------------------------------------------------------------------------------

## 3. Submissions

### 3.1 POST /api/v1/programs/monitoring/checkpoints/{checkpoint}/submit → `MEController@submit` (MEController.php:360-501; programs.php:373)

**Request:** multipart when files are included; JSON otherwise.

**Who:**
- This is a PERSONAL route, so the middleware never blocks an active role.
- The controller (lines 365-373) allows the applicant (`respondent=='applicant'` and `app.user_id==me`).
- For `respondent=='organization'` it allows the strict program creator or the assignee.
- **Nobody may submit a `site_visit_officer` checkpoint.**
- Others get 403 `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`.

**Preconditions, in order:**
1. The 403 check.
2. 422 "This checkpoint has not been sent yet" (line 376).
3. 422 "Checkpoint already verified" (line 380).

After program.response these are `{"success":false,"message":<msg>,"errors":<msg>}`.

**Rules, verbatim (lines 386-398):**
```
'written_report'            => 'nullable|string',
'kpi_actual_values'         => 'nullable|array',
'beneficiary_list'          => 'nullable|array',
'custom_field_values'       => 'nullable|array',
'files'                     => 'nullable|array',
'files.*.file'              => 'required_with:files|file|max:20480',
'files.*.file_type'         => 'required_with:files|in:' . implode(',', MESubmissionFile::FILE_TYPES),
'files.*.original_filename' => 'nullable|string',
'files.*.replace_file_id'   => 'nullable|integer',
```

**Multipart field names:**
- Files: `files[0][file]`, `files[0][file_type]`, `files[0][original_filename]`, `files[0][replace_file_id]`.
- KPI values: `kpi_actual_values[0][kpi]`, `kpi_actual_values[0][value]`.
- Beneficiaries: `beneficiary_list[0]`.
- An unknown file_type (for example `audio`) gives 422.

**Replace rules:**
- `replace_file_id` is only allowed while the earlier submission is `changes_requested`. Otherwise 422 errors.files "Files can only be replaced while changes are requested".
- The id must belong to this submission. Otherwise "A file to replace does not belong to this submission".

**Effect:**
- `updateOrCreate` on (checkpoint_id, app_id), so **resubmission reuses the same submission id**.
- It sets `submitted_by`, `written_report`, `kpi_actual_values`, `beneficiary_list`, `custom_field_values` (**each becomes null if omitted**), `status='submitted'` and `submitted_at=now()`.
- `reviewer_note` and `flagged_items` are left as they were.
- Files go to `s3` at `files/program/me/{checkpointId}/{uuid}.{ext}`.
  - **`original_filename = files[i][original_filename] ?? files[i][file_type] ?? client name`** (line 447). Without `original_filename` the stored name is "document" or "photo", not "receipts.pdf".
- Replaced rows are deleted, and their s3 objects are deleted after commit.
- The checkpoint status becomes `submitted` (line 471).
- Notification `checkpoint.submitted` goes to `ProgramTeam::members` (creator, organization owner, and super_admin, admin or editor team). Title 'Checkpoint Submitted', text "{actor} submitted {checkpoint_name} for {program}. Open it to verify the work or request changes."

**201 response:**
```
{"success":true,"message":"Submission created successfully","data":{MESubmissionResource with files},"status":201}
```
The submitter is not loaded, so `submitted_by` is absent. `status` is `"submitted"`. Multipart values arrive as strings, for example `{"kpi":"Jobs created","value":"12"}`.

**Errors:** validation gives 422 'Validation failed.'; other failures give 500.

### 3.2 POST /api/v1/programs/monitoring/submissions/{submission}/verify → `MEController@verify` (MEController.php:522-557; programs.php:374)

**Request:** JSON.

**Who:** middleware `edit`, then `owns`. Otherwise 403 wrapped.

**Rule:** `'reviewer_note' => 'nullable|string'`.
- Only `\Exception` is caught, so **a validation error here gives 500, not 422**.
- **No state guard:** a `changes_requested` or `draft` submission can be verified.

**Effect:**
- Submission: `status='verified'`, **`reviewer_note = given ?? null`** (this wipes the change-request note), `flagged_items=null`, `reviewed_by`, `reviewed_at`.
- Checkpoint becomes `verified`.
- `ApplicationCompletion::refresh(app)` (line 544).
- `checkpoint.verified` goes to the submitter. Title 'Checkpoint Verified', text "{checkpoint_name} for {program} was verified. Nothing more is needed from you."

**200 response:** `{"success":true,"message":"Submission verified successfully","data":{MESubmissionResource},"status":200}`.

### 3.3 POST /api/v1/programs/monitoring/submissions/{submission}/request-changes → `MEController@requestChanges` (MEController.php:560-600; programs.php:375)

**Request:** JSON.

**Who:** middleware `edit`, then `owns`.

**Rules, verbatim:**
```
'reviewer_note' => 'required|string',
'flagged_items' => 'nullable|array|max:100',
'flagged_items.*.field_id' => 'required|string|max:100',
'flagged_items.*.label' => 'required|string|max:500',
'flagged_items.*.note' => 'required|string|max:240',
```
A missing note gives 422 `errors.reviewer_note ["The reviewer note field is required."]`. There is no state guard.

**Effect:**
- Submission: `changes_requested`, `reviewer_note`, `flagged_items`, `reviewed_by`, `reviewed_at`.
- Checkpoint becomes `changes_requested`.
- `checkpoint.changes_requested` goes to the submitter (title 'Checkpoint Changes Requested').

**200 response:** 'Changes requested successfully' with MESubmissionResource.

### 3.4 DELETE /api/v1/programs/monitoring/submission-files/{file} → `MEController@deleteSubmissionFile` (MEController.php:249-268; programs.php:376)

**Who:**
- Middleware `delete`, so team editors are refused. The applicant has no role and passes.
- The controller allows the applicant (respondent applicant) or, for an organization respondent, the strict creator or the assignee.
- **The PO cannot delete an applicant's file** (403).

**Precondition:** the submission must be `changes_requested`. Otherwise 422 "Files can only be removed while changes are requested".

**Effect:** deletes the s3 object (errors ignored) and the row.

**200 response:** `{"success":true,"message":"File removed","data":{"file_id":N},"status":200}`.

### 3.5 DELETE /api/v1/programs/monitoring/checkpoints/{checkpoint}/submissions → `MEController@deleteSubmissions` (MEController.php:603-644; programs.php:378)

**Who:** middleware `delete`, then `owns`.

**Effect:**
- Deletes every submission, file row and s3 object of the checkpoint.
- The checkpoint becomes `pending`. There is no guard (a verified one is also reset) and no `ApplicationCompletion::refresh`.

**200 response:** 'Submissions deleted successfully', `data {checkpoint_id}`.

---------------------------------------------------------------------------------------------------

## 4. Site visits and their reviewer orders

### 4.1 POST /api/v1/programs/monitoring/checkpoints/{checkpoint}/site-visit/assign → `SiteVisitController@assignSiteVisit` (SiteVisitController.php:28-130; programs.php:381)

**Request:** JSON.

**Order of checks:**
1. `owns`, else 403 wrapped 'Unauthorized'.
2. `require_site_visit` false gives 422 `{"success":false,"message":"This checkpoint does not require a site visit","errors":"This checkpoint does not require a site visit"}` (lines 34-36).
3. Validation.
4. Reassign guard (lines 67-74): if an order exists with payment `pending`, `leg1_processing` or `completed`, or acceptance `accepted`, or work `delivered` or `approved`, you get 422 "An accepted, delivered, approved, or paid site visit cannot be reassigned."

**Rules, verbatim (lines 40-54):**
```
'reviewer_id' => 'required|exists:users,id',
'start_date'  => 'required|date',
'assign_type' => 'required|in:internal,external,third_party_audit',
'email'       => 'nullable|email|required_if:assign_type,external',
'data_collection_fields' => 'nullable|array',
'location'    => 'nullable|string',
'gps_lat'    => 'nullable|numeric',
'gps_lng'    => 'nullable|numeric',
'confirm_location' => 'sometimes|boolean',
'inspector'   => 'nullable|string',
'objective'   => 'nullable|string',
'kpi_targets' => 'nullable|array',
'reviewer_fee' => 'nullable|numeric|min:0',
```
- **There is no currency field.** The fee key is `reviewer_fee`.
- Any user id is accepted as reviewer. There is no check that the user is a coach.

**Defaults (lines 56-65):**
- objective: `checkpoint.requirement`
- kpi_targets: `checkpoint.kpis_to_track`
- data_collection_fields: submission_fields plus evidence_required
- location, gps_lat, gps_lng: from the business
- confirm_location: false

**Effect:**
- `MESiteVisit::updateOrCreate(['checkpoint_id'])` with `status='scheduled'`.
- `ReviewerOrder::updateOrCreate(['site_visit_id'])` (lines 82-102) with:
  - `organization_id = program->owner->organization_id`. **The column is NOT NULL with a foreign key, so a PO without `users.organization_id` gives 500.**
  - `order_type='site_visit'`, `fee_amount = reviewer_fee ?? 0`.
  - **`currency = program->currency ?: config('app.currency','KES')`.**
  - `work_status='assigned'`, `acceptance_status='pending'`, `payment_status='unpaid'`.
  - `deadline=start_date`; fee proposal fields null.
- **Notification only if the checkpoint is already sent** (lines 108-118): `reviewer.site_visit_assigned` to the reviewer.
  - Title 'Site Visit Assignment', subject 'New Site Visit Assignment'.
  - Text "You were assigned a site visit for {program}. Accept or decline the assignment."
  - The link comes from `siteVisitLink` (ProgramNotificationService.php:487-491): page `dashboard.reviewer[legacy]Org.siteVisitDetail` with `id` = visit id.
  - The bell sentence comes from `messageFor` (line 332). The config fallback (line 1268) is "You have been assigned a site visit for {program}."
  - If the checkpoint is not sent yet, the reviewer is told at `/send`.

**201 response:** `{"success":true,"message":"Site visit assigned successfully","data":{MESiteVisitResource incl. checkpoint, files, order},"status":201}`.
- `data.status` is "scheduled".
- `data.order` is `{"work_status":"assigned","acceptance_status":"pending","payment_status":"unpaid","fee_amount":80.0,"currency":"KES",...}`.

### 4.2 POST /api/v1/programs/monitoring/site-visits/{visit}/accept → `SiteVisitController@acceptSiteVisit` (SiteVisitController.php:133-177; programs.php:383)

**Request:** no body.

**Checks, in order:**
1. Not the visit's reviewer: 403 wrapped 'Unauthorized'.
2. Checkpoint unsent: 422 "This site visit has not been sent yet. You will be told when the program owner sends it." (`notSentYet`, lines 327-332).
3. No order, or acceptance not `pending`: 422 "This site visit assignment cannot be accepted."
4. `fee_status=='pending_owner'`: 422 "Wait for the organization to answer your proposed fee, or the visit would be accepted at the original fee."

**When `fee_amount > 0`:**
- No `users.lipr_wallet` on the reviewer: 422 "Set up your wallet before accepting a paid site visit, so you can be paid when your report is approved."
- `required` = the sum of `fee_amount` of this program's other orders (`site_visit` or `round_review`; accepted; payment not completed; work not rejected) plus this fee.
- `available` = `program wallet balance`.
- If `available < required`:
  - `reviewer.accepted_insufficient_funds` goes to the team (title 'Funds Required to Start Reviews');
  - 422 `{"success":false,"message":"The program wallet cannot cover this visit fee yet. The program owner has been told to top it up.","errors":"<same>","required":80.0,"available":0.0,"shortfall":80.0}`. It already has `success`, so the figures are kept.

**Effect:**
- Order: `acceptance_status='accepted'`, `accepted_at`, `work_status='in_progress'`.
- `reviewer.site_visit_accepted` goes to the team.
- **No money is reserved.**

**200 response:** `{"success":true,"message":"Site visit assignment accepted.","data":{raw ReviewerOrder}}`.

### 4.3 POST /api/v1/programs/monitoring/site-visits/{visit}/propose-fee → `@proposeFee` (lines 224-241; programs.php:384)

**Checks:** reviewer only (403), then `notSentYet`.

**Rules:** `'proposed_fee' => 'required|numeric|min:0|max:99999999.99', 'note' => 'nullable|string|max:500'`.
- Acceptance not pending: 422 "A fee can only be proposed before the visit is accepted."

**Effect:**
- `proposed_fee`, `fee_status='pending_owner'`, `fee_proposal_note`, `fee_proposed_at`.
- `reviewer.fee_proposed` goes to the team.

**200 response:** "Fee proposal sent to the program owner." with data = order.

### 4.4 POST /api/v1/programs/monitoring/reviewer-orders/{order}/site-visit/answer-fee → `@answerFee` (lines 243-257; programs.php:385)

**Checks, in order:**
1. `owns` (403).
2. Not a site-visit order: 422 "This is not a checkpoint site visit order."
3. Rule `'decision' => 'required|in:accept,decline'`.
4. Not pending_owner or not pending acceptance: 422 "There is no proposed fee waiting for an answer."

**Effect:**
- accept: `fee_status='accepted'` and `fee_amount=proposed_fee`.
- decline: `fee_status='declined'`.
- `reviewer.fee_decided` goes to the reviewer.

**200 response:** "Fee proposal answered."

### 4.5 POST /api/v1/programs/monitoring/site-visits/{visit}/decline → `@declineSiteVisit` (lines 180-200; programs.php:386)

**Checks:** reviewer only, then `notSentYet`, then rule `'reason' => 'nullable|string|max:1000'`. Acceptance not pending gives 422 "This site visit assignment cannot be declined."

**Effect:**
- Order: acceptance `declined`, work `rejected`, `rejection_reason`.
- Visit becomes `cancelled`.
- `reviewer.site_visit_declined` goes to the team.

**200 response:** "Site visit assignment declined."

### 4.6 POST /api/v1/programs/monitoring/site-visits/{visit}/submit → `@submitSiteVisit` (SiteVisitController.php:343-419; programs.php:387)

**Request:** multipart (files) or JSON.

**Checks, in order:**
1. Strict `$visit->reviewer_id !== auth()->id()` (line 345): 403 wrapped `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`. This is the non-assigned-reviewer NEG.
2. `notSentYet` gives 422.
3. Order missing, not accepted, or work not in `in_progress` or `modification_requested`: 422 "Accept this site visit assignment before submitting its report." (lines 350-354).

**Rules, verbatim (lines 358-371):**
```
'objectives_assessment'  => 'nullable|string',
'observed_actions'       => 'nullable|string',
'evidence_found'         => 'nullable|string',
'risk_notes'             => 'nullable|string',
'recommendation_notes'   => 'nullable|string',
'visit_comments'         => 'nullable|string',
'kpi_targets'            => 'nullable|array',
'data_collection_fields' => 'nullable|array',
'gps_lat'                => 'nullable|numeric',
'gps_lng'                => 'nullable|numeric',
'files'                  => 'nullable|array',
'files.*'                => 'file|max:20480',
```
- **There is no `observations` field.** Use `observed_actions`. Unknown keys are silently ignored.
- Files are a flat `files[]` array with no MIME rule.

**Effect:**
- Each file goes to s3 `files/program/me/site-visits/{visitId}/{uuid}.{ext}`, with an `m_e_site_visit_files` row using the client `original_filename`.
- Visit gets the validated fields plus `status='completed'`.
- Order: `work_status='delivered'`, `delivered_at`.
- **The checkpoint status becomes `submitted` (line 395), even if it was already `verified`.**
- `reviewer.work_delivered` goes **only to `program->owner`**, the creator (lines 397-405).
  - Title 'Business Coach Work Submitted'.
  - Text "{reviewer_name} submitted their site visit work for {program}. Open Orders to review and approve it."

**200 response (not 201):** `{"success":true,"message":"Site visit report submitted successfully","data":{MESiteVisitResource},"status":200}`.

### 4.7 GET /api/v1/programs/monitoring/site-visits/{visit} → `@showSiteVisit` (lines 422-438; programs.php:388)

**Who:**
- The strict creator, the visit's reviewer, or the applicant (`application.user_id`).
- Anyone else gets 403 raw `{"error":"Unauthorized"}`. Organization team members who are not the creator are also refused.
- Anyone but the creator gets 422 raw `{"error":"This site visit has not been sent yet. ..."}` until the checkpoint is sent.

**200 response:** `{"success":true,"message":"Site visit details fetched successfully","data":{MESiteVisitResource},"status":200}`.

This satisfies S11.5's "applicant can view the visit".

### 4.8 GET /api/v1/programs/monitoring/reviewer/{reviewer_id}/site-visits → `@SiteVisits` (lines 440-457; programs.php:389)

**Who:** `{reviewer_id}` must equal the caller, else 403 raw `{"error":"Unauthorized"}`.

**Behaviour:**
- With paging, search, filter, sort or export parameters (`ReviewerLists::wanted`), it returns the `ReviewerLists::siteVisits` paged shape instead.
- Otherwise it lists only sent visits, ordered by `start_date` desc.

**200 response:** `{"success":true,"message":"Site visits fetched successfully","data":[MESiteVisitResource...],"status":200}`.
- `status` is raw: `completed`.
- `order.work_status` is `approved` and `order.payment_status` is `completed`, both raw.

### 4.9 GET /api/v1/programs/monitoring/programs/{program}/site-visit-orders → `@ownerOrders` (lines 460-472; programs.php:382)

**Who:** `owns`, else 403 raw.

**200 response:** raw `{"data":[ReviewerOrder with program, reviewer, siteVisit.checkpoint]}`, newest first, raw statuses.

### 4.10 Owner sends the visit back: POST /api/v1/programs/monitoring/reviewer-orders/{order}/site-visit/request-changes → `@requestChanges` (lines 203-222; programs.php:390)

**Checks, in order:**
1. Not a site-visit order (type `site_visit`, visit linked, same reviewer): 422 "This is not a checkpoint site visit order."
2. `owns` (403).
3. Work not `delivered`: 422 "Can only request changes to delivered work."

**Rules:** `modification_note` required|string|max:1000, plus the flagged_items rules from 3.3.

**Effect:**
- Order: `work_status='modification_requested'`, `modification_note`, `flagged_items`.
- **Visit goes back to `scheduled`.**
- **Checkpoint becomes `changes_requested`.**
- `reviewer.modification_requested` goes to the reviewer (title 'Modification Requested').

**200 response:** `{"success":true,"message":"Changes requested. The Business Coach has been told.","data":{order}}`.

**Same effect, other route:** `POST /api/v1/programs/reviewer-orders/{order}/request-modification` (ReviewerOrderController.php:175-197, site_visit branch). It uses `canDecide`, and answers "Changes requested." The not-delivered case gives 422 "Can only request modification on delivered work".

### 4.11 POST /api/v1/programs/monitoring/reviewer-orders/{order}/site-visit/approve → `@approveOrder` (SiteVisitController.php:275-306; programs.php:391)

**Request:** no body.

**Checks, in order:**
1. Not a site-visit order: 422.
2. `owns` (403).
3. Work not `delivered`: 422 "Can only approve delivered site visit work."

**Effect:**
- Order: `work_status='approved'`, `approved_at`.
- **The checkpoint becomes `verified` (line 287). `ApplicationCompletion::refresh` is NOT called.**
- `reviewer.work_approved` goes to the reviewer ('Work Approved' plus an emoji).
- If `fee_amount > 0`, it calls `ReviewerPaymentService::pay` (4.14). If that succeeds, `reviewer.payment_initiated` goes to the reviewer ('Payment Initiated').

**200 response, ALWAYS 200 even if the payment could not start:**
```
{"success":true,"message":"Site visit approved. Payment initiated." | "Site visit approved, but payment could not be started: <reason>",
 "data":{"payment":{"ok":true|false,"message":"Payment initiated."|<reason>},"data":{ReviewerOrder raw, payment_status "pending" on success}}}
```
The order sits under `data.data`, because two keys are left after program.response.

**Generic route refuses:** `POST /api/v1/programs/reviewer-orders/{order}/approve` answers 422 "Use the site visit approval action so payment is started correctly." for site-visit orders (ReviewerOrderController.php:254-256). `.../deliver` answers 422 "Submit the site visit report to deliver this order." (line 131).

### 4.12 POST /api/v1/programs/monitoring/reviewer-orders/{order}/site-visit/reject → `@rejectOrder` (lines 260-272; programs.php:392)

**Checks, in order:**
1. 422 not a site-visit order.
2. `owns`.
3. Not delivered: 422 "Only delivered site visit work can be rejected."
4. Rule `rejection_reason` required|string|max:1000.

**Effect:**
- Work `rejected`, visit `cancelled`. The checkpoint is left as `submitted`.
- `reviewer.work_rejected` goes to the reviewer.

**200 response:** "Site visit work rejected."

### 4.13 POST /api/v1/programs/monitoring/reviewer-orders/{order}/site-visit/retry-payment → `@retryPayment` (lines 309-324; programs.php:393)

**Precondition:** work `approved` and payment `unpaid` or `failed`. Otherwise 422 "Only approved site visits with an unpaid or failed payment can be retried."

**Response:** it calls `pay`.
- Success: 200 `{"success":true,"message":"Payment initiated.","data":{"payment":{...},"data":{order}}}`.
- Failure: 422 `{"success":false,"message":<reason>,"errors":null}`.

### 4.14 How the fee is paid (single W2W and one callback)

**`ReviewerPaymentService::pay`** (`app/Service/Program/ReviewerPaymentService.php:53-163`) works inside a transaction with a locked order and wallet. The error reasons, in order:
- "{name} has already been paid."
- "{name}'s payment is already being processed." (status `pending`)
- "{name}'s work is not approved for payment."
- "This site visit order is not linked to the assigned Business Coach."
- "{name} has no fee to pay."
- "{name} has no LIPR wallet set up yet, so they cannot be paid. We have reminded them to set one up." This also sends `reviewer.payout_setup_needed`.
- `OrganizationMainWallet::MISSING`: "Your organization wallet is not set up yet, so program payments cannot be sent. A Super Admin can set it up under Organization wallet." This happens when `organizations.lipr_wallet` of the program owner's organization is empty (`OrganizationMainWallet.php:27-43`).
- "This program has no wallet yet, so {name} cannot be paid from it."
- "The program wallet balance (KES {bal}) is too low to pay {name} KES {fee}. Top it up and try again." The label says KES whatever the currency, and the number is used without conversion.

**When every check passes:**
- `payment_status='pending'`.
- `LiprW2W::sendReviewerPayment(fee, reviewer.lipr_wallet, organizations.lipr_wallet, order)` (`app/Service/LiprMpesa/LiprW2W.php:131-207`) POSTs `{base_path}/partners/v1/wallets/transfer` with:
  `{requestId:'stk-YmdHis-uniqid', resultUrl: LiprCallback::url('/lipr-callback/reviewer-payment'), timeoutUrl: LiprCallback::url('/lipr-callback/timeout'), metadata:{listingId: order.id}, fromWallet: org main account, toWallet: reviewer wallet, amount: fee, narration:'Mobile Money Transfer'}`.
- Success needs the JSON body `status === 200`.
- Transfer refused: order `failed`, `{ok:false, message:'Something went wrong while sending this payment. Please try again.'}`.
- Exception: `failed`, 'The payment could not be started. Please try again.'
- Otherwise `{ok:true, message:'Payment initiated.'}`.

**Callback: POST /api/lipr-callback/reviewer-payment?sig=…** → `MpesaCallbackController@callbackForReviewerPayment` (MpesaCallbackController.php:459-558; routes/api.php:37).

Body read by `extractCallbackData` (lines 641-663):
- `transaction.reference`, `transaction.id`, `transaction.transactionStatus`, `transaction.amount`
- `requestId`
- `metadata.listingId` (an int or digit string, or `listingId=N` inside a string; lines 562-581)

Steps:
1. Records a `lipr_payments` row (firstOrNew by reference; `user_id 0`, purpose `transfer`).
2. A missing order gives 500.
3. An order already completed gives 200 `{"message":"Already processed"}`.
4. `Successful` (case-insensitive):
   - order `payment_status='completed'`, `paid_at`, `work_status='approved'`, `approved_at`;
   - **program wallet `balance -= callback amount` and `total_disbursed += amount`**;
   - reviewer balance updated (`reviewer_payment`);
   - transactions `reviewer_payment_sent` (owner) and `reviewer_payment_received` (reviewer), method `lipr`, reference = transaction.reference;
   - `reviewer.payment_completed` goes to the reviewer ('Payment Received' plus an emoji).
5. Any other status: `payment_status='failed'` and `reviewer.payment_failed` to the owner. Retry through 4.13.
6. Response 200 `{"message":"Callback received"}`.

Not set anywhere: `leg1_reference`, `leg2_reference`, `leg1_processing`.

**`POST /api/lipr-callback/reviewer-payment-leg2`** (routes/api.php:38) points at `callbackForReviewerPaymentLeg2`, **which does not exist**. With a valid signature it gives 500 (BadMethodCallException); without one, 403.

**Polling:** `GET /api/v1/programs/reviewer-orders/{order}/payment-status` → `ReviewerOrderController@paymentStatus` (lines 368-391; programs.php:286).
- Strict creator or reviewer; else 403 raw.
- Response raw `{"payment_status":"pending","message":"Processing payment...","updated_at":...}`.
- Messages: unpaid "Payment not initiated.", pending "Processing payment...", leg1_processing "Payment received. Transferring to reviewer...", completed "Payment completed successfully.", failed "Payment failed. Please retry."

**Reviewer's order list:** `GET /api/v1/programs/reviewer/orders` → `ReviewerOrderController@myOrders` (lines 26-40; programs.php:288).
- Site-visit orders appear only once their checkpoint is sent.
- Raw `{"data":[{...order, "work_status":statusMeta('reviewer_order'), "payment_status":statusMeta('reviewer_payment'), ...}]}`.

---------------------------------------------------------------------------------------------------

## 5. Analytics

### 5.1 GET /api/v1/programs/monitoring/applications/{app}/analytics/overview → `MEAnalyticsController@meOverview` (MEAnalyticsController.php:17-31; programs.php:396)

**Who:**
- The **strict creator** or the applicant.
- Anyone else gets HTTP 403 `{"success":false,"message":"Unauthorized","data":null,"status":403}`, including organization team members who are not the creator.

**200 response:** `{"success":true,"message":"Monitoring analytics overview fetched successfully","data":{...},"status":200}`.

`data`, from `ProgramMonitoringAnalyticsService::getMeOverview` (`app/Service/Program/ProgramMonitoringAnalyticsService.php:14-117`). Here *checkpoints* are all `m_e_checkpoints` of the app; *milestones* are `$app->program_milestones()`, every row with that `app_id` and **no `is_template` filter**; *disbursements* are the rows for those milestones.

**`top_stats`:**

| Key | Formula |
|---|---|
| `submission_completion` | round(count(checkpoints with status in submitted, verified) / count(checkpoints) × 100, 1), else 0 |
| `success_completion` | round(verified / total × 100, 1) |
| `average_it_progress` | round(milestones with **status === 'completed'** / milestones × 100, 1). This is the "milestone progress" tile (frontend label itProgress). |
| `funding_coverage` | round(sum(disbursements with status 'completed' .amount) / app.awarded_amount × 100, 1) |
| `approved_advances` | 1 if app.status is in awarded, in_monitoring or completed, else 0 |
| `follow_adjustments` | count(submissions with status 'changes_requested') |

**`flagged_items`:** an array of `{type,title,description}` objects, in this order:
1. `{"type":"error","title":"Missing evidence","description":"Complete evidence not submitted for {n} budget usage report(s)"}`. n = submissions with status `submitted` and no files.
2. `{"type":"review","title":"Budget variance","description":"Procurement spend above budget, review applicant budget classification for {n} milestone(s)"}`. n = milestones with amount > 0 and **status !== 'completed'**.
3. `{"type":"action","title":"Overdue checkpoints","description":"{n} checkpoint(s) past due date with no submission"}`. n = due_date < now and status `pending`.
4. `{"type":"action","title":"Deadline recommendation","description":"{n} checkpoint deadline(s) approaching within 7 days"}`. n = `due_date->diffInDays(now()) <= 7` and status `pending`.
   - Carbon 2.73 `diffInDays` is **absolute**, so checkpoints overdue by up to 7 days are counted too.

**`evaluation_summary`:**
- `qualifying_criteria`: checkpoints of type monitoring or reporting
- `on_hand_districts`: completed visits
- `past_comments`: submissions with `reviewer_note` not null
- `awardees`: 1
- `approved_applicants`: 1 if funded, else 0

**`latest_documents`:** up to 10 `m_e_submission_files` of the app, newest first, as `[{id, file_path, original_filename, file_type, created_at}]`. Site-visit files are not included.

### 5.2 GET /api/v1/programs/monitoring/applications/{app}/analytics/impact → `@applicationImpact` (lines 34-48; programs.php:397)

Same access rules. Message 'Application impact analytics fetched successfully'. `data` from `getApplicationImpact` (lines 119-248):

- **`summary_stats`:** `{programee_portfolio:1, stakeholder_efficacy:<submission file count>, impact_target_achievement: round(verified/total×100,1), evidence_submitted:<same file count>}`
- **`operational_completion`:** `{percentage: round(milestones status 'completed'/total×100,1), completed, total}`
- **`success_metrics`:** checkpoints sorted by due_date, as `[{date: due Y-m-d, checkpoint: name, cumulative_progress: verified 100 | submitted 50 | else 0, problems_kpis: count(kpis_to_track), review_early: 1 if submission.reviewed_at < due_date else 0}]`
- **`operational_summary`:** `{submitted, approved: verified submissions, rejected: changes_requested submissions, not_selected: pending checkpoints, programed: count of completed disbursements}`
- **`kpi_achievement`** (lines 169-185):
  - For each checkpoint and each `$kpi` in `kpis_to_track`: `actual = collect(submission.kpi_actual_values)->firstWhere('kpi', $kpi)`, giving `{kpi, target: 100, actual: (float) actual['value'] or 0}`.
  - Grouped by kpi and averaged: `[{kpi, target:100, actual: round(avg,1)}]`.
  - **Works only when kpis_to_track holds plain strings and kpi_actual_values is `[{kpi, value}]`.**
  - The frontend shapes (`{name,unit,target}` and `{name,...,actual}`) give actual 0. Object KPIs also produce odd groups, because `groupBy` treats an array value as several keys.
  - The target is always 100. `(float)"65%"` is 65.
- **`milestone_coverage`:** `{monitoring: type monitoring, reporting: type reporting, approved: verified checkpoints}`
- **`evidence_coverage`:** `[{date: DATE(created_at), count}]`
- **`checkpoint_report`** (sorted by display_order): `[{id, checkpoint_name, type, status: statusMeta('me_checkpoint'), due_date, submitted_at (Y-m-d of the applicant submission), reviewer_note, evidence_count, site_visit: {status (RAW), visit_date: start_date Y-m-d} | null}]`
- **`portfolio_summary`:** `{total_awarded: app.awarded_amount (raw), released_to_date: sum of completed disbursements, milestones_total, milestones_done: status 'completed'}`
- **`impact_summary`:** `{jobs_created: extractKpiValue('Jobs created'), revenue_generated: extractKpiValue('Revenue generated'), score_completion: verified count, score_quantity: total checkpoints, financial_achieved: completed disbursements sum, amount_type: awarded_amount}`
  - `extractKpiValue` (lines 250-261) returns the raw `value` of the first submission whose `kpi_actual_values` has that `kpi`, else 0.

### 5.3 S12.1 computed for the design dataset (clock D+262)

**Assumptions:**
- APP-001 `awarded_amount` 950000.00, set at funding-plan activation to the sum of milestone amounts. Milestones M1 to M3 are the same rows with `is_template` flipped (ProgramMilestoneController activateTemplates, about lines 719-728).
- Exactly one `completed` disbursement per milestone, with amount = milestone amount (`ProgramDisbursementService.php:249-269`, `LiprW2W.php:59-69`).
  - If the S9.4 reversal hits APP-001 and is not released again, coverage is below 100. The app is then `awarded`, not `in_monitoring`.
- After S10, M1 and M2 have status `completion_approved` (MilestoneVerificationController.php:870).
- M3 is `completed` if its last write was store_completion (line 760) or the supplier callback (MpesaCallbackController.php:376). It is `completion_approved` if its completion was also approved.
- CP1 `verified`: S11.3 verify, then reset to `submitted` by the S11.5 visit submit, `changes_requested` by S11.6, `submitted` again, then `verified` by the order approve.
- CP2 `verified`, CP3 `pending` with due D+260.
- APP-001 status `in_monitoring`, because CP3 is not verified.

**Overview `data.top_stats`:**

| Design | Code returns | Match |
|---|---|---|
| submission completion 66.7% | `submission_completion: 66.7` (2 of 3) | yes |
| success completion 66.7% | `success_completion: 66.7` | yes |
| milestone progress 100% | `average_it_progress: 33.3` (M3 'completed') or `0` (M3 'completion_approved') | **NO** |
| funding coverage 100% | `funding_coverage: 100.0` | yes, if the assumptions hold |
| (n/a) | `approved_advances: 1`, `follow_adjustments: 0` | |

**Overview `data.flagged_items` (exact):**
```
[{"type":"review","title":"Budget variance","description":"Procurement spend above budget, review applicant budget classification for 2 milestone(s)"},   <- 3 if M3 is completion_approved
 {"type":"action","title":"Overdue checkpoints","description":"1 checkpoint(s) past due date with no submission"},
 {"type":"action","title":"Deadline recommendation","description":"1 checkpoint deadline(s) approaching within 7 days"}]   <- false positive: CP3 is 2 days overdue
```
- The design's "Overdue checkpoints: 1" is not a string in the code. Match `title=="Overdue checkpoints"` and the description that starts with "1 checkpoint(s)".
- No "Missing evidence" item, because no submission is in `submitted` status.

**Overview `data.evaluation_summary`:** `{"qualifying_criteria":3,"on_hand_districts":1,"past_comments":<0 if both verifies sent no reviewer_note>,"awardees":1,"approved_applicants":1}`.

**Impact `data`:**
- `summary_stats.impact_target_achievement`: 66.7. `evidence_submitted` = the number of `m_e_submission_files` rows of APP-001: 2 from CP1, plus any resubmission and CP2 files.
- `operational_completion`: `{"percentage":33.3|0,"completed":1|0,"total":3}`. This is also not 100.
- `operational_summary`: `{"submitted":0,"approved":2,"rejected":0,"not_selected":1,"programed":3}`.
- `kpi_achievement` (string KPIs, `{kpi,value}` actuals, CP2 reporting no KPI values), in order of first appearance:
  `[{"kpi":"Jobs created","target":100,"actual":6.0},{"kpi":"Budget utilization","target":100,"actual":32.5},{"kpi":"Evidence completeness","target":100,"actual":0.0},{"kpi":"Farmers reached","target":100,"actual":0.0}]`.
  - Jobs created is (12 + CP3 0) / 2, **not 12**.
  - Budget utilization is (65 + CP2 0) / 2. If CP2 reports `{kpi:"Budget utilization",value:V}`, it is (65+V)/2.
- `impact_summary.jobs_created`: `"12"` (a multipart string) or `12` (JSON int). `revenue_generated`: 0.
- `checkpoint_report`:
  - CP1: `status {"value":"verified","label":"Verified","color":"success"}`, `site_visit {"status":"completed","visit_date":<D+180>}`, `reviewer_note` null unless verify sent one.
  - CP2: verified/success, `site_visit` null.
  - CP3: `{"value":"pending","label":"Pending","color":"neutral"}`, `submitted_at` null, `evidence_count` 0.
- `portfolio_summary`:
  - `total_awarded`: `"950000.00"` on MySQL, `950000` on SQLite.
  - `released_to_date`: `950000.0` (float).
  - `milestones_total`: 3. `milestones_done`: 1 or 0.
- Date keys (date, due_date, submitted_at, visit_date) come out in the user's date format.

### 5.4 GET /api/v1/programs/analytics → `Misc\AnalyticsController@index` (app/Http/Controllers/Misc/AnalyticsController.php:50-558; programs.php:94)

**Who:**
- `user_type_id` must be 4, else 403 `{"success":false,"message":"Only program organizations have program analytics."}`.
- A program or round outside the organization gives 403 forbidden (lines 83-89).

**Rules (lines 59-65):**
- `program_id` nullable|integer
- `round_id` nullable|integer
- `period` `in:30_days,3_months,6_months,12_months,all_time` (default `12_months`)
- `top` regex `^(all|[1-9][0-9]{0,3})$`

**Application scope:** non-draft applications whose first round submission falls in the period (`$base`, lines 112-124). Uses `CarbonImmutable::now()`, which `Illuminate\Support\Carbon::setTestNow` and `travelTo` also freeze.

**`summary`:**
- `awarded` counts statuses awarded, in_monitoring and completed (line 177).
- **`awarded_amount` sums only `a.status IN ('awarded','completed')`** (line 135). It is null when there is more than one currency (line 206).
  - At D+262 APP-001 is `in_monitoring`, so **its 950,000 is left out**.
  - Every awardee without checkpoints also stays `in_monitoring` until close-monitoring (see 6), so it is left out too.

**`operations` (lines 437-520):**
- `milestones.completed` counts **only `completion_approved`** (line 443). This is the opposite of the M&E service.
- `milestones.overdue` counts `estimated_completion_date < today` and status not completion_approved or rejected.
- `monitoring.checkpoints`: `{total, sent, overdue: due_date < today AND status <> 'verified' (line 454; CP3 gives 1), requiring_site_visit, by_status}`.
- `monitoring.site_visits`: `{total, completed, completion_rate, by_status}`.
- `disbursements`: `{total, supplier_confirmed, by_status, completed_amount_by_currency:[{currency,amount}], processing_amount_by_currency, pending_amount_by_currency}`.
- `delivery`: `ProgramDeliveryAnalytics` (`app/Service/Program/ProgramDeliveryAnalytics.php`).
  - `coach_payments.by_type.site_visit` = paid site-visit fees (line 98).
  - `impact.kpis` reads `item['kpi']` and `item['value']` and **skips non-numeric values such as "65%"** (lines 121-128).

### 5.5 GET /api/v1/programs/{program}/overview/{applications|wallet|activity} → `ProgramReportController` (programs.php:132-134, `whereNumber('program')`)

**Who:** every action calls `authorizeOwner` (ProgramReportController.php:30-33), which uses `ProgramAccess::ownsProgram`: the creator, any member of the program's organization, or the organization owner. Others, including the applicant, get 403 `{"success":false,"code":"forbidden","message":"You don't have access to this. It may belong to a different account.","error":"..."}`.

**Envelope:** `{"success":true,"message":...,"data":{"items":[...], ...extra, "pagination"?}}`. Pagination appears only with page or per_page (lines 46-54).

**`applications`** (lines 59-162): item keys:
- `id, startup_name, applicant_name, applicant_image, contact_person_name, contact_person_email, sector, location, stage`
- `status` (statusMeta `program_application`; APP-001 gives `{"value":"in_monitoring","label":"In Monitoring","color":"warning"}`)
- `round`, `match_score, average_score, reviews_count, reviewed, amount_requested`
- `amount_awarded` (raw awarded_amount)
- `applied_at`

Extra keys: facets, filter_schema, `stats{total,reviewed,not_reviewed}`, export_truncated.

**`wallet`** (lines 232-289): the ledger is built at lines 176-230.
- Disbursements on the program wallet, plus reviewer orders with fee > 0 that were not declined.
- The site-visit fee row:
  `{"key":"coach-<id>","kind":"business_coach","at":<ISO; not reformatted>,"label":"Site visit","recipient":"<C name>","amount":80.0,"fee":0.0,"currency":"KES","status":"completed","status_group":"paid","reference":null,"application_id":null}`.
  - `reference` is null because W2W reviewer payments never set the leg references.
- Extra: `wallet{id,status,currency,balance,total_deposited,total_disbursed,total_reserved}`, `analytics{businesses, suppliers, business_coaches{paid,pending,count}, paid_total, fees_total, paid_with_fees_total, pending_total, deposits_itemised:false}`, facets, filter_schema, export_truncated.

**`activity`** (lines 294-351):
- Events: program_created, round_created, application_submitted, round_<outcome>, application_scored, and payment_made, payment_failed or payment_pending (from the ledger, so the site-visit payment appears as `payment_made`).
- **There are no checkpoint or site-visit events.**

### 5.6 GET /api/v1/programs/dashboard-stats → `ProgramDashboardStatsController@index` (app/Http/Controllers/Program/ProgramDashboardStatsController.php:25-114; programs.php:89)

**Who:** user_type 4 only, else 403 `{"success":false,"message":"Only program organizations have these statistics."}`.

**`data`:**
- `currency`
- `funding{program_budget, wallet_deposited, available, committed, disbursed}`. `disbursed` is the wallets' `total_disbursed`, which includes the +80 site-visit payment.
- `programs{total, published, accepting_applications, draft, completed}`
- `applications{total, draft, submitted, awaiting_review, in_review, scored, advanced, awarded (awarded, in_monitoring or completed), not_selected}`
- `requests{...}`, `suppliers{active}`, `account{role, access}`

**There is no awarded-amount or released-amount total.**

---------------------------------------------------------------------------------------------------

## 6. Close monitoring and completion

### POST /api/v1/programs/applications/{application}/close-monitoring → `MonitoringCloseController@close` (MonitoringCloseController.php:20-47; programs.php:304)

**Who:** middleware `edit`, so viewer and internal_reviewer get 403 forbidden. Then `owns`, else 403 `{"success":false,"message":"Unauthorized.","errors":null}`.

**Rule:** `'note' => 'nullable|string|max:1000'`. It is validated but **never stored**. Errors give 422 'Validation failed.'.

**422 responses:**
- "Only a funded application has monitoring to close." (status not awarded, in_monitoring or completed)
- "This application is already completed."
- "Every milestone must be paid and approved before monitoring can be closed."

**Effect:**
- `monitoring_closed_at=now()` and `monitoring_closed_by=me`.
- `ApplicationCompletion::refresh` gives status `completed`, with `completed_at` = the latest of: final approval decided_at, completion_approved_at, disbursed_at, the last verified checkpoint's reviewed_at, and monitoring_closed_at.
- Sends `application.completed` to the applicant and `application.completed_owner` to the team.
- Open checkpoints stay as they are.

**200 response:**
```
{"success":true,"message":"Monitoring closed with {N} checkpoint(s) not verified. The application is completed." | "Monitoring closed. The application is completed.","data":{"status":"completed","open_checkpoints":N}}
```

### ApplicationCompletion (`app/Service/Program/ApplicationCompletion.php`)

**Rules:**
- `FUNDED = ['awarded','in_monitoring','completed']`.
- `milestonesFinished`: every non-template milestone `isFinished()`. That means `fund_release_status=='released'`, and when `final_approval_required`, status `completion_approved` or an approved `final_approval` verification (ProgramMilestone.php:80-89).
- `monitoringFinished`: `monitoring_closed_at` is set, **or (checkpoints exist AND all are verified)**. An app with no checkpoints never finishes monitoring on its own.
- `statusFor`: not all milestones finished gives `awarded`; otherwise `completed` if monitoring is finished, else `in_monitoring`.

**Callers of `refresh`:** verify (3.2), final approval, approve_completion, the supplier disbursement callback, close-monitoring.

**Not called by** `SiteVisitController@approveOrder` or `deleteSubmissions`.

---------------------------------------------------------------------------------------------------

## 7. Recommended harness steps and payloads (A.9)

### Preconditions
1. **PO.** The PO must be the **program creator** (strict checks in 0.5).
   - The PO needs `users.organization_id` set. Without it the order insert fails.
   - If the PO's role is `super-admin`, KYC must be verified.
2. **Wallets.**
   - `organizations.lipr_wallet` of the PO's organization is set (for example `ORG-MAIN`).
   - Reviewer C has `users.lipr_wallet` set.
   - The program wallet balance is at least 80, plus any other accepted unpaid reviewer fees, both at accept (S11.5) and at approve (S11.6).
3. **Date settings.** `user_settings.date_format='YYYY-MM-DD'` and `timezone='UTC'` for the PO, the applicant and C.
4. **Fakes.**
   - The s3 fake must sign temporary URLs.
   - FX fake.
   - LIPR stub or a container-bound fake `LiprW2W`.
   - Callbacks must be signed, or use `LiprSimulator`.
5. **Throttle.** 120 requests per minute per user.

### S11.1 (PO, JSON): POST /api/v1/programs/monitoring/applications/{APP-001}/checkpoints

**CP1:**
```json
{"checkpoint_name":"30-day implementation check","type":"monitoring","respondent":"applicant","due_date":"2027-08-23",
 "requirement":"Progress summary, budget usage, implementation photos, early KPI actuals",
 "require_site_visit":true,"should_notify_applicant":true,"meeting_required":false,
 "kpis_to_track":["Jobs created","Budget utilization"],
 "evidence_required":[{"label":"Implementation photos or videos"},{"label":"Supplier receipts and delivery notes"}],
 "submission_fields":[{"key":"written_report","label":"Written report"},{"key":"document_upload","label":"Document upload"},{"key":"photo_video","label":"Photo or video"},{"key":"kpi_actual_values","label":"KPI actuals"}],
 "display_order":1}
```

**CP2:**
```json
{"checkpoint_name":"Budget usage report","type":"reporting","due_date":"2027-09-22","require_site_visit":false,"should_notify_applicant":false,"meeting_required":false,"kpis_to_track":["Budget utilization","Evidence completeness"],"display_order":2}
```

**CP3:**
```json
{"checkpoint_name":"Impact evaluation","type":"reporting","due_date":"2027-11-16","require_site_visit":false,"should_notify_applicant":false,"meeting_required":false,"kpis_to_track":["Jobs created","Farmers reached"],"display_order":3}
```

**Expect:**
- 201 with `data.id`. Do not assert `data.status`.
- Then GET the list: each `data.checkpoints[i].status` is `{"value":"pending","label":"Pending","color":"neutral"}`.

**Negatives:**
- `{"checkpoint_name":"X","type":"evaluation"}` gives 422 `errors.type`.
- The same POST as the applicant or another organization gives 403 `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`.
- As an organization `viewer` it gives 403 `code:"forbidden"`.

### S11.2 (applicant, multipart): POST /api/v1/programs/monitoring/checkpoints/{CP1}/submit

```
written_report=<report text>
kpi_actual_values[0][kpi]=Jobs created        kpi_actual_values[0][value]=12
kpi_actual_values[1][kpi]=Budget utilization  kpi_actual_values[1][value]=65   kpi_actual_values[1][unit]=%
beneficiary_list[0]=<name 1>  beneficiary_list[1]=<name 2>  beneficiary_list[2]=<name 3>
files[0][file]=@receipts.pdf    files[0][file_type]=document  files[0][original_filename]=receipts.pdf
files[1][file]=@site-photo.jpg  files[1][file_type]=photo     files[1][original_filename]=site-photo.jpg
```

**Expect:**
- 201, `data.status` "submitted", 2 files.
- The DB checkpoint status is `submitted`.
- s3 has `files/program/me/{CP1}/*.pdf` and `*.jpg`.
- `notifications` has 'Checkpoint Submitted' for the PO.

### S11.3

1. **PO requests changes:** POST `/submissions/{sub}/request-changes` `{"reviewer_note":"Add supplier delivery notes."}` gives 200 with status `changes_requested`. Without a note: 422.
2. **Applicant resubmits:** the same multipart again. **Resend every field**, because omitted fields become null. Add the delivery-notes file, using `files[i][replace_file_id]` to replace one. The submission id is unchanged and the status becomes `submitted`.
3. **PO verifies:** POST `/submissions/{sub}/verify` `{"reviewer_note":"Delivery notes received."}`. Send a note, or the stored note becomes null. Expect 200 and `verified`.
4. **CP2:** the applicant submits JSON `{"written_report":"...","kpi_actual_values":[{"kpi":"Budget utilization","value":65}]}`, then the PO verifies.
5. **CP3** stays `pending`.

### S11.4 (PO, JSON): POST /api/v1/programs/monitoring/checkpoints/{CP1}/site-visit/assign

```json
{"reviewer_id":<C>,"start_date":"2027-08-28","assign_type":"internal","reviewer_fee":80,
 "location":"Nakuru County, Gilgil","objective":"Confirm equipment commissioning and jobs created",
 "kpi_targets":[{"kpi":"Jobs created","target":15}]}
```

**Expect:**
- 201. `data.status` "scheduled". `data.order.work_status` "assigned", `acceptance_status` "pending", `payment_status` "unpaid", `fee_amount` 80.0, `currency` "KES".
- C gets a 'Site Visit Assignment' notification, because CP1 was sent at creation.

**Negative:** the same call on CP2 gives 422 "This checkpoint does not require a site visit".

### S11.5 (C)

1. **Accept:** POST `/site-visits/{visit}/accept` with no body. Expect 200 "Site visit assignment accepted.". This step is not in the design.
2. **Submit:** POST `/site-visits/{visit}/submit` multipart:
   `observed_actions=Trailers operational`, `risk_notes=Minor delivery delay`, `gps_lat=-1.2921`, `gps_lng=36.8219`, optionally `kpi_targets[0][kpi]=Jobs created`, `kpi_targets[0][target]=15`, `kpi_targets[0][actual]=12`, and `files[]=@site-photo.jpg`, `files[]=@completion-photo.jpg`.
   - Expect 200. `data.status` "completed", `data.order.work_status` "delivered".
   - CP1 shows `submitted`.
   - 'Business Coach Work Submitted' goes to the PO.

**Negatives:**
- Another reviewer submitting gives 403.
- The applicant GET `/site-visits/{visit}` gives 200.

### S11.6

1. **PO sends it back:** POST `/reviewer-orders/{order}/site-visit/request-changes` `{"modification_note":"<note>"}` gives 200. Order `modification_requested`, visit `scheduled`, CP1 `changes_requested`.
2. **C resubmits:** `/site-visits/{visit}/submit` gives 200, `delivered`.
3. **PO approves:** POST `/reviewer-orders/{order}/site-visit/approve` gives 200.
   - Assert `data.payment.ok==true` and `data.data.payment_status=="pending"`.
   - CP1 is `verified`.
4. **One LIPR transfer** is recorded: amount 80, `metadata.listingId=order`, from the organization main account to C's wallet.
5. **Callback:** POST `/api/lipr-callback/reviewer-payment?sig=<sig>` with
   `{"requestId":"<req>","transaction":{"id":"TX1","reference":"REF1","transactionStatus":"Successful","amount":80},"metadata":{"listingId":<order>}}`
   - Expect 200 "Callback received".
   - Order `completed`, `paid_at` set.
   - Program wallet balance −80 and `total_disbursed` +80.
   - Transactions `reviewer_payment_sent` and `reviewer_payment_received`.
   - 'Payment Received' to C.
   - A duplicate gives "Already processed".
6. **Polling:** GET `/api/v1/programs/reviewer-orders/{order}/payment-status` goes pending, then completed.

### S11.7 (C): GET /api/v1/programs/monitoring/reviewer/{C}/site-visits

`data[0].status=="completed"`, `data[0].order.work_status=="approved"`, `data[0].order.payment_status=="completed"`.

### S12.1 (PO at D+262): GET `.../applications/{APP-001}/analytics/overview` and `.../analytics/impact`

Assert the values in 5.3, not the design values, for milestone progress, flagged items and KPIs.

---------------------------------------------------------------------------------------------------

## MISMATCHES vs design

| Step | Expected (design) | Actual (code) | file:line |
|---|---|---|---|
| S11.1 | Checkpoint created `pending` | Create response has **no `status` key** (`whenHas` on an unsaved attribute). The status is only visible from GET list, `{"value":"pending","label":"Pending","color":"neutral"}` | app/Http/Resources/Program/Monitoring/MECheckpointResource.php:40; app/Http/Controllers/Program/MEController.php:107,125 |
| S11.1 | CP1 (site visit true) answered by the applicant | Respondent defaults to `site_visit_officer` when `require_site_visit` is true, so the applicant cannot see or submit CP1. Must send `"respondent":"applicant"` | MEController.php:102, 49, 365-373 |
| S11.1 | (payload) | `should_notify_applicant` is required whenever `require_site_visit` is present, even false, else 422. `send` defaults to true, so the checkpoint is sent and the applicant notified at creation | MEController.php:96, 103-121 |
| S11.1 | Invalid type gives 422 | Matches: 422 `errors.type`. Valid list: monitoring, reporting, meeting, site_visit, milestone_review, financial_audit, kpi_assessment, impact_evaluation, disbursement_approval, closure_review (`evaluation` is invalid) | MEController.php:83 |
| S11.1 | Non-owner gets 403 | Matches, but the body depends on the actor. An outsider or the applicant gets `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`. An organization viewer or internal_reviewer gets the middleware `code:"forbidden"`. A team member who is not the creator gets 403 raw `{"error":"Unauthorized"}` on the GET list | MEController.php:43-45, 75-77; OrganizationPermission.php:213-238 |
| S11.1 | (precondition) | No funded-application check: checkpoints can be created on any application status | MEController.php:73-107 |
| S11.1 | List with colors | Only the checkpoint `status` has colours. Nested `submission.status`, `site_visit.status` and `site_visit.order.*` are raw strings. Dates are in the user's format (DD/MM/YYYY), not ISO | MESubmissionResource.php:29; MESiteVisitResource.php:54,67-69; app/Support/UserDateFormatter.php:79-127 |
| S11.2 | KPI actuals "Jobs created 12, Budget utilization 65%" | Stored as any array. Analytics only reads `[{kpi, value}]` with string `kpis_to_track`. The frontend shape `{name,unit,target,actual}` gives 0. "65%" is dropped by delivery analytics; multipart values are strings ("12") | ProgramMonitoringAnalyticsService.php:169-185, 250-261; ProgramDeliveryAnalytics.php:121-128 |
| S11.2 | Files stored with their names | `original_filename` falls back to `file_type` ("document" or "photo") when `files[i][original_filename]` is not sent. Files must be `files[i][file]` with `files[i][file_type]` | MEController.php:391-397, 447 |
| S11.3 | changes_requested, then submitted, then verified | Matches. But verify with no `reviewer_note` **wipes the change-request note** (null). Resubmission sets omitted fields to null. There is no state guard on verify or request-changes. A verify validation error gives 500, not 422 | MEController.php:425-428, 534-537, 552-556 |
| S11.4 | Fee 80 **USD** | No currency input. The order currency is `program.currency` (KES), so this is KES 80. Payment and wallet checks use the raw number with no USD conversion (Q-CURRENCY) | SiteVisitController.php:53, 90-91; ReviewerPaymentService.php:62, 106 |
| S11.4 | Order `site_visit` created `assigned`; reviewer notified | Matches: work `assigned`, acceptance `pending`, payment `unpaid`. The reviewer is notified only if the checkpoint is already sent, otherwise at `/send`. `organization_id` comes from the PO's `users.organization_id` (NOT NULL; a missing value gives 500) | SiteVisitController.php:82-118; MEController.php:219-232 |
| S11.4 | NEG: no require_site_visit gives 422 | Matches: 422 "This checkpoint does not require a site visit" (checked after `owns`) | SiteVisitController.php:30-36 |
| S11.5 | Reviewer submits the report directly | The reviewer must first POST `/site-visits/{visit}/accept`. Otherwise 422 "Accept this site visit assignment before submitting its report.". A paid accept needs C's `users.lipr_wallet` and a program wallet balance at least equal to the fees | SiteVisitController.php:133-177, 350-354 |
| S11.5 | Report "observations" | No such field: use `observed_actions` (also objectives_assessment, evidence_found, recommendation_notes, visit_comments). Unknown keys are silently ignored. Files are a flat `files[]` | SiteVisitController.php:358-371 |
| S11.5 | Visit completed, order delivered, PO notified | Matches, with side effects. **CP1 is set back to `submitted`, although it was verified in S11.3.** Only the program creator is notified ('Business Coach Work Submitted'), not the team. The response is 200, not 201 | SiteVisitController.php:388-409 |
| S11.5 | Non-assigned reviewer gets 403; applicant can view | Matches: 403 `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`. GET `/site-visits/{visit}` allows the creator, the reviewer and the applicant only (organization team members are refused) | SiteVisitController.php:345-347, 422-438 |
| S11.6 | Pay via STK + W2W with the same two-callback flow as S6.2 | Approve calls `ReviewerPaymentService::pay`: **one W2W** from `organizations.lipr_wallet` to the reviewer's `users.lipr_wallet`, then **one callback** `/api/lipr-callback/reviewer-payment` completes it. No STK, no `leg1_processing`, no leg references | SiteVisitController.php:291-300; ReviewerPaymentService.php:53-163; LiprW2W.php:131-207; MpesaCallbackController.php:459-558 |
| S11.6 | Second-leg callback | `/api/lipr-callback/reviewer-payment-leg2` points at a method that does not exist, so a signed call gives 500 | routes/api.php:38 |
| S11.6 | PO approves the order | Must use `/monitoring/reviewer-orders/{order}/site-visit/approve`. The generic `/reviewer-orders/{order}/approve` gives 422 "Use the site visit approval action so payment is started correctly.". Approve is **200 even if the payment fails to start** (check `data.payment.ok`). The order is nested at `data.data` | ReviewerOrderController.php:254-256; SiteVisitController.php:301-305; StandardizeProgramMutationResponse.php:47-52 |
| S11.6 | (completion) | `approveOrder` sets the checkpoint `verified` but does not call `ApplicationCompletion::refresh`. If the visit is the last open item, the app stays `in_monitoring` | SiteVisitController.php:287 |
| S11.6 | Payment completed, wallet debited | Matches on callback. The wallet is debited by the callback amount only on success, with no reservation at accept or approve. The wallet ledger `reference` is null. Polling shows pending, then completed | MpesaCallbackController.php:486-497; ProgramReportController.php:223; ReviewerOrderController.php:368-391 |
| S11.7 | List own visits with status | Matches. `status` and `order.*` are raw strings (no colour). Only sent visits are listed. Another reviewer id gets 403 raw. Paging params switch to the ReviewerLists shape | SiteVisitController.php:440-457 |
| S12.1 | Milestone progress 100% | `average_it_progress` and impact `operational_completion` count only `status=='completed'`. After S10, M1 and M2 are `completion_approved`, so the value is **33.3 or 0** | ProgramMonitoringAnalyticsService.php:29, 38-39, 143-150; MilestoneVerificationController.php:760, 870 |
| S12.1 | Submission 66.7%, success 66.7%, funding 100% | Match (`66.7`, `66.7`, `100.0`), if each milestone has exactly one `completed` disbursement and `awarded_amount` = 950000 | ProgramMonitoringAnalyticsService.php:24-44 |
| S12.1 | Flagged items include "Overdue checkpoints: 1" | Items are objects. Present: `{"type":"action","title":"Overdue checkpoints","description":"1 checkpoint(s) past due date with no submission"}`. Also returned: a **false** "Deadline recommendation" (1, because Carbon `diffInDays` is absolute and CP3 is 2 days overdue) and "Budget variance" for 2 or 3 milestones (status not 'completed') | ProgramMonitoringAnalyticsService.php:60-94 |
| S12.1 | Impact: KPI values from the submission | Only with `{kpi,value}` and string KPIs. Targets are hard-coded to 100, and values are averaged across checkpoints, so Jobs created shows **6.0, not 12**. `impact_summary.jobs_created` is the raw "12" | ProgramMonitoringAnalyticsService.php:169-185, 227-234 |
| S12.1 | Checkpoint report with status colours | Matches (statusMeta). Nested `site_visit.status` is raw | ProgramMonitoringAnalyticsService.php:205-218 |
| S12.1 | Portfolio awarded 950,000, released 950,000 | Values match. Types: `total_awarded` is the raw DECIMAL ("950000.00" on MySQL) and `released_to_date` is the float `950000.0` | ProgramMonitoringAnalyticsService.php:220-225 |
| S12.1 | PO reads analytics | Only the **strict program creator** or the applicant. Other organization team members get 403 `{"success":false,"message":"Unauthorized","data":null,"status":403}` | MEAnalyticsController.php:21-26, 38-43 |
| S12.1 (programs/analytics) | Awarded 950,000 | `summary.awarded_amount` sums only `awarded` and `completed`, so `in_monitoring` APP-001 is excluded, while `summary.awarded` counts it. `operations.milestones.completed` counts only `completion_approved`. `monitoring.checkpoints.overdue` is 1 (CP3) | Misc/AnalyticsController.php:135, 177, 443, 454 |
| S12.1 (dashboard-stats) | Awarded and released totals | None. Only wallet `funding{program_budget, wallet_deposited, available, committed, disbursed}` | ProgramDashboardStatsController.php:66-106 |
| S10.2 (related) | After M3 the application is `completed` | It is `in_monitoring` until every checkpoint is verified or close-monitoring is called. At D+262 APP-001 is still `in_monitoring` (CP3 pending) | ApplicationCompletion.php:32-47 |
| S10.3 (related) | Other four awardees completed by loop; program completed | Awardees with no checkpoints never leave `in_monitoring` (`monitoringFinished` needs verified checkpoints or `monitoring_closed_at`). The loop must call POST `/api/v1/programs/applications/{id}/close-monitoring` | ApplicationCompletion.php:32-38; MonitoringCloseController.php:20-47 |
| S6.2 (related) | Reviewer payment: STK, callback 1, W2W, callback 2 | Round-review orders use the same single-W2W `ReviewerPaymentService::pay`. No STK leg exists for reviewer payments | ReviewerPaymentService.php:20-50, 53-163 |
