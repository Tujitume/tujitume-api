# C - Applicant side, Round 1 decisions, Round 1 -> Round 2 (S3, S4, NEG-10/11/12, E-2, E-3, A.4-A.6)

Ground truth: working tree of `d:\Projects\Tujitume Split\tujitume-api` on 2026-12-06 (branch master, UNCOMMITTED changes present;
`app/Http/Controllers/Program/ProgramApplicationController.php` is modified: the duplicate-application 409 is commented out).
Frontend references: `d:\Projects\Tujitume Split\tujitume-frontend`. All file:line refs are api repo paths unless marked FE.
Nothing in the repo was modified.

---------------------------------------------------------------------------------------------------------------------------
## 0. Global conventions (apply to every endpoint below)

- Base prefix `/api/v1` (routes/api.php -> routes/api/v1/*.php).
- Groups:
  - `routes/api/v1/public.php`, `routes/api/v1/auth.php`: no auth middleware. Default guard is `web`, so on these routes
    `Auth::check()` / `Auth::id()` do NOT see a bearer token (only code that calls `auth('sanctum')` does).
    In Pest, `actingAs($u,'sanctum')` switches the default guard, so Pest and real bearer HTTP behave differently here.
  - Everything else: `auth:sanctum, extend-token, throttle:api (120/min per user or IP), format.dates`.
  - `/programs/*` prefix group (routes/api/v1/programs.php:50): extra middleware `program` (ProgramMiddleware) and
    `program.response` (StandardizeProgramMutationResponse).
- ProgramMiddleware (app/Http/Middleware/Api/ProgramMiddleware.php): no user -> pass; user_type 4 with role `super-admin`
  and KYC not verified -> 403 `{"message":"KYC verification is required to access program functionality.","status":403}`.
  Comment: "Business applicants may use program functionality, including applying, before KYC is complete." Then
  `OrganizationPermission::check($request,'programs')` (applicants have no org role, so only each endpoint's own checks apply).
- Send `Accept: application/json` always (Laravel ValidationException / `abort(422)` otherwise redirect or render HTML).
- Error shapes (app/Exceptions/Handler.php:36-75):
  - 401 `{"message":"Unauthenticated."}`
  - 403 (AuthorizationException) `{"success":false,"code":"forbidden","message":"You don't have access to this. It may belong to a different account.","error":"<same>"}`
    (ProgramAccess::DENIED, app/Service/Program/ProgramAccess.php:25)
  - 404 (ModelNotFound, NotFoundHttp, route-model binding, `abort(404)`, `where()` pattern miss)
    `{"success":false,"code":"not_found","message":"Resource not found."}`
  - ValidationException thrown OUTSIDE a controller try/catch: Laravel default 422
    `{"message":"<first error>[ (and N more errors)]","errors":{"field":["..."]}}`. Default texts (framework lang):
    required "The :attribute field is required.", mimes "The :attribute field must be a file of type: :values.",
    max.file "The :attribute field must not be greater than :max kilobytes.", exists "The selected :attribute is invalid.".
- `program.response` wrapper (app/Http/Middleware/Api/StandardizeProgramMutationResponse.php:18-53): POST/PUT/PATCH/DELETE
  only, JsonResponse only, untouched if the body already has a `success` key:
  - status < 400 -> `{"success":true,"message": payload.message ?? payload.error ?? "Request completed.","data": X}`;
    X = `payload.data` when `data` is the only key left after removing `message` and `status`, else the rest of the payload.
  - status >= 400 -> `{"success":false,"message": payload.message ?? payload.error,"errors": payload.errors ?? payload.error ?? null}`.
    EVERY other key is dropped (`validation_errors`, `missing_question_ids`, `undecided_applications`, `code`, `summary`...).
  - GET responses are never wrapped.
- `CloseOpenTransactions` middleware rolls back any DB transaction a request leaves open (several controllers `return` a
  4xx inside `DB::beginTransaction()` without rollBack; the rollback still happens).
- Status badge = `ApiContract::statusMeta(group, value)` (app/Support/ApiContract.php:29-39) ->
  `{"value":"pending","label":"Pending","color":"info"}` (label = Str::headline(value); colour from config/status.php; unknown -> `neutral`).
  - program_application: draft neutral, pending info, under_review warning, waitlisted warning, approved success, awarded success,
    in_monitoring warning, completed success, rejected danger, withdrawn neutral.
  - program_application_round: draft neutral, submitted info, assigned warning, under_review warning, scored warning,
    advanced success, not_selected danger, ineligible danger, withdrawn neutral.
  - knockout: pending neutral, passed success, failed danger.
  - program: draft neutral, published success, open success, under_review warning, closed neutral, awarded success, completed success, cancelled danger.
  - program_round: draft neutral, published success, in_review warning, closed neutral, finalized success.
- Rate limits: `throttle:public` 120/min per IP (apply, public program detail); public match-score `throttle:30,1`;
  `throttle:api` 120/min.
- Signed file links: `HasS3Files::toArray` (app/Traits/HasS3Files.php:20-41) adds `<field>_url` =
  `Storage::disk('s3')->temporaryUrl(path, now()->addMinutes(45), ['ResponseContentDisposition'=>'inline'])` for
  ProgramApplication `pitch_deck_file`, `business_plan_file`; RoundRequiredDocument `file_path`; ApplicationRoundResponse
  `file_path` (+ `file_paths`). RISK for the harness: AppServiceProvider::localTemporaryUrls (app/Providers/AppServiceProvider.php:34-42,
  called in boot L48; line numbers of the current working tree) replaces temporary URLs by the plain, NEVER-expiring `url()` whenever the s3 driver is `local`; the flow
  sandbox sets its own builder (`URL::temporarySignedRoute('flow.files', ...)`, tests/Flow/Support/Sandbox.php:174). It must
  run after AppServiceProvider::boot, otherwise "signed URL expires" (S3.2) can never pass.
  CURRENT WIRING LOSES: AppServiceProvider::register (working tree, L25-26) calls `$this->app->register(FlowTestServiceProvider)`;
  Laravel marks the nested provider registered first, so FlowTestServiceProvider::boot (Sandbox::bootFakes) runs BEFORE
  AppServiceProvider::boot, and `localTemporaryUrls()` (s3 driver is `local` after Sandbox::applyConfig in register) then replaces
  the signed builder with plain, non-expiring `url()` links. Fix idea: set the sandbox builder in an `$app->booted(...)` callback,
  or skip localTemporaryUrls when flow_test.enabled.
- Uploaded bytes are sniffed. `.pdf` whose content is not application/pdf -> refused (RoundMatchScore::contentMismatch,
  app/Service/Program/RoundMatchScore.php:438; used for round_documents and answer files); `mimes:` rules use the extension
  guessed from content (an .exe renamed .pdf fails `mimes:pdf,...`). Images also go through SpamImageChecker (raw cURL to
  Sightengine; sandbox sets `services.sightengine.enabled=false`, Sandbox.php:102). Use real PDFs.
- `format.dates` (app/Http/Middleware/FormatDatesForUser.php, authenticated group only; public.php routes such as apply and
  public details are NOT formatted) rewrites every JSON string field whose key matches `(^|_)(date|dob|deadline)($|_)` or ends
  `_at` / `_on`, EXCEPT `application_opens_at, application_closes_at, opens_at, closes_at, starts_at, ends_at`
  (app/Support/UserDateFormatter.php:17-126): date-only `2027-05-10` -> `10/05/2027` (user_settings.date_format, default `DD/MM/YYYY`);
  datetimes -> `d/m/Y H:i:s` in user_settings.timezone (set at registration from the `X-Timezone` header, else Africa/Nairobi);
  midnight-UTC values (date columns) are not shifted. So `created_at`, `uploaded_at`, `verified_at`, `open_date`, `close_date`
  come back as `dd/mm/yyyy[ hh:mm:ss]`; `opens_at`/`closes_at` stay ISO 8601 (`Y-m-d\TH:i:sP`).
- Timeline (D0 = `flow_test.d0` default `2027-03-01 09:00:00`; app timezone UTC (config/app.php:99); program timezone
  `Africa/Nairobi` = EAT, UTC+3):
  D+7 = 2027-03-08, D+8 = 03-09, D+37 = 04-07, D+38 = 04-08, D+60 = 04-30, D+61 = 05-01, D+66 = 05-06, D+70 = 05-10,
  D+71 = 05-11, D+100 = 06-09, D+130 = 07-09. A date-only window opens 00:00:00 EAT (= previous day 21:00 UTC) and closes
  23:59:59 EAT (= 20:59:59 UTC) (ProgramSchedule::dayBound, app/Support/ProgramSchedule.php:110-119). Dates inside messages use
  `j M Y, H:i T`, e.g. `7 Apr 2027, 23:59 EAT` (ProgramSchedule::describe L128-131).

---------------------------------------------------------------------------------------------------------------------------
## 1. Applicant account (Q1)

### POST /api/v1/register -> RegisterController@register (app/Http/Controllers/Auth/RegisterController.php:15-29) -> RegisterService::registerBusinessOwner (app/Service/Account/RegisterService.php:29-98)
- Route: routes/api/v1/auth.php:24. No auth, no throttle.
- JSON (multipart only if `image` is sent).
- Validation (verbatim): first `'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5']`, then for type 1:
  ```
  'first_name' => ['required', 'string', 'max:255'],
  'last_name' => ['required', 'string', 'max:255'],
  'gender' => ['nullable', 'in:Male,Female,Other'],
  'dob' => ['nullable', 'date'],
  'email' => ['required', 'email', 'max:255', 'unique:users,email'],
  'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()],
  'phone' => ['nullable', 'string', 'max:50'],
  'country' => ['nullable', 'string', 'max:10'],
  'city' => ['nullable', 'string', 'max:100'],
  'website' => ['nullable', 'url', 'max:255'],
  'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],
  ```
  No password confirmation. `Test#Pass123!` passes. Errors: Laravel default 422.
- 201 `{"message":"Registration successful.","user":{...users row},"token":"<plain sanctum token>"}`.
- Side effects: `users` row (user_type_id 1); `user_settings` row (timezone = ProgramSchedule::deviceZone()); guest applications
  with the same email are claimed (user_id set, `adoptApplicantName`) ONLY if an `email_verification_codes` row for that email
  has `verified_at`. No email sent here. Errors in the body -> 500 `{"message":"Something went wrong, please try again later."}`.

### POST /api/v1/login -> AuthController@login (app/Http/Controllers/Auth/AuthController.php:137-202)
- Route: routes/api/v1/auth.php:18. JSON `{"email":..,"password":..,"browserLoginCheck":true}`.
  `browserLoginCheck` must be truthy, else 401 `{"error":"401! Unauthorized."}`.
- LoginRequest rules: `'email' => 'required|email'`, `'password' => ['required']`.
- Wrong password: HTTP 200 (!) `{"message":"Incorrect password.","auth":false}`; unknown email: 200
  `{"message":"No account found with this email.","auth":false}`.
- Success 200 `{"user":<UserResource>,"token":"<plain>","auth":true}`. Token key = `token`; use `Authorization: Bearer <token>`.
  Tokens die after `sanctum.idle_timeout` (default 60) minutes without use (AppServiceProvider.php:62-70).

### KYC
- NOT needed to apply. `store_application` is a public route (no `program` middleware) and never reads KYC.
  ProgramMiddleware only blocks type-4 super-admins. `programs.require_kyc_verification_to_apply` is only used as a list filter
  (app/Service/Program/OwnerProgramList.php:75, ProgramDiscoverList.php:70): never enforced.
- KYC IS needed to create a business listing (below).

### Business listing (OPTIONAL for applying)
- Apply payload `business_id` is `nullable|integer`. If filled, it must be the applicant's own listing:
  `Listing::whereKey(business_id)->where('user_id', $applicantId)->exists()` (ProgramApplicationController.php:364-373),
  else 422 `{"message":"Validation failed.","errors":{"business_id":["This business does not belong to you."]}}`.
  A guest naming a business_id gets the same 422. Without it, `startup_name` falls back to `contact_person_name`.
- The UI never sends `business_id` (FE src/pages/dashboard/entrepreneur/programs/discover/apply/useProgramApplication.js:385-394:
  only startup_name, contact_person_name, contact_person_email, sector, headquarters_location, stage, total_amount_requested).

#### POST /api/v1/business/create-listing -> BusinessController@storeListing (app/Http/Controllers/Business/BusinessController.php:115-251)
- Route routes/api/v1/business.php:26; middleware auth:sanctum group + `business` (app/Http/Middleware/Api/BusinessMiddleware.php):
  user_type != 1 -> 403 `{"success":false,"message":"Only a business owner can do this.","errors":null}`.
- Preconditions in order:
  1. latest `kyc_verifications.status` must be `verified`, else 403 `{"message":"Verify your account (KYC) before you create a business.","code":"kyc_required"}`.
  2. `users.lipr_wallet` of `organizationOwnerId()` (self for type 1) must be set, else 422
     `{"message":"Connect your LIPR wallet in your account before creating a business.","code":"lipr_required"}`.
     A.1 gives a wallet only to applicant01 (LIPRW-APP001): applicants 02..10 cannot create listings via API.
- Multipart. Aliases merged first: `title` <- `name`, `business_stage` <- `stage`, `videoLink` <- `video` (string).
- Validation (verbatim):
  ```
  'title' => 'required|string|max:300', 'category' => 'required|string|max:255',
  'image' => 'required|file|mimes:jpg,jpeg,png,webp|max:2048',
  'identification' => 'required|file|mimes:pdf,docx,jpg,jpeg,png|max:2048',
  'document' => 'required|file|mimes:pdf,docx|max:2048', 'pin' => 'required|file|mimes:pdf,docx|max:2048',
  'yeary_fin_statement' => 'nullable|file|mimes:pdf,docx|max:2048',
  'video' => 'nullable|file|mimes:mp4,mov,avi,webm,mpg,mpeg,wmv|max:51200', 'videoLink' => 'nullable|string|url',
  'details' => 'required|string|max:1500', 'location' => 'required|string|max:300',
  'lat' => 'nullable|string|max:100', 'lng' => 'nullable|string|max:100', 'contact' => 'nullable|string|max:255',
  'contact_mail' => 'nullable|email|max:100', 'investment_needed' => 'nullable|integer', 'share' => 'nullable|integer|between:0,100',
  'y_turnover' => 'required|string|max:255', 'reason' => 'nullable|string|max:500', 'stage' => 'nullable|string|max:70',
  'social_impact_areas' => 'nullable|array', 'investors_fee' => 'nullable|integer|min:'.Listing::MIN_INVESTORS_FEE,
  'id_no' => 'required|string|max:255', 'tax_pin' => 'required|string|max:255',
  'business_type' => 'nullable|string|max:60', 'registration_number' => 'nullable|string|max:100',
  'registration_country' => 'nullable|string|max:2',
  'proof_of_address' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:2048',
  'business_registration_certificate' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:2048',
  ```
  Minimal valid: title, category, details, location, y_turnover, id_no, tax_pin + files image (png), identification (pdf),
  document (pdf), pin (pdf). Do not send `videoLink` (UrlValidator makes an outside call).
- Errors: 422 `{"message":"Validation failed.","errors":{...}}`; 422 `{"message":"Inappropriate language detected."}` (SpamWordChecker);
  422 `{"message":"Inappropriate image detected."}`; 500 `{"message":"Something went wrong, please try again later."}`.
- 200 `{"message":"Business listing created successfully."}` (NO id in the response).
- Side effects: `listings` row (name = title, user_id, stage = business_stage...); files under `files/business/{id}` and `images/listing`.

#### GET /api/v1/business/listings -> BusinessController@listings (BusinessController.php:49-59)
- 200 `{"business":[{...listing}]}` (own listings, latest first). Use `business[0].id` as `business_id`.
- Seeding listings directly (`Listing::create(['user_id'=>..,'name'=>..])`, as tests do) is the practical path.

---------------------------------------------------------------------------------------------------------------------------
## 2. Discovery (Q2, S3.1, E-2)

No "info fields", no `application_fields`, no custom fields: the tables were dropped
(database/migrations/2026_11_25_000001_drop_program_custom_fields_tables.php: "Program 'Application fields' were removed:
applicant questions live in each round's configuration (Questions step)."). The application form = Round 1 questions.

### GET /api/v1/home/programs -> ProgramController@index (app/Http/Controllers/Program/ProgramController.php:78-155)
- Route routes/api/v1/public.php:43, no auth. A bearer token is ignored here (web guard), so callers always get the
  public branch (L127-141): `Program::where('status','!=','draft')` -> hidden (`visible=0`), closed and awarded programs are listed.
- Optional `?page=&per_page=`.
- 200 `{"success":true,"message":"Programs fetched successfully.","data":{"items":[P...],"pagination":{current_page,per_page,total,last_page,from,to}},"programs":[P...]}`
  (`pagination` only when page/per_page given).
- P = all `programs` columns + appends `organization_logo`, `cover_image_url` + `liked_count`, `applications_count`,
  `rounds:[{id,program_id,round_number,status,open_date,close_date,opens_at,closes_at}]`, `accepting_applications` (bool),
  `applications_closed_reason` (string|null), `pitch_count`, `liked` (false), `owner_website`, `organization_name`,
  `owner:{full users row minus password, remember_token, token, invitation_token_hash}` (email, phone, dob, gender,
  lipr_wallet, stripe ids...), `status:{value,label,color}`.

### GET /api/v1/programs/public-programs -> ProgramController@public_programs (ProgramController.php:158-182)
- Route programs.php:75; bearer required. Only `status in ('published','open') AND visible = 1`
  (Program::scopeListedForApplicants, app/Models/Programs/Program.php:139-142). Same shape as /home/programs.
  With page/search/filters/sort/export -> ProgramDiscoverList envelope instead.

### GET /api/v1/public/programs/{publicId} -> PublicProgramPreviewController@details (app/Http/Controllers/Program/PublicProgramPreviewController.php:17-66)
- Route public.php:45-47, `throttle:public`, publicId must match `[0-9A-HJKMNP-TV-Z]{26}` (programs.public_id) else 404 not_found.
- Not listed for applicants -> 404 `{"success":false,"message":"Program not found"}`.
- 200 `{"success":true,"message":"Program fetched successfully.","data":{"program":{...program, liked_count, rounds:[{...ALL round columns incl. scoring_criteria, knockout_questions (JSON column: [{text, disqualify_if}]), required_documents, score_threshold, max_advancing, ai_review_disclosure, questions:[...]}]},"application_round":{R1}},"program_data":{program},"application_round":{R1}}`.
- Only R1 (`rounds->first()`, insertion order) gets `applicantView()` questions; R2 questions are raw (match_points,
  match_answers, knockout_fail_value visible; type `knockout` rows excluded by `ProgramRound::questions()`).

### GET /api/v1/programs/get_program/{id} -> ProgramController@get_program (ProgramController.php:721-780)
- Route programs.php:76 (public alias GET /api/v1/program/get_program/{id}, public.php:125, where Auth is not seen).
- Not owner and not listed -> 404 `{"success":false,"message":"Program not found"}`.
- Same shape as public details PLUS the program `wallet` relation; owners also get `readiness` per round.

### GET /api/v1/programs/{program_id}/sme/applications -> ProgramApplicationController@application_info (app/Http/Controllers/Program/ProgramApplicationController.php:200-246)
- Routes programs.php:47 and :111 (same URI twice; the later one, inside the `/programs` group, wins). This is the apply-form
  source used by the UI (FE src/api/programs/index.js:241).
- Not owner and not listed -> 404 `{"message":"Program not found"}`.
- 200 `{"program_data":{...program columns, wallet:{...}, liked_count, liked?, accepting_applications, applications_closed_reason, status:{value,label,color}},"application_round":{...R1 columns (orderBy id), ai_review_disclosure, questions:[applicantView], knockout_questions:[applicantView of type 'knockout' rows] (the relation overrides the JSON column of the same name here), status:{value,label,color}}}`.
- applicantView (app/Models/Programs/Rounds/RoundCustomQuestion.php:69-72) = row minus `match_answers`, `match_points`,
  `knockout_fail_value`. Keeps `use_in_match_score`. Keys: id, round_id, question_text, question_type, options, file_category,
  is_required, display_order, use_in_match_score, created_at, updated_at.
- `ai_review_disclosure` (app/Models/Programs/Rounds/ProgramRound.php:51-57) is null for `review_method='manual'` (column default;
  R1 stays manual unless the AI config endpoint changes it).

Is scoring config hidden from applicants? PARTLY. Hidden: R1 question match_points / match_answers / knockout_fail_value; round
AI fields (`$hidden = AI_PRIVATE_FIELDS`, ProgramRound.php:44-46). NOT hidden: round `scoring_criteria` (names + `weight`) in
details/get_program/sme/applications/my-applications/show; the round JSON column `knockout_questions[].disqualify_if` (get_program,
public details, `current_round` in my-applications and show); later rounds' raw questions (get_program, public details);
program `wallet` (get_program, sme/applications); the PO's user row (`owner`) in /home/programs and public-programs.

---------------------------------------------------------------------------------------------------------------------------
## 3. Apply (Q3, S3.4, S3.5, NEG-10)

### POST /api/v1/programs/{program}/applications -> ProgramApplicationController@store_application (ProgramApplicationController.php:321-620)
- Route routes/api/v1/public.php:48-49, middleware `throttle:public` only. Guests allowed (user_id null). The applicant is
  `auth('sanctum')->id()` (L325). NOT wrapped by program.response. `{program}` = programs.id (binding; missing -> 404 not_found).
- multipart/form-data (JSON works when no files). The UI sends multipart (FE useProgramApplication.js:385-436).
- NOT checked anywhere: user type (an org user can apply), KYC, `visible`, duplicates (working tree), answer option membership,
  R1 required documents.
- Validation (L337-362, verbatim):
  ```
  'startup_name' => 'nullable|string|max:255',
  'business_id' => 'nullable|integer',
  'contact_person_name' => 'required|string|max:100',
  'contact_person_email' => 'required|email|max:100',
  'sector' => 'nullable|string|max:100',
  'headquarters_location' => 'nullable|string|max:255',
  'total_amount_requested' => 'required|numeric|min:0|max:' . $program->funding_per_business,
  'stage' => 'nullable|string|max:100',
  'revenue_last_12_months' => 'nullable|numeric|min:0',
  'team_experience_avg_years' => 'nullable|integer|min:0',
  'traction_kpis' => 'nullable|string',
  'pitch_deck_file' => 'nullable|file|mimes:pdf,ppt,pptx|max:20480',
  'pitch_video' => 'nullable|url',
  'business_plan_file' => 'nullable|file|mimes:pdf,doc,docx|max:20480',
  'social_impact_areas' => 'nullable|array',
  'round_answers' => 'nullable|array',
  'round_answers.*.question_id' => 'required_with:round_answers|integer|exists:round_custom_questions,id',
  'round_answers.*.response' => 'nullable',
  'round_answers.*.files' => 'nullable|array|max:'.RoundMatchScore::MAX_FILES_PER_QUESTION,   // 10
  'round_answers.*.files.*' => 'file|max:20480',
  'round_documents' => 'nullable|array',
  'round_documents.*.document_type' => 'required_with:round_documents|string|max:100',
  'round_documents.*.file' => 'required_with:round_documents|file|max:20480',
  ```
  Validation failure (caught L595-608) -> 422 `{"message":"Validation failed.","errors":{...}}` (message is the match-score
  sentence when the error key is `match_score`).
- Answer encoding: `round_answers[i][question_id]`, `round_answers[i][response]` (string). Non-string response -> 422
  `"round_answers.{i}.response": ["Answers must be submitted as a string; encode structured answers as JSON."]`.
  Checkbox/ranking/location/matrix answers = JSON string, e.g. `["Nairobi","Kiambu","Nakuru"]` (decoded by
  RoundMatchScore::decodeResponse L973-980; a non-JSON string counts as one option). File answers: `round_answers[i][response]`
  as a file, or `[file]`, or `[files][]` (file_upload questions only). yes_no: `yes`/`no` (case-insensitive). number: numeric string.
  The UI sends `total_amount_requested = funding_per_business` always (FE useProgramApplication.js:394), sends the pitch deck as
  `round_documents[i][document_type]=<required document label>` + `[file]` (L429-436), knockout answers inside round_answers (L412-425).
- Processing order (exact):
  1. L333-335 `applicationsClosedReason()` (app/Models/Programs/Program.php:228-253) -> 422 `{"message":"<reason>"}`, first match wins:
     - status not in published/open -> `Program is not open for applications.`
     - no round -> `No application round exists for this program.`
     - R1 (lowest round_number) status != published -> `Applications are not open because the first round has not been published.`
       (also what a FINALIZED R1 gives, since that check comes first)
     - any later round not draft (or R1 closed/in_review/finalized) -> `Applications are closed: the first round is complete and applicants have moved on to the next round.`
     - R1 closesAt (else program closesAt) in the past -> `The application deadline has passed.`
     - R1 not opened -> `Applications have not opened yet.` (Program::NOT_OPEN_YET, Program.php:133)
  2. L337-362 validation (above).
  3. L364-373 business ownership (section 1).
  4. L376-390 auto fields: program_id, program_owner_id = programs.user_id (creator), user_id = applicant or null, email =
     contact_person_email, startup_name = trim(startup_name) or trim(contact_person_name), status `pending`, round_status
     `submitted`, current_round_id = R1 id. No round -> 422 `{"message":"No round exists for the program."}` (L389, unreachable after 1).
  5. L392-421 every `is_required` question of R1 (knockout rows included) must be answered (`answerIsProvided`, L356; a file
     counts) -> 422 `errors.round_answers: ["All required round questions must be answered. Missing question IDs: 41, 43."]`
     (ids, not keys or labels).
  6. L423-437 knockout pre-check (types knockout, knockout_yes_no; answered = `!empty(response)`) -> 422
     `{"message":"All knockout questions must be answered.","missing_question_ids":[..],"round_answers_raw":<input>,"request":<input>}`.
  7. L440-445 `Program::lockForUpdate`; duplicate check COMMENTED OUT (working tree). HEAD:
     409 `{"message":"You already have an active application for this program."}`.
  8. L449-461 `pitch_deck_file`, `business_plan_file` saved on s3 under `files/programApps/{program_id}`.
  9. L465-468 sector / headquarters_location stored as '' when empty or `Not specified`.
  10. L470-472 `ProgramApplication::create(...)`: uid `APP-XXXXXXXX`. Keys not in the rules (`match_score`, `status`,
      `[legacy]_id`, `pitch_video_file`...) are ignored, so a forged `match_score` has no effect.
  11. L476 handleRoundData (L905-1026):
      - `application_round_history` row (round_id R1, round_number 1, entered_at now, outcome `in_progress`).
      - each answer's question must be in R1, else 422 `"round_answers.{i}.question_id": ["The selected question does not belong to the application round."]`;
        files only for file_upload: `"round_answers.{i}.response": ["Files may only be submitted for file upload questions."]`;
        RoundMatchScore::validateFileSet (L415-431): `This question takes at most N file(s).`, content refusal,
        `The uploaded file type is not allowed for this question.`; file_upload with text and no file:
        `["A file upload question requires an uploaded file."]`.
      - rows bulk-inserted into `application_round_responses` (application_id, round_id, question_id, response, file_path,
        file_paths JSON).
      - each `round_documents[i][file]`: contentMismatch / image moderation -> 422 `"round_documents.{i}.file": ["\"x.pdf\" was refused: its content is not a .pdf file."]`
        (or `... programs cannot be uploaded.`); saved under `files/programApps/{program_id}/rounds/{round_id}`; rows inserted
        into `round_required_documents` (document_type exactly as sent, free text; file_path; original_filename / file_size /
        mime_type NULL; verification_status DB default `pending`). Required documents are NOT enforced at apply.
  12. L477-479 history `submitted_at` = now.
  13. L480 `RoundMatchScore::recalculateApplication` -> `program_applications.match_score` (decimal(5,1), cast float) and
      `score_breakdown` (JSON, hidden from toArray).
  14. L483-490 minimum: `use_match_score && match_score_limit !== null && score !== null && score < limit` -> 422
      `{"message":"Your match score of 50% is below this program's minimum of 60%, so the application cannot be submitted. Improve your answers and try again.","errors":{"match_score":["<same>"]}}`
      (score printed as PHP float-to-string: 50.0 -> `50`, 55.5 -> `55.5`). Everything rolled back; s3 files are NOT deleted
      (the unlink uses public_path). Equal to the limit passes (60 >= 60).
  15. L493-502 stored knockout answers count < knockout questions -> 422 `{"message":"All knockout questions must be answered."}`.
  16. L506-507 KnockoutEvaluator (section 6).
  17. L510-513 not knocked out -> autoAssignNewApplication (L1032; only rounds that are not `owner_only` with round_robin /
      load_balanced; none for R1).
  18. L515-525 in-app notification to every `ProgramTeam::members($program)`: text `You have a new application pitch.`, type
      `program`, customer_id = applicant (or program owner for a guest), link `orgApplicantLink` (round_id null: uses legacy
      `$program->[legacy]_type`, always null).
  19. L528 commit. L531-540 coach `round.scoring_assigned` (not for R1). L543 `AiReviewDispatcher::safely($application,false,Auth::id())`
      unless knocked out (no-op unless the round's review_method is ai_assisted/ai_only, ProgramRound::usesAi L116-119).
  20. L554 email to the program CREATOR only: subject `New Program Pitch`, view `opportunities.program_pitch`,
      data `{program, SME, action_url, action_label:'Review Pitch'}`.
  21. L556-570 guest only: email subject `Application submitted successfully`, view `programs.guest_application_received`
      to contact_person_email (tracking_url, has_account...).
  22. L573-587 signed-in applicant: `ProgramNotificationService::send('application.received', [$sme], {...})` (section 11).
- Success 201 (L589-593):
  `{"message":"Application submitted successfully.","data":{<application fresh>},"uid":"APP-XXXXXXXX"}`.
  `data` keys: id, uid, program_id, program_owner_id, user_id, business_id (only when given), startup_name, contact_person_name,
  contact_person_email, email, sector, headquarters_location, total_amount_requested, stage, revenue_last_12_months,
  team_experience_avg_years, traction_kpis, pitch_deck_file, pitch_video, business_plan_file, social_impact_areas, status
  (`pending`, plain string), round_status (`submitted`), current_round_id, match_score (JSON number, e.g. `90`),
  knockout_status, ... + appends `match_tier` (`ideal` >=80, `strong` >=60, else `needs_revision`; app/Support/MatchTier.php)
  + `pitch_deck_file_url`, `business_plan_file_url`. `score_breakdown` is hidden.
- Any other exception -> 500 `{"message":"Something went wrong, please try again later."}`.

### NEG-10 actual results (clock and data as in the design)
| Case | Actual |
|---|---|
| before start (R1 not opened) | 422 `{"message":"Applications have not opened yet."}` |
| after deadline | 422 `{"message":"The application deadline has passed."}`; but once `update:program-status` has run past `application_closes_at`, program status is `closed` -> 422 `{"message":"Program is not open for applications."}` |
| unpublished (draft) program | 422 `{"message":"Program is not open for applications."}`; published program with draft R1 -> `Applications are not open because the first round has not been published.` |
| duplicate | 201, second application row (working tree); 409 at HEAD |
| org user applying | 201 (application with the org user's user_id); no 403 anywhere |
| missing required answer | 422 `{"message":"Validation failed.","errors":{"round_answers":["All required round questions must be answered. Missing question IDs: <ids>."]}}` (question ids, no field key) |
| option not in list ("Mining") | 201; the answer is stored and scores 0 points |
| file too big | 422 `errors.pitch_deck_file: ["The pitch deck file field must not be greater than 20480 kilobytes."]` (20 MB; round_documents.*.file same limit) |
| wrong type | 422 `errors.pitch_deck_file: ["The pitch deck file field must be a file of type: pdf, ppt, pptx."]`; as round_documents: `"round_documents.0.file": ["\"x.pdf\" was refused: programs cannot be uploaded."]` |
| business not owned | 422 `errors.business_id: ["This business does not belong to you."]` |
| read another applicant's application | GET /api/v1/programs/applications/{id} -> 403 forbidden shape (message `You don't have access to this. It may belong to a different account.`); GET .../applications/{id}/rounds -> 403 `{"error":"Unauthorized"}` |

---------------------------------------------------------------------------------------------------------------------------
## 4. Drafts and files (Q4, S3.2)

- There is NO server-side Round 1 draft. The apply endpoint submits immediately (round_status `submitted`); the UI keeps R1
  drafts in localStorage only (FE useProgramApplication.js:26-28 `saveDraft` -> `localStorage`). Nothing can be uploaded before
  the application exists.
- After applying, answers can be changed while R1 is open:
  ### POST /api/v1/programs/applications/{application_id}/rounds/{round_id}/answer -> RoundQuestionController@submitAnswer (app/Http/Controllers/Program/Rounds/RoundQuestionController.php:195-294)
  - Route programs.php:253; wrapped by program.response. JSON or multipart.
  - Not the applicant -> 403 `{"error":"Unauthorized"}` -> wrapped `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`.
  - `current_round_id != round_id` -> 400 `{"error":"Application is not in this round"}` (wrapped).
  - Round not open -> 422 `{"message":"This round has not opened yet (it opens on 10 May 2027, 00:00 EAT). You can read what it asks for now, and answer and submit once it opens."}`;
    closed -> 422 `{"message":"<Round name> has closed (it closed on 7 Apr 2027, 23:59 EAT). Answers and submissions are no longer accepted."}`
    (ProgramRound::notOpenReason L81-93, closedReason L99-108; `code:'round_closed'` dropped by the wrapper).
  - Validation (verbatim): `'question_id' => 'required|exists:round_custom_questions,id'`, `'response' => 'required_without:file|nullable|string'`,
    `'file' => 'nullable|file|max:10240'`, `'files' => 'nullable|array|max:'.RoundMatchScore::MAX_FILES_PER_QUESTION`, `'files.*' => 'file|max:10240'`
    -> 422 `{"success":false,"message":"Validation failed.","errors":{...}}`.
  - Question of another round -> `firstOrFail` inside try -> 500 `{"success":false,"message":"Something went wrong","errors":null}`.
  - Files saved to `RoundAnswers/{round_id}`. `saveAnswer` (RoundMatchScore.php:328-345) = updateOrCreate on
    (application_id, round_id, question_id); R1 -> match score recalculated (minimum NOT re-checked); KnockoutEvaluator runs;
    AiReviewDispatcher::safely(..., onlyIfSubmitted=true).
  - 200 -> `{"success":true,"message":"Answer submitted successfully","data":{...application_round_responses row + file_path_url}}`.
  ### GET /api/v1/programs/applications/{application_id}/rounds/{round_id}/answers -> RoundQuestionController@getAnswers (L296)
  - Applicant or program owner; else 403 `{"error":"Unauthorized"}`. 200 `{"data":[...],"meta":{"total_answers":N,"application_id":..,"round_id":..}}`
    (applicant gets applicantView questions).
  ### DELETE /api/v1/programs/applications/{application_id}/rounds/{round_id}/answers/{question_id} -> RoundQuestionController@deleteAnswer (L346)
  - Applicant only; no open/closed check.
- Pitch deck: either `pitch_deck_file` (application column, mimes pdf/ppt/pptx, 20 MB) -> link `pitch_deck_file_url`, or
  `round_documents[i]` (what the UI does) -> link in `round_data.documents.uploaded[i].file_path_url` of
  GET /api/v1/programs/applications/{id}. Both links: 45 minutes (`now()->addMinutes(45)`); see the AppServiceProvider risk in section 0.
- Streaming (owners and assigned reviewers only, not applicants):
  GET /api/v1/programs/applications/{application}/answers/{answer}/file and /documents/{document}/file -> ApplicationFileController
  (programs.php:65-66): wrong actor 403 `You do not have access to this application.`, id mismatch 404 `File not found.`.

---------------------------------------------------------------------------------------------------------------------------
## 5. Match score (Q5, S3.3, A.5, A.6)

### POST /api/v1/programs/match-score/{program_id} -> MatchController@score (app/Http/Controllers/Misc/MatchController.php:22-76)
### POST /api/v1/public/programs/{publicId}/match-score -> MatchController@scorePublic (L15-20)
- Routes programs.php:119 (bearer; wrapped by program.response) and public.php:44 (no auth, `throttle:30,1`, NOT wrapped;
  unlisted program -> 404 not_found).
- The UI posts multipart (FE src/api/programs/index.js:242). JSON also works; here arrays ARE accepted for checkbox answers.
- Validation (verbatim):
  ```
  'round_answers' => 'nullable|array',
  'round_answers.*.question_id' => 'required_with:round_answers|integer',
  'round_answers.*.response' => 'nullable',
  'round_answers.*.file' => 'nullable|file|max:10240',
  'round_answers.*.files' => 'nullable|array|max:'.RoundMatchScore::MAX_FILES_PER_QUESTION,
  'round_answers.*.files.*' => 'file|max:10240',
  ```
  There is NO `custom_answers` key (ignored if sent).
- Not owner and not listed -> 404 not_found. A question id not in R1 -> 404 not_found (findOrFail). File for a non-file question ->
  `abort(422,'The uploaded file is not allowed for this question.')` -> wrapped `{"success":false,"message":"The uploaded file is not allowed for this question.","errors":null}`.
- 200 authenticated (wrapped): `{"success":true,"message":"Request completed.","data":{"match_score":90,"below_threshold":false,"breakdown_for_applicant":[{"question_id":..,"question_text":"..","status":"matched"}]}}`.
  Public: the same three keys at top level. `status` in matched | partial | not matched | not answered. No points, no targets.
  `below_threshold` = `limit !== null && score < (int) limit`. `match_score` null when `use_match_score` is off, R1 has no
  scored question, or none answered.

### Formula (RoundMatchScore::score, app/Service/Program/RoundMatchScore.php:199-271; scoreAnswer L705-~800)
- Only Round 1 questions with `use_in_match_score = true` count. Each has `match_points` (integer 1..100; all scored questions of
  the round together <= 100) and `match_answers`. Scored questions must be required, R1 only, program `use_match_score` on, not
  knockout (prepareQuestionForSave L62: messages `The match score only applies to Round 1.`, `Turn on the match score for this program first.`,
  `Knockout questions cannot be scored.`, `Every question used in the match score must be required.`,
  `Match points must be an integer between 1 and 100.`, `Only {$remaining} points left. All scored questions together can't pass 100.`).
- `match_answers` per type (validateMatchAnswers L532): dropdown/multiple_choice/checkbox `{"Option": points}` (each 1..match_points);
  yes_no `["yes"]` and/or `["no"]`; number/currency/percentage/linear_scale `{"min":..,"max":..}` (inclusive); date/time/datetime
  `{"from":..,"to":..}`; short text `{"keywords":[...]}` or null (null = any answer earns all points); rating `{"min":1..5}`;
  file_upload: full points when a file is present.
- earned per question: choice = points of the chosen option; checkbox = `min(match_points, sum(points of each distinct chosen option))`;
  yes_no = all or nothing; number = all if inside [min,max]; text = share per keyword found.
- score = sum(earned) when every scored question has an answer. Unanswered scored questions are left out and the rest is scaled:
  `score = earned * allPoints / answeredPoints`. Then `round(min(100,max(0,score)),1)` (one decimal, PHP round half away from zero).
  Points are NOT normalized: with sum(match_points)=70, a perfect answer set scores 70.
- Breakdown item (PO only): `{question_id, question_text, match_points, earned_points, status: matched|partial|not matched|not answered, counted}`.
- Proportional multi-select (A.6) is not a mode. It is reproduced exactly with per-option points = weight / |target|
  (20 / 4 = 5 points per target county, option outside target = 0 points).

### A.5 reproduced (all seven scored questions must be REQUIRED R1 questions; these are extra to A.4's five)
| Key | question_type | match_points | match_answers |
|---|---|---|---|
| counties | checkbox (options Nairobi;Kiambu;Nakuru;Kisumu;Uasin Gishu;Meru;Machakos;Other) | 20 | `{"Nakuru":5,"Kiambu":5,"Meru":5,"Uasin Gishu":5}` |
| business age | number | 20 | `{"min":2,"max":10}` |
| registered | yes_no | 10 | `["yes"]` |
| certificate | yes_no stand-in ("Do you have a registration certificate?") | 10 | `["yes"]` |
| value chain | dropdown or multiple_choice (7 options) | 20 | `{"Horticulture":20,"Dairy":20,"Grains and cereals":20,"Agritech":20}` |
| employees | number | 10 | `{"min":3,"max":50}` |
| smallholders | yes_no | 10 | `["yes"]` |

Responses: counties as JSON string e.g. `["Nairobi","Kiambu","Nakuru"]`; age/employees as numbers; yes/no.

| App | counties | age | reg | cert | chain | emp | small | score | tier | with limit 60 |
|---|---|---|---|---|---|---|---|---|---|---|
| APP-001 | 10 (Kiambu+Nakuru) | 20 | 10 | 10 | 20 | 10 | 10 | 90 | ideal | 201 |
| APP-002 | 5 | 20 | 10 | 10 | 20 | 10 | 10 | 85 | ideal | 201 |
| APP-003 | 0 | 20 | 10 | 10 | 0 | 10 | 10 | 60 | strong | 201 (60 is not < 60) |
| APP-004 | 0 | 20 | 10 | 10 | 0 | 10 | 0 | 50 | needs_revision | 422 below minimum |
| APP-005 | 10 | 0 (12 > 10) | 10 | 10 | 20 | 10 | 10 | 70 | strong | 201 |
| APP-006 | 5 | 20 | 10 | 0 | 0 | 10 | 10 | 55 | needs_revision | 422 below minimum |
| APP-007 | 5 | 20 (2 inclusive) | 10 | 10 | 20 | 10 | 10 | 85 | ideal | 201 |
| APP-008 | 5 | 0 | 0 | 0 | 0 | 0 (2 < 3) | 10 | 15 | needs_revision | 422 below minimum |
| APP-009 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | needs_revision | 422 below minimum (never knocked out) |
| APP-010 | 5 | 20 | 10 | 0 | 20 | 10 | 10 | 75 | strong | 201 |

All ten numbers equal A.5. To store all ten applications, create the program with `match_score_limit: null` (validation
`nullable|integer|min:1|max:100`, ProgramController@store L188+; any limit >= 1 still blocks APP-009 at 0).
The registration certificate cannot be a `file_upload` scored question: scored questions are forced required, so every applicant
would upload one and earn 10. Employees and smallholders are optional in the design but must be required in code.

---------------------------------------------------------------------------------------------------------------------------
## 6. Knockout (Q6, S3.5 APP-009, S4.5, NEG-12)

- Created by the PO (S2.4/S2.5 slice): round create/update `knockout_questions: [{text, disqualify_if}]` -> rows in
  `round_custom_questions` with question_type `knockout`, is_required true, knockout_fail_value = disqualify_if
  (ProgramRoundController::store L682-701) AND the round JSON column `knockout_questions`. Or the questions API with type
  `knockout_yes_no` + `knockout_fail_value` (max 45).
- Applicant answers them as normal `round_answers[i]` (`response` `Yes`/`No`). The UI takes them from
  `application_round.knockout_questions` of sme/applications.
- KnockoutEvaluator (app/Service/Program/KnockoutEvaluator.php:10-66), current round only: no knockout question -> `passed`;
  any answer equal (trim + lowercase) to knockout_fail_value -> `failed`; otherwise any unanswered -> `pending`; else `passed`.
  It only writes `program_applications.knockout_status`.
- At R1 submission a failing answer gives: 201 like any other; knockout_status `failed`; status stays `pending`, round_status stays
  `submitted`; no AI dispatch, no auto-assignment. Nothing is rejected automatically. Applicant journey (GET .../applications/{id}/rounds,
  ApplicationRoundProgressController.php:174) headline `An eligibility answer does not qualify`.
- PO sees it: round list rows `knockout_status: {"value":"failed","label":"Failed","color":"danger"}`, filter `filters[knockout][]=failed`;
  show `pitch.knockout_status` badge.
- Not a gate: accept / advance / decide do not read knockout_status (a failed applicant can be moved to R2). R1 finalize counts it
  as undecided until the PO rejects it.
- APP-009 with limit 60 is refused by the minimum check (step 14) BEFORE the knockout is evaluated, so it is never stored.

---------------------------------------------------------------------------------------------------------------------------
## 7. Applicant views (Q7, S3.6, E-2)

### GET /api/v1/programs/my-applications -> ProgramApplicationController@myPitches (L125-197)
- Applicant branch: own applications only (`where('user_id', $user->id)`), with `program`, `currentRound`, `program_milestones`.
- 200 `{"pitches":[{...application, status:{value,label,color}, in_my_watchlist:false, program:{...}, current_round:{...all round columns incl. scoring_criteria and knockout_questions JSON}, program_milestones:[], match_tier, pitch_deck_file_url, business_plan_file_url}],"avg_match_score":..,"accept_rate":..,"pitch_count":..,"pitch_count_pending":..,"pitch_count_accepted":..,"pitch_count_rejected":..,"pitch_count_draft":..,"scored_count":..,"best_match_score":..,"total_requested":..,"total_awarded":..}`.
  Only `status` is a badge here (round_status and knockout_status stay strings). With page/per_page/search/filters/sort/export ->
  MyApplicationList envelope `{pitches, data:{items, pagination?, facets, stats, filter_schema...}}`.
### GET /api/v1/programs/applications/{id} -> ProgramApplicationController@show (L72-121)
- `authorizeApplication`: applicant, program team, assigned coaches; others -> 403 forbidden shape.
- 200 `{"pitch":{...application, ...applicantProfile (applicant_name, applicant_image), my_review_assignment, status, round_status, funding_setup_status, knockout_status (all four badges), program:{id,user_id,organization_id,program_title,program_type,status,currency,total_rounds,funding_per_business,use_match_score,match_score_limit}, current_round:{...}, program_milestones},"round_data":{RoundHelperService::buildRoundData}}`.
  Non-applicants also get `below_threshold` and `score_breakdown`.
- round_data (app/Service/Program/RoundHelperService.php:13-150): `round_id, round_name, round_number, round_status, open_date, close_date, opens_at, closes_at, is_current, is_past, is_upcoming, history{entered_at,submitted_at,exited_at,outcome,outcome_label,average_score,rank_in_round,total_applicants_in_round}, questions{regular[{question_id,question_text,question_type,is_required,options,display_order,response,response_file,response_files,answered,answered_at}], knockout[...] (type 'knockout' only; knockout_fail_value only for non-applicants, L38), total, answered}, documents{required (labels, L73-74), uploaded [RoundRequiredDocument rows + file_path_url], missing, all_uploaded}, completion{questions{required,answered_required,all_required_answered}, documents{required,uploaded,all_uploaded}, ready_to_submit}`.
### GET /api/v1/programs/applications/{application}/rounds -> ApplicationRoundProgressController@index (app/Http/Controllers/Program/ApplicationRoundProgressController.php:26)
- Applicant only (strict `!==`), others 403 `{"error":"Unauthorized"}`. 200 `{"application":{application_id, program_title, total_rounds, submitted_at, status, round_status, knockout_status, average_score, is_eligible_to_advance, current_round_number, status_meta}, "journey":{state, headline, message, can_submit, steps...}, "rounds":[...]}`.
### GET /api/v1/programs/rounds/{round}/applications/{application} -> ProgramRoundController@roundApplicationShow (L421) and GET /api/v1/programs/rounds/applications/{application} -> application_show (L404)
- Applicant gets applicantView questions and no assigned reviewer (roundApplicationPayload L446).
### GET /api/v1/programs/applications/{application}/rounds-history -> ProgramApplicationController@roundsHistory (L263-291)
- Applicant allowed. Loads `round.reviewers` (users with email + pivot reviewer_fee), `round.answers` (ALL applicants' answers in
  that round, with signed file links), `round.scores` (all reviewer scores), `round.uploadedDocuments` (ALL applicants' documents with
  signed links). Cross-applicant data leak (see section 14).

E-2 grep (`scoring`, `weight`, `target`, `is_scoring`) on applicant JSON: FAILS on round `scoring_criteria[].weight` in
sme/applications, get_program, public details, my-applications (`current_round`), show (`current_round`), rounds-history.
`is_scoring`/`target` do not appear (custom-field tables dropped; `target_regions` is an organizations column, not serialized here).

---------------------------------------------------------------------------------------------------------------------------
## 8. Round 1 decisions (Q8, S4.1-S4.5, NEG-11)

### S4.1 lists (clock D+38: R1 closed by time; its status stays `published` - nothing changes a round's status on close)
- GET /api/v1/programs/{program_id}/applications -> ProgramApplicationController@index (L46-70). `authorizeProgramStaff`.
  200 `{"pitches":[{...application, program:{id,use_match_score,match_score_limit}, program_milestones, below_threshold, score_breakdown:[{question_id,question_text,match_points,earned_points,status,counted}], status:{badge}}]}`. No filters.
- GET /api/v1/programs/rounds/{round}/applications -> ProgramRoundController@applications (L198-243) -> RoundApplicantList::build
  (app/Service/Program/RoundApplicantList.php:42+): everyone with a history row in the round or current_round_id = round.
  `authorizeRound` (team or the round's coaches).
  - no list params: `{"applications":[rows],"stats":{...}}`; `?summary=1`: `{"success":true,"message":"Round summary retrieved","stats":..,"data":{"stats":..}}`;
    list params: `{"success":true,"message":"Round applications retrieved","applications":[items],"stats":..,"data":{"items","facets","filter_schema","stats","export_truncated","pagination"?}}`.
  - rows: application fields (+applicantProfile) + reviewers, review_summary, participation, ai_review, round_outcome, round_score,
    status / round_status / knockout_status / funding_setup_status badges, match_score, match_tier. No score_breakdown.
  - filters (CollectionList): `filters[status|review|coach|ai|band|knockout|sector|match_tier][]=value`, number range
    `filters[match]=60~100`, `search`, `sort`, `page`, `per_page`, `export`.
- Full breakdown and "weights": show (non-applicant) `score_breakdown` has match_points per question; targets (match_answers)
  only on GET /api/v1/programs/rounds/{round}/questions (RoundQuestionController@index L24-32, owners only, `{"data":[rows]}`).
- Documents: GET /api/v1/programs/applications/{application_id}/rounds/{round_id}/documents -> RoundDocumentController@index (L148-199):
  applicant or owner, else 403 `{"error":"Unauthorized"}`; 200 `{"data":[{id,document_type,original_filename,file_size,verification_status,verification_notes,uploaded_at,verified_at}],"required_documents":[..],"missing_documents":[..],"all_uploaded":bool}`
  (no links here; missing_documents compares the `type` key, while show compares `label`). Signed links: show `round_data.documents.uploaded[].file_path_url`.

### S4.2 verify / reject a document
- PATCH /api/v1/programs/documents/{document_id}/verify -> RoundDocumentController@verify (L205-240), wrapped.
  Owner check `ProgramAccess::owns` (creator, org owner, team roles) else 403 `{"error":"Unauthorized"}`.
  Validation `'verification_notes' => 'nullable|string|max:500'`.
  200 `{"success":true,"message":"Document verified successfully","data":{"id":..,"verification_status":"verified","verified_at":".."}}`.
  Side effect: round_required_documents verification_status `verified`, verified_at, verified_by, verification_notes.
- PATCH /api/v1/programs/documents/{document_id}/reject -> RoundDocumentController@reject (L246-281).
  Validation `'verification_notes' => 'required|string|max:500'`; a missing note is caught by `catch (\Exception)` -> 500
  `{"success":false,"message":"Something went wrong","errors":null}`.
  200 `{"success":true,"message":"Document rejected","data":{"id":..,"verification_status":"rejected","verification_notes":".."}}`.
- Neither sends any notification or email to the applicant.

### S4.3 accept APP-001..007 - two different code paths
(a) POST /api/v1/programs/applications/{pitch}/accept -> ProgramApplicationController@accept (L623-719). THE UI USES THIS FOR ROUND 1
    (FE src/pages/dashboard/program-org/applications/application-detail/RightSidebar.jsx:186-193). No body.
  - `program_owner_id !== Auth::id()` -> 403 `{"success":false,"message":"Unauthorized.","errors":null}` (only the program creator;
    team members and the org owner are refused).
  - status `approved` and current round_number > 1 -> delegates to advanceManual.
  - status != `pending` -> 422 `{"success":false,"message":"Can only accept pending applications. Current status: approved","errors":"Can only accept pending applications. Current status: approved"}`.
  - max awardees counts only awarded/in_monitoring/completed (0 at R1) -> 422 `Cannot accept more applications. Maximum of {$maxAwardees} businesses can be funded already approved).`
  - single_round program -> status `awarded`, round_status `advanced`, history `awarded` note `Approved`, event `application.accepted`.
  - multi_round -> next round missing -> 422 `{"error":"Round 2 not found"}`; else status `approved`, history: R1 row exited_at,
    outcome `advanced`, rank_in_round `N/A`, total_applicants_in_round = all applications of the program, outcome_notes `N/A`;
    new R2 row outcome `in_progress`; current_round_id = R2; round_status `draft`. Does NOT reset knockout_status (stays `passed`),
    average_score, is_eligible_to_advance, assigned_reviewer_id. No check of R1 status, dates, advancement mode or knockout.
    Event `round.advanced`.
  - 200 `{"success":true,"message":"Pitch Approved.","data":{"data":{...application},"remaining_slots":4}}`.
(b) POST /api/v1/programs/applications/{application}/advance -> ProgramRoundController@advanceManual (L1594-1747), or in bulk
    POST /api/v1/programs/rounds/{round}/applications/decide `{"action":"advance","ids":[..]}` (decideMany L287-338).
  - `ProgramAccess::owns` else 403 `{"error":"Unauthorized"}`; round not manual -> 422 `Round does not allow manual advancement`;
    round status != published -> 422 `Round is not published. Current status: X`; round > 1 and round_status draft -> 422
    `This applicant has not submitted what {round} requires yet, so they cannot be advanced. Wait for their submission, or reject them if they will not submit.`;
    round_status not in draft/submitted/assigned/under_review/scored -> 422 `This application can no longer be advanced from this round. Its status is: X.`
  - Validation `'notes' => 'nullable|string'`. pending -> approved. Not final round: history closeAndCreate (as above), current_round_id R2,
    round_status `draft`, average_score null, is_eligible_to_advance false, knockout_status `pending`, assigned_reviewer_id null.
    Event `round.advanced`. 200 `{"success":true,"message":"Application advanced successfully","data":{...application}}`.
  - decideMany: validation `'action' => 'required|in:advance,reject', 'ids' => 'required_without:score|array|max:1000', 'ids.*' => 'integer', 'score' => 'required_without:ids|nullable|numeric', 'reason' => 'required_if:action,reject|nullable|string|max:2000'`;
    not owner -> 403 `Only the program team can decide applications.`; non-manual round -> 422 `This round decides by its own rule when it is finalized.`;
    200 `{"success":true,"message":"N decided, N skipped, N failed.","data":{"done":[ids],"skipped":[{"id":..,"reason":"not_in_round|decided|awaiting"}],"failed":[{"id":..,"message":..}]}}`.
  Path (b) gives exactly the S4.3 expected state; path (a) (UI) leaves knockout_status `passed`.

### S4.4 reject APP-008 / APP-010
- POST /api/v1/programs/applications/{application}/reject -> ProgramRoundController@rejectManual (L1749-1810)
  (the old ProgramApplicationController@reject route is commented out, programs.php:115).
  - `ProgramAccess::owns` else 403 `{"error":"Unauthorized"}`; non-manual -> 422 `Round does not allow manual rejection`;
    round_status not in submitted/assigned/under_review/scored/draft -> 422 `This application can no longer be rejected in this round. Its status is: X.`
  - Validation `'notes' => 'nullable|string'` (field is `notes`). The UI sends `{ "reason": "..." }` (RightSidebar.jsx:221), which is
    ignored: the stored note becomes `Manually rejected`. decideMany `reason` IS passed on as notes.
  - Effects: application_round_history outcome `not_selected`, exited_at, outcome_notes = notes; program_applications round_status
    `not_selected`, status `rejected`. No round status or date check. Event `round.not_selected`.
  - 200 `{"success":true,"message":"Application rejected successfully","data":null}`.
- E-3: nothing ever auto-accepts on match score (APP-010 at 75 stays pending until the PO acts). But the minimum IS a hard gate at apply.

### S4.5
- See section 6. APP-009 is only visible to the PO if it was stored (needs match_score_limit null).

### NEG-11
| Case | Actual |
|---|---|
| accept a non-pending application | 422 `Can only accept pending applications. Current status: rejected` (approved in round > 1 is delegated to advance instead) |
| applicant accepts | 403 `{"success":false,"message":"Unauthorized.","errors":null}` (any non-creator, including PO team members) |
| accept when R2 missing | 422 `{"success":false,"message":"Round 2 not found","errors":"Round 2 not found"}` |

---------------------------------------------------------------------------------------------------------------------------
## 9. Round 1 -> Round 2 (Q9, S4.6-S4.8, NEG-12)

### S4.6 POST /api/v1/programs/rounds/{round}/finalize -> ProgramRoundController@finalize (L909-987)
- Supported for a manual R1. Order: not owner -> 403 `{"error":"Unauthorized"}`; finalized -> 422 `Round already finalized`;
  draft -> 422 `This round is still a draft. Finish setting it up and publish it before it can be finalized.`;
  `now()->startOfDay() <= (review_period_end ?? close_date)` -> 422 `This round can only be finalized after the review period ends on 30 Apr 2027.`
  (earliest day D+61 = 2027-05-01, UTC day); undecided = applications with current_round_id = R1 and round_status in
  submitted/assigned/under_review/scored/draft -> 422 `1 application still needs a decision. Accept or reject it before finalizing this round.`
  or `{N} applications still need a decision. Accept or reject each one before finalizing this round.` (+ `undecided_applications`, dropped by the wrapper);
  next round missing -> 422 `Create round 2 before finalizing this round, so the applicants who advance have somewhere to go.`
- Success: round status `finalized`; reviewer payments started (none for owner_only R1);
  200 `{"success":true,"message":"Round finalized successfully","data":{"advanced":7,"not_selected":0,"payments":..}}`.
- A knocked-out but undecided APP-009 blocks finalize until rejected.
- After R1 finalize the apply endpoint answers `Applications are not open because the first round has not been published.`

### S4.7 POST /api/v1/programs/rounds/{round}/publish -> ApplicationRoundProgressController@publish (L270-425), middleware `subscribed`
- Only the program creator (`Only the program owner can publish this round.` 403); status != draft -> 422 `This round is already published.`
  / `This round can no longer be published because it is X.`; optional body `mode: "now"` opens it this minute.
- Checklist -> 422 `{"success":false,"message":"Round is not ready to be published.","errors":{key: message}}`: `step_*`
  (`<Step> is not finished yet. Complete it before publishing.`), `dates`, `open_date` (`Open date cannot be in the past. Choose today or a later date.`),
  `close_date`, `scoring_criteria`, `score_threshold`, `max_advancing`, `ai_enabled`, `ai_provider`, `reviewers`,
  `previous_round` (`Previous round must be finalized before publishing this round.`, L373).
  Wallet-covers-fees check and AI privacy check are COMMENTED OUT (L343-364): a round publishes with an empty wallet and no privacy ack.
- So R2 can only be published D+61..D+70 (after R1 finalize, before its open date passes).
- Success 200 `{"success":true,"message":"Round published. It opens on 10 May 2027, 00:00 EAT.","data":{"opens_now":false,"open_date":"10/05/2027","opens_at":"2027-05-09T21:00:00+00:00"}}`
  (`open_date` reformatted by format.dates; `opens_at` = JSON_FORMAT `Y-m-d\TH:i:sP`, UTC as stored).
  Publishing R1 also sets program visible=1, status `published` (and its window). If the round opens now, RoundOpenedNotifier tells waiting applicants.

### S4.8 R2 work for applicants 01..07 at D+71
- Save answers: POST /api/v1/programs/applications/{application_id}/rounds/{R2}/answer (section 4) per question (`response` has no length limit there).
- Upload documents: the dedicated endpoint is unusable:
  POST /api/v1/programs/applications/{application_id}/rounds/{round_id}/documents -> RoundDocumentController@store (L30-142)
  validates top-level `document_type` + `file` (`'document_type' => 'required|string|max:100'`, `'file' => 'required|file|mimes:pdf,doc,docx,jpg,jpeg,png|max:10240'`)
  and then `in_array(document_type, $round->required_documents)` (L66-70), which is always false for the object entries the round setup
  saves (`[{label,fileType,required}]`, FE round-config/tabs/SetupTab.jsx:219) -> 422 `{"success":false,"message":"Validation failed.","errors":{"document_type":["Pitch deck: This document type is not required for this round"]}}`.
  The UI posts `round_documents[0][document_type]`/`[file]` to it (FE application/multi-round/index.jsx:186-192) -> 422 required errors.
  Working path: send the files with the submit call.
- Submit: POST /api/v1/programs/applications/{application}/current-round/submit -> ProgramRoundController@submitRound (L1814-1927), multipart.
  - Validation BEFORE the try (Laravel default 422, then wrapped): `'round_answers' => 'nullable|array', 'round_answers.*.question_id' => 'required_with:round_answers|integer|exists:round_custom_questions,id', 'round_answers.*.response' => 'nullable|string|max:1000', 'round_documents' => 'nullable|array', 'round_documents.*.document_type' => 'required_with:round_documents|string|max:100', 'round_documents.*.file' => 'required_with:round_documents|file|max:20480'`.
  - not the applicant -> 403 `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}`; round_status submitted or not_selected ->
    422 `Round cannot be submitted in current state`; not opened -> 422 notOpenReason; closed -> 422 closedReason; round not published ->
    400 `This round is not open for submissions.`; missing application -> 404 `Application not found`.
  - RoundHelperService::handleRoundSubmission (L155-262): answers via `ApplicationRoundResponse::upsert(..., ['application_id','round_id','question_id'], ...)`
    (L174-178) - the table's unique index is (application_id, question_id), so on SQLite this throws -> 500
    `Something went wrong while submitting round` (MySQL works). Documents: `files/roundDocuments/{app}/{round}`, updateOrCreate by
    document_type. Then KnockoutEvaluator, then checks: required questions (`Required question not answered: ` + `field_label`, a
    non-existent column, so blank), required documents ONLY for entries with a `type` key or plain strings (L230-247), knockout failed.
  - any check failed -> 422 `{"error":"Round submission incomplete","validation_errors":[{field,type,message}],"summary":{"total_errors":N}}`
    -> wrapped to `{"success":false,"message":"Round submission incomplete","errors":"Round submission incomplete"}`; all rolled back.
  - Success: round_status `submitted` (+ submitted_at if the column exists), history submitted_at, commit, AiReviewDispatcher::safely
    (R2 ai_assisted -> AI review queued, credits per the commercial slice), event `application.received` with `round_submission: true`.
    200 `{"success":true,"message":"Application submitted successfully","data":{"application_id":..,"round_id":..,"round_name":"Semi-Final Panel Review","status":"submitted"}}`.
  - Recipe that works on SQLite and MySQL: /answer per question, then submit with only `round_documents[i][document_type]=<required document label>` + `[file]`.

### NEG-12 actual
| Case | Actual |
|---|---|
| missing required document | NOT refused when required_documents have no `type` key (what the setup UI saves) -> 200 submitted. With `type` keys -> 422 `Round submission incomplete`, document name lost by the wrapper |
| missing required answer | 422 `{"success":false,"message":"Round submission incomplete","errors":"Round submission incomplete"}` (no field named) |
| after R2 close | 422 `{"success":false,"message":"Semi-Final Panel Review has closed (it closed on 9 Jun 2027, 23:59 EAT). Answers and submissions are no longer accepted.","errors":"<same>"}` |
| knockout "No" | via /answer: 200 and knockout_status `failed` is committed; the later submit -> 422 `Round submission incomplete`. Via submit's round_answers: 422 and rolled back, knockout_status NOT persisted |

---------------------------------------------------------------------------------------------------------------------------
## 10. Clock and `update:program-status` (Q10)

- app/Console/Commands/UpdateProgramStatus.php:32-89, scheduled hourly (app/Console/Kernel.php:24, withoutOverlapping(30), onOneServer).
  Uses `now()` (Carbon test-now respected).
  1. programs status `published` with `application_opens_at <= now` -> `open` + `program.opened` to the creator.
  2. programs status `open` with `application_closes_at < now` -> `closed` + `program.closed` to the creator.
  3. rounds `published`, round_number > 1, `opened_notified_at` null, `opens_at` within [now-1 day, now], not closed ->
     RoundOpenedNotifier: `round.opened` to applicants with current_round_id = round and round_status null/draft; sets opened_notified_at.
  4. rounds `published` with closes_at in (now+3d-60min, now+3d] -> `round.closing_soon` (days_left 3) to applicants with round_status null/draft.
- Round statuses never change by time; only the moments (`hasOpened`, `hasClosed`) matter.
- Effects to plan for:
  - After step 2 (any run after D+37 23:59:59 EAT) the program is `closed`: not listed for applicants anymore (public-programs,
    public details, get_program and sme/applications -> 404 for applicants), and apply answers `Program is not open for applications.`
  - Creating the LAST planned round sets program status `published` again (ProgramRoundController::store L703-706), whatever it was.
  - R2 `round.opened` is only sent if the command runs within 24 h after R2 opens (D+70 00:00 EAT): a single jump to D+71 09:00 skips it.
  - Notification rows: `notifications.date` uses PHP `date()` (real clock, NotificationService.php:26), created_at uses Carbon.

---------------------------------------------------------------------------------------------------------------------------
## 11. Notifications and emails in this slice (exact)

ProgramNotificationService::send (app/Service/Notification/ProgramNotificationService.php:44-111): for each recipient an in-app row
(`notifications`: receiver_id, customer_id = actor, text = `<title>\n<sentence>`, link, type `program`) and one email (Mail::send,
synchronous, errors swallowed). Applicant events are branded with the program owner's brand. Four events use owner-writable emails
(ProgramEmailTemplate::CUSTOMISABLE_EVENTS): view `programs.program_email`, subject from ProgramEmailDefaults (app/Service/Notification/ProgramEmailDefaults.php:20-95)
unless the owner saved one.

| Trigger | Event | In-app text (title + sentence) | Email subject / view |
|---|---|---|---|
| apply (signed in), R2 submit | application.received | `Application received` / `Thank you for applying. {program} received your application and will tell you the result once the round is reviewed.` | `Thank you for applying to {program}` / programs.application_received |
| apply (guest) | (direct email) | none | `Application submitted successfully` / programs.guest_application_received |
| apply (PO team) | (direct) | `You have a new application pitch.` (each team member) | `New Program Pitch` / opportunities.program_pitch (creator only) |
| accept multi-round, advance | round.advanced | `Advanced to Next Round` / `You moved on to {round} of {program}. Open your application to complete this round.` | `You're through to {round} of {program}` / programs.program_email |
| accept single-round | application.accepted | `Application Accepted` / `Good news: {program} accepted your application. Open your deal room to set up your funding plan.` | `Congratulations: your application to {program} was accepted` |
| reject | round.not_selected | `Round Update` / `Your application was not selected to continue after {round} of {program}. Thank you for taking part.` | `An update on your application to {program}` |
| document verify/reject | none | none | none |
| R2 opens (command) | round.opened | `New Round Open` / `{round} of {program} is now open. Apply before it closes.` | `New Application Round Open` / programs.round_opened |
| R2 closing in 3 days | round.closing_soon | `Round Closing Soon` / `{round} of {program} closes in 3 days ({closes_at}). Submit your application before then.` | `Application Deadline Approaching` |

The `application.submitted` event ("New Application Received") exists but is NOT used by the apply endpoint.

---------------------------------------------------------------------------------------------------------------------------
## 12. Suggested harness mapping (step -> call)

- S3.1 (D+8): GET /api/v1/programs/public-programs (bearer) and/or GET /api/v1/public/programs/{public_id}; form = GET /api/v1/programs/{id}/sme/applications.
  Assert program listed, `accepting_applications: true`, R1 questions without match_points/match_answers/knockout_fail_value.
  Record FINDING: no info fields; scoring_criteria weights visible.
- S3.2: FINDING (no server draft). Upload = part of apply; check `pitch_deck_file_url` / `file_path_url` works, then +46 min it fails.
- S3.3: POST /api/v1/programs/match-score/{id} with `round_answers` (not `custom_answers`) -> `data.match_score == 90`, statuses only.
- S3.4: POST /api/v1/programs/{id}/applications multipart with the section 3 fields + `match_score=100` -> 201, data.status `pending`,
  data.current_round_id R1, data.match_score 90; DB score_breakdown not null; notifications per section 11.
- S3.5: loop; with match_score_limit 60 expect 422 for APP-004/006/008/009 (or create the program with limit null to follow the design).
- S3.6: GET /api/v1/programs/my-applications -> only own; `status` = `{value,label,color}`.
- S4.1 (D+38): GET /api/v1/programs/rounds/{R1}/applications (+ filters) and GET /api/v1/programs/{program}/applications (breakdown).
- S4.2: PATCH .../documents/{id}/verify and /reject with `verification_notes`.
- S4.3: POST .../rounds/{R1}/applications/decide `{"action":"advance","ids":[..]}` (design state) or /accept (UI; knockout stays passed).
- S4.4: POST .../applications/{id}/reject `{"notes":"insufficient traction"}` (or decide with `reason`).
- S4.6 (>= D+61): reject APP-009 if stored, then POST /api/v1/programs/rounds/{R1}/finalize.
- S4.7 (D+61..D+70): POST /api/v1/programs/rounds/{R2}/publish.
- S4.8 (D+71): /answer per R2 question, then current-round/submit with round_documents.

---------------------------------------------------------------------------------------------------------------------------
## 13. MISMATCHES vs design

| Step | Expected (design) | Actual (code) | file:line |
|---|---|---|---|
| S2.2/S2.3/S3.1/S3.3/S3.4/A.3 | 11 program custom fields (7 scoring + 4 info), `application_fields`, `custom_answers` | Custom fields dropped; only R1 questions with use_in_match_score/match_points/match_answers; no info fields; payload key is `round_answers` | database/migrations/2026_11_25_000001_drop_program_custom_fields_tables.php; RoundMatchScore.php:199-271 |
| S3.1/E-2 | no scoring config visible | `scoring_criteria` (with `weight`) on every serialized round; round JSON `knockout_questions[].disqualify_if`; R2 raw questions; program `wallet` | ProgramController.php:721-769; ProgramApplicationController.php:200-246; PublicProgramPreviewController.php:17-56 |
| S3.2 | draft saved server-side; file stored before submit | no R1 draft endpoint (UI localStorage); files only with the apply request | ProgramApplicationController.php:321; FE useProgramApplication.js:26 |
| S3.2 | signed URL expires | 45-minute signed URL in code, but with the current sandbox wiring AppServiceProvider::boot runs last and turns links into plain never-expiring URLs | app/Traits/HasS3Files.php:30; AppServiceProvider.php:25-26, 34-48; tests/Flow/FlowTestServiceProvider.php:18-27 |
| S3.3 | preview with `custom_answers`, response = per-field status | key `round_answers`; response `{match_score, below_threshold, breakdown_for_applicant[{question_id,question_text,status}]}`, wrapped in `data` on the authenticated route | MatchController.php:22-76 |
| S3.4/S3.5/A.3/E-3 | limit 60 is advisory; all 10 apply; APP-004/006 accepted in R1 | minimum is a hard 422 at apply: APP-004 (50), APP-006 (55), APP-008 (15), APP-009 (0) cannot apply | ProgramApplicationController.php:483-490 |
| S3.5/S4.5 | APP-009 knocked out per code | with limit 60 refused before knockout runs; when stored: knockout_status `failed` only, status pending, round_status submitted, not auto-rejected, blocks R1 finalize until rejected | ProgramApplicationController.php:483-507; KnockoutEvaluator.php:10-66 |
| A.3 | optional scored fields (cert, employees, smallholders); cert is a file | scored questions must be required; a scored file question gives everyone the points | RoundMatchScore.php:62 (prepareQuestionForSave) |
| A.5/A.6 | engine sum(w x m)/sum(w) x 100, half-up integer; proportional mode | sum of earned points (not normalized; scaled only over answered questions), round(.,1); no proportional mode (per-option points emulate it) | RoundMatchScore.php:214-262, 705+ |
| S3.4 | business + requested amount from the applicant | UI never sends `business_id`, always sends `total_amount_requested = funding_per_business` | FE useProgramApplication.js:385-394 |
| A.1 | each applicant has one business listing | listing creation needs KYC verified + LIPR wallet; only applicant01 has a wallet | BusinessController.php:115-131 |
| NEG-10 duplicate | 409 | 201 (409 commented out in the working tree; HEAD returns 409) | ProgramApplicationController.php:441-445 |
| NEG-10 org user | 403 | 201 | ProgramApplicationController.php:321-372 |
| NEG-10 missing required field | 422 naming the field key | 422 `errors.round_answers` listing question IDs | ProgramApplicationController.php:417-421 |
| NEG-10 option not in list | 422 | 201 (no option check; scores 0) | ProgramApplicationController.php:905-972 |
| NEG-10 after deadline | 422 deadline | `The application deadline has passed.` only until update:program-status closes the program; then `Program is not open for applications.` | Program.php:228-253; UpdateProgramStatus.php:47-53 |
| A.3 KYC not required | (consistent) | `require_kyc_verification_to_apply` is never enforced even when true | ProgramDiscoverList.php:70 only |
| S3.6 | badge `{value,color}` | `{value,label,color}`; only `status` is a badge in my-applications | ProgramApplicationController.php:180 |
| S4.1 | documents have signed URLs in the list | round list rows and the documents index have no links; links only in show `round_data.documents.uploaded[].file_path_url` | RoundDocumentController.php:161-193; RoundHelperService.php:80-124 |
| S4.2 | applicant notified | no notification/email on verify or reject; reject without notes -> 500 | RoundDocumentController.php:205-281 |
| S4.3 | approved, R2, draft, average null, eligible false, knockout pending | accept (UI path) leaves knockout_status `passed`, average/eligible/assigned untouched; advance/decide match the design; accept is creator-only | ProgramApplicationController.php:623-719; ProgramRoundController.php:1594-1700 |
| S4.4 | reason stored ("insufficient traction") | API field is `notes`; UI sends `reason`, which is ignored -> note `Manually rejected` | ProgramRoundController.php:1772-1781; FE RightSidebar.jsx:221 |
| NEG-11 applicant accepts | 403 | 403 `Unauthorized.` (also for every PO team member who is not the creator) | ProgramApplicationController.php:625-627 |
| S4.6 | discover how R1 finalizes | POST rounds/{R1}/finalize works for manual rounds; needs every R1 application decided and the day after review_period_end (>= D+61) | ProgramRoundController.php:927-984 |
| S4.7 | wallet funds cover fees, privacy ack | both checks commented out; R2 publish only possible D+61..D+70 (previous_round finalized + open date not past) | ApplicationRoundProgressController.php:343-375 |
| S4.8 | upload pitch deck + business plan, submit | document endpoint always 422 for object required_documents; UI sends wrong field names to it and submits an empty form; answers in submit use an upsert that fails on SQLite; answers in submit max 1000 chars | RoundDocumentController.php:59-70; RoundHelperService.php:174-178; FE multi-round/index.jsx:186-206 |
| NEG-12 | 422 naming field/document | wrapper drops `validation_errors`; required documents without `type` not enforced; question label blank (`field_label`) | StandardizeProgramMutationResponse.php:39-44; RoundHelperService.php:223, 230-247 |
| NEG-12 knockout | knocked out | via submit: 422 and rolled back (not persisted); via /answer: persisted failed | RoundHelperService.php:250-258; RoundQuestionController.php:267 |
| S2.10 (seen here) | `ai_review_disclosure` visible to applicants | null for R1 (manual); text only on AI rounds | ProgramRound.php:51-57 |

---------------------------------------------------------------------------------------------------------------------------
## 14. Other risks found (not design rows)

- Cross-applicant leak: GET /api/v1/programs/applications/{id}/rounds-history (applicant allowed) returns every applicant's answers,
  documents (signed links), reviewer scores, and reviewer emails/fees for each round (ProgramApplicationController.php:263-291, ProgramRound.php:126-177).
- PO personal data to guests: /home/programs and public-programs serialize the program `owner` user row (email, phone, dob, lipr_wallet...) (ProgramController.php:139, 172).
- /home/programs lists hidden (`visible=0`) and closed programs (ProgramController.php:131); apply does not check `visible`.
- A failed knockout never blocks accept/advance; a knocked-out applicant can be moved to R2.
- Answers can be edited after submission while R1 is open (/answer) and the score is recomputed without re-checking the minimum.
- R1 `round_documents` store no original_filename/file_size/mime_type (commented out, ProgramApplicationController.php:1010-1012).
- Refused applications leave their s3 files behind (unlink uses public_path, L596-602).
- PO new-application link always program-level (legacy `[legacy]_type` null, L520).
- Login with a wrong password is HTTP 200 `auth:false` (harness must look for `token`).
- `AiReviewDispatcher::safely($application,false,Auth::id())` on the public apply route passes null as initiator (web guard).

---------------------------------------------------------------------------------------------------------------------------
## 15. Pre-seeded questions answered

- Q-ROUND1FIN: R1 is finalized with POST /api/v1/programs/rounds/{R1}/finalize (manual mode branch). Not blocked for round 1, but
  requires: round published, the day after review_period_end (D+61), no application still in R1 with round_status
  submitted/assigned/under_review/scored/draft, and round 2 existing. Accepted applicants already left R1 (current_round_id = R2);
  rejected ones are `not_selected`. Result: R1 `finalized`, response `data.advanced` = history rows with outcome advanced/awarded.
- Q-KNOCKOUT: answers go in `round_answers` (apply) or /answer (later rounds) against questions of type `knockout` /
  `knockout_yes_no` with `knockout_fail_value`. A failing answer at apply sets only `knockout_status = failed` (201, status pending,
  round_status submitted, no AI, no auto-assign). In a later round's submit it makes the submit 422 and is rolled back.
- Q-AIR1: AI runs only for rounds whose `review_method` is ai_assisted/ai_only (ProgramRound::usesAi). R1 defaults to `manual`, so the
  apply-time AiReviewDispatcher call is a no-op and no credits are used in R1.
