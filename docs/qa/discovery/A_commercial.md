# A — Commercial module: API contract checked against the code

- **Repository:** `d:\Projects\Tujitume Split\tujitume-api` (Laravel 10, PHP). The discovery was read-only and was done on 2026-12-06.
- **Scope:** S1 (every row), NEG-1, NEG-2, NEG-3, S13.2, S13.3, S13.4, S13.6, S13.7, E-1, E-6 and Appendix A.2.
- **The code wins.** Every claim below cites file:line.
- **Line numbers** refer to the working tree as it was read. Several commercial files have uncommitted edits (see `git status`).
- **Paths:**
  - Module code is under `app/Modules/Commercial/...`, written `M/...` below.
  - Routes are in `routes/api/pricing.php`, written `R` below. The module provider loads this file (`M/CommercialServiceProvider.php:62`).

---

## 0. Conventions shared by every commercial endpoint

- **Envelope.** Commercial endpoints use `ApiResponseResource` through `M/Http/Controllers/Concerns/Responds.php:13-21`.
  - Success: `{"success": true, "message": "<text>", "data": <payload>}`.
  - Error: `{"success": false, "message": "<text>", "errors": {"code": "<machine_code>", ...extras}}`.
- **Domain exceptions** are handled by `Responds::domain()` (`Responds.php:24-32`):
  - `ProposalBlocked` returns 422 with `errors.code` = the exception code and `errors.violations` = `[ {code, severity, message, field, concession_type?, covered?}, ... ]`.
  - Any other `\DomainException("code[:message]")` takes its status from `ErrorCatalog::STATUS`. Otherwise it uses the default the caller passes; **if none is passed the default is 409.**
  - `ErrorCatalog::STATUS` (`Concerns/ErrorCatalog.php:8-11`): `not_account_admin` 403, `four_eyes` 403, `no_contract` 404, `mpesa_unavailable` 502, `fx_unavailable` 503, `cap_required` 422, `auto_recharge_unavailable` 422, `invalid_control` 422, `approved_up_to_required` 422, `amount_invalid` 422.
  - Default messages are in `ErrorCatalog::MESSAGES` (`ErrorCatalog.php:13-40+`). Examples: `proposal_not_approved` → "Only an approved proposal can be sent."; `four_eyes` → "Someone other than the preparer must decide this."
- **Validation errors** use Laravel's default format, not the envelope: 422 `{"message": "...", "errors": {"<field>": ["..."]}}`.
- **Pagination.** `data = {"items": [...], "pagination": {"current_page", "per_page", "total", "last_page"}}`. `?per_page` accepts 1..100 and defaults to 15 (`Responds.php:34-43`).
- **Status objects.** `{"value": "<enum>", "label": Str::headline(value), "color": config("commercial.status_colors.<group>.<value>") ?? "neutral"}` (`M/Support/MoneyView.php:45-50`). The color map is at `config/commercial.php:121-134`.
- **Option objects.** `{"value", "label"}` (`MoneyView.php:52-57`).
- **Customer money.** `{"amount_minor": int, "currency": "USD", "display": "USD 1,500.00", "kes_minor": int|null, "kes_display": "KES …"|null}` (`MoneyView.php:12-27`).
- **Unit prices.** `{"amount": "1.1250", "currency": "USD", "display": "USD 1.125", "kes_display": …}` (`MoneyView.php:30-36`).
- **Credits.** Always a string with 4 decimals, for example `"300.0000"`.
- **Module switch.** Every commercial route carries the `commercial.enabled` middleware and **returns 404 while the module is off**. `config/commercial.php:11` defaults to `false` (env `COMMERCIAL_ENABLED`). The module's hooks also return their default while it is off (`CommercialServiceProvider.php:69-79`).

---

## 1. What the harness must set up

| Setting / seed | Where | Default | Harness value | Reason |
|---|---|---|---|---|
| `commercial.enabled` | `config/commercial.php:11` (env `COMMERCIAL_ENABLED`) | `false` | `true` | While off, routes return 404, hooks return their defaults and `commercial:task` prints "commercial.enabled is off: nothing to do." and exits 0 (`M/Console/CommercialTask.php:38-41`). |
| `commercial.metering` | `:14` (`COMMERCIAL_METERING`) | `false` | `true` | Events without a reservation key (document/OCR pages, AI log, import AI) are recorded only when this is on. Review events are recorded regardless because they carry a reservation key (`M/Metering/UsageMeter.php:49-52`). |
| `commercial.enforcement` | `:17` (`COMMERCIAL_ENFORCEMENT`) | `'off'` | `off` for S1; `enforce` for S13.2, S13.3 and S13.7 | Values are `off`, `warn` and `enforce` only. A per-org override exists in `commercial_org_flags.enforcement`, with **no API** (`M/Support/OrgAccess.php:52-58`). |
| `commercial.single_admin` | `:21` (`COMMERCIAL_SINGLE_ADMIN`) | **`true`** | `false` for the four-eyes rows (NEG-2 "403", S1.6 admin2) | In single-admin mode every admin holds every permission, there is no four-eyes rule, settings take effect at once, and needs_approval items get an automatic concession. |
| `commercial.contracts.auto_create` | config | `true` | keep | Acceptance creates the contract by itself (see S1.9). |
| `commercial.storage_disk` | `:118` (`COMMERCIAL_DISK`) | `'s3'` | `local` or a fake | Proposal and invoice PDFs are written on send, on the PDF endpoints and on file download (`M/Documents/Pdf.php:42-50`). |
| `commercial.fx.source_url` | `:31` (`COMMERCIAL_FX_URL`) | `https://api.frankfurter.dev/v2/rates?base=USD` | Seed a rate and use `Http::fake` | `Fx::current()` **makes an HTTP call** whenever the newest USD→KES row is older than 24 h (`M/Money/Fx.php:16-23`). It skips the call only when `app()->runningUnitTests()` (`Fx.php:27`). It is called by billing overview/credits, proposal send, invoice issue and others. Re-seed after any clock jump over 24 h. |
| `commercial.intake.captcha.provider` | `:40` (`COMMERCIAL_CAPTCHA`) | `'none'` | `none` | |
| Mail | `.env` | — | `array` or `log` | `CommercialNotifier` sends through `EmailService::send` → `Mail::send(view)`, so `Mail::fake()` does **not** capture it. Use the array transport (`app('mailer')->getSymfonyTransport()->messages()`) as `tests/Feature/Commercial/PublicIntakeTest.php:38-51` does. `CommercialNotifier::$sent` (static, in-process only) stores `{event, email, subject, lines}` **without action_url** (`M/Notifications/CommercialNotifier.php:33,78-80`). |
| Roles | `Database\Seeders\RoleSeeder` | — | must be seeded | The website intake throws `'The super_admin role has not been seeded.'` without it (`M/Intake/RequestAccounts.php:287-289`). The commercial tests seed it (`tests/Feature/Commercial/CommercialTestCase.php:20`). |
| Reference data | migration `2026_12_01_000004_seed_commercial_reference_data.php` | — | run migrations | See the list below this table. |

**Seeded by migration `000004`:**
- **Action types** (lines 19-34). Only `application_review` is billable. The others are `document_analysis` (per_page), `ocr_page` (per_page), `eligibility_check`, `summary_or_report`, `knowledge_task`, `import_mapping` and `provider_probe`.
- **Draft policy v1** (lines 36-47):
  - prepaid 2.0000, payg 2.2500, volume 1.7500–2.0000, credit_value 1.0000;
  - max_pilot_discount_months 6, alert_thresholds [70, 85, 100], default_control admin_approval;
  - reservation_ttl 30, rounding increment 100 minor, charge_policy all false;
  - margins, minimum subscription and validity are **NULL**.
- **Free-tier provider cost rates** at 0 (lines 54-69).
- **`manage` permission** for every admin that existed when the migration ran (lines 71-75).

---

## 2. Q2: staff console authentication — how a runner acts as staff

**Who staff are.** Staff are rows in the `admins` table (`App\Models\Admin`). They use the session guard `admin` (`config/auth.php:44-47`). They are **not** users of type 7.

**Route middleware.** The staff API group is `R:77-167`, prefix `api/v1/commercial/admin`, middleware `['web', 'commercial.enabled']`. Each sub-group adds `commercial.staff:<perm>`, implemented by `M/Http/Middleware/EnsureStaffPermission.php:14-23`:

| Situation | Response |
|---|---|
| No admin session (including a Sanctum PO or applicant token) | **401** `{"success":false,"message":"Sign in to the admin panel.","errors":{"code":"unauthenticated"}}` |
| Admin without the permission | **403** `errors.code` `forbidden`, message `You need the commercial "<perm>" permission.` (`<perm>` is the literal string, for example `manage|finance`) |

**Permissions.** These are `manage`, `approve` and `finance` (`M/Support/StaffAccess.php`).
- With `single_admin=true` (the default), every admin holds all three. `GET api/v1/commercial/admin/me` → `data.permissions = ["manage","approve","finance"]` and `data.flags.single_admin = true` (see `OneAdminFlowTest.php:55-58`).
- With four-eyes, assign permissions with `php artisan commercial:staff {email} {manage|approve|finance} [--revoke]` (`M/Console/CommercialStaff.php:12-34`) or call `StaffAccess::assign($id, $perm)`.

**Logging in.** The admin login is an HTML form: `POST /admin/login` or `POST /admin/adminLogin` with `email` and `password` (`routes/api/v1/admin.php:18-20`; `AdminController::adminLogin` at `app/Http/Controllers/Admin/AdminController.php:51-68`). It responds with a 302 redirect to `admin.dashboard`. The routes sit in the `web` group, so **CSRF applies**. Only `api/lipr-callback`, `login-from-token` and `laravel-websockets/auth` are exempt (`app/Http/Middleware/VerifyCsrfToken.php:14-19`).

**Recommendation:**
1. **In-process (Pest or the runner on the test kernel)**, do what the module tests do (`tests/Feature/Commercial/CommercialFixtures.php:67-78`):
   - create the admin with `Admin::create(['name','email','password' => Hash::make(...)])`;
   - with four-eyes, call `StaffAccess::assign(id, perm)` for each permission;
   - act as staff with `$this->actingAs($admin, 'admin')`.
2. **CSRF in-process.** `VerifyCsrfToken` is skipped only when running in console **and** `APP_ENV=testing`. If the sandbox uses another environment (for example `flow`), call `withoutMiddleware(VerifyCsrfToken::class)` or every POST/PUT/PATCH returns 419.
3. **Over real HTTP (Newman):**
   - `GET /admin/login` to collect the session and `XSRF-TOKEN` cookies;
   - `POST /admin/login` with form fields `_token`, `email` and `password`;
   - call `/api/v1/commercial/admin/*` with the session cookie, the `X-XSRF-TOKEN` header (the URL-decoded cookie value) and `Accept: application/json`.
4. **Resetting auth between actors.** `Audit::actor` checks the admin guard first, then Sanctum. When one app instance serves several actors, call `Auth::forgetGuards()` (or `app('auth')->forgetGuards()`) between them. Otherwise audit rows get the wrong actor, and the cached Sanctum user can leak into the next request.

**Four-eyes behaviour** (`single_admin=false`):
- The approver must differ from the preparer on proposal approve/reject (`ProposalService.php:120-124,143-147`) and on approvals of other records.
- `approve-and-send` then always returns 403 `four_eyes` (`ProposalService.php:158-160`).

---

## 3. Q1: lead creation — public endpoints

### 3.1 `GET /api/v1/public/commercial/intake-config`
- **Handler:** `IntakeController@config` (`M/Http/Controllers/Public/IntakeController.php:13-26`), route `R:39`.
- **Middleware:** `api`, `commercial.enabled`, `throttle:60,1,commercial-intake`. No authentication.
- **200 response:** `data = {website_message, sources:[{value:'start_pilot',label:'Start a Pilot',description:'You are ready to test a defined program.'},{value:'request_proposal',label:'Request a Proposal',description:'You want scope and pricing first.'}], captcha:{provider,site_key}, honeypot_field:'website'}`.
- **No price** appears anywhere (tested at `PublicIntakeTest.php:53-58`).

### 3.2 Website form: `POST /api/v1/contact/request-demo`

This is the only public lead intake. `POST /api/v1/public/commercial/leads` was removed and returns 404 (DECISIONS D-017/D-018; `PublicIntakeTest.php:57`).

- **Route:** `routes/api/v1/public.php:108`, middleware `throttle:10,1,request-demo` (per IP).
- **Handler:** `App\Http\Controllers\Misc\DemoRequestController@store` (`app/Http/Controllers/Misc/DemoRequestController.php:28-75`).
- **Validation rules, verbatim** (lines 30-41):
  ```
  name               required|string|max:150
  org                required|string|max:255
  email              required|email|max:191
  request_type       required|string|in:[DemoRequest::REQUEST_TYPES + legacy keys]  -> demo, proposal, pilot, info (+ legacy meeting->info, consultation->proposal, trial->pilot)
  program_industry_id nullable|integer|exists:program_industries,id
  notes              nullable|string|max:5000
  timezone           nullable|string|max:64|in:timezone_identifiers_list()
  website            nullable|string|max:200      (honeypot)
  captcha_token      nullable|string|max:4000
  ```
- **Email** is lower-cased and trimmed (line 43).

**Responses.** These are **not** the commercial envelope:

| Case | Status | Body |
|---|---|---|
| Invalid field (for example the email) | 422 | Laravel validation `{"message", "errors":{"email":[...]}}` |
| Honeypot `website` filled | **201** | `{"message":"Thank you. Your request was sent. We have emailed you a confirmation and will reply soon."}`. **Nothing is stored** (lines 45-48). |
| Disposable domain (pilot/proposal only) | 422 | `{"message":"Please use your work email address.","code":"disposable_email","errors":{"email":["Please use your work email address."]}}` (`RequestAccounts.php:51`). The list is in `config/commercial.php:44-48`, for example mailinator.com and yopmail.com. |
| Captcha fails (provider configured) | 422 | `{"message":"Please complete the verification and try again.","code":"captcha_failed"}` (`RequestAccounts.php:52`) |
| Email belongs to another account type, or a type-4 user without an org | 409 | `code: email_in_use` (`:55-57`) |
| Email belongs to an org member who is not account admin | 409 | `code: not_account_admin` (`:58-60`) |
| An open lead of the **same source** exists (status in `new…proposal_sent`) | 409 | `{"message":"You already have an open \"<label>\" request. …","code":"request_already_open","status":"<lead status>"}`. The link is emailed again only if the last one was sent more than 10 minutes ago (`:62-69, 210-224`). |
| demo/info duplicate (legacy path) | 409 | `code: request_already_open` (`DemoRequestController.php:55-61`) |
| Throttle exceeded | 429 | on the **11th** request in one minute |
| Pilot/proposal success | **201** | `{"message":"Thank you. We emailed a link to <email>. Open it to choose a password and complete your proposal request.","link_sent":true}`. For pilot the wording is "pilot request". For an existing account: "… Sign in with it to complete your … request." (`RequestAccounts.php:76-86`) |
| demo/info success | 201 | `{"message":"Thank you. Your … request was sent. …","link_sent":false}` |

**No lead data and no prices are returned.** `PublicIntakeTest.php:62` asserts that no `USD|KES <digits>` appears.

**Side effects of a pilot or proposal request:**
1. A `demo_requests` row is created. A **Lead** is created by `LeadService::fromDemoRequest` (`M/Pricing/LeadService.php:23-36`):
   - `reference` `LEAD-YYYY-NNNNNN`;
   - `source` `start_pilot` (request_type pilot) or `request_proposal` (proposal);
   - `status` `new`;
   - `demo_request_id`, `contact_email` and `org_name` set.
2. **An account is opened** by `RequestAccounts::open`/`create` (`RequestAccounts.php:92-121, 273-296`):
   - User: `user_type_id` 4, **password null**, `invited_at`.
   - Organization: owner, type `other`, status `pending_verification`, `is_trial` false.
   - Workspace: slug = `Str::slug(org)` made unique, 60 characters at most. For "Harvest Forward Foundation" this is `harvest-forward-foundation`.
   - `organization_user_roles` row: role `super_admin`, status **pending**, invitation token hash, expiry now + 14 days.
   - `UserSetting`: currency KES and the timezone.
   - The lead gets `account_user_id` and `organization_id` (`RequestAccounts.php:241-246`).
3. **Emails:** exactly two (`PublicIntakeTest.php:60-79`).
   - Customer: `commercial.request_link`, subject "Set your password to continue your proposal request" (or "pilot request"). The button URL is `{FRONTEND_URL}/organization-invitations/accept?token=<64 chars>&next=%2Frequest%2F<pilot|proposal>`. Regex to extract it: `PublicIntakeTest.php:46-51`.
   - Team: a notice to `mail.tujitume.contact_email` containing `/admin/commercial#/leads/<id>` (`PublicIntakeTest.php:78`). This one is not sent through `CommercialNotifier`.
   - **The auto-reply is not sent here.** See 3.4.

### 3.3 Claiming the account (this replaces "register" in S1.10)

- `GET /api/v1/organization-invitations/{token}` (`routes/api/v1/auth.php:38`) → 200 `{"data":{"email","first_name","organization_name","expired":false,"password_only":true,"can_resend":true,"next":"/request/pilot"}}` (`PublicIntakeTest.php:84-85`).
- `POST /api/v1/organization-invitations/accept` (`auth.php:35`; `app/Http/Controllers/Account/UserController.php` `acceptOrgTeamInvitation`):
  - **Rules:** `token` required, string, size 64. `display_name` and `phone` are nullable for the owner and required for team invitees. `password` is required, confirmed and must satisfy `Password::min(8)->mixedCase()->numbers()`.
  - **Success:** 200 `{"message":"Your account is ready.","user":{UserResource}}`. **No token is returned.**
  - **Effects:** the password is set, `email_verified_at` is set, and the membership becomes `active`.
  - **Bad or expired token:** 422 "This invitation is invalid or has expired."
  - After this, log in through the auth slice to get a Sanctum token.
- **Why claiming matters.** Customer emails skip users whose password is null (`CommercialNotifier.php:97-104`): invoices, alerts, continuation requests, discount reminders. The PO must claim the account **before launch** or the S1.11 invoice email is never sent.

### 3.4 Private request form (the A.2 "qualification" goes here)

- **Routes:** `R:60-61, 65-67`. Org middleware applies (§5). `{type}` is `pilot` or `proposal`.
- **Handler:** `M/Http/Controllers/Org/RequestController.php`.

| Method + URI | Who | Rules / behaviour | Success |
|---|---|---|---|
| `GET /api/v1/commercial/org/requests` | any member | | 200 `data={items:[...], can_manage}` |
| `GET /api/v1/commercial/org/requests/{type}` | any member | | 200 `data={state, answers{...prefilled}, schema, ..., can_manage}`. `state` is one of new, draft, submitted, in_review, proposal_sent, accepted, active. |
| `PUT …/requests/{type}/draft` | `commercial.org:admin` | `answers` present\|array; `step` nullable\|integer\|min:0\|max:20 | 200 "Draft saved." `{draft_saved_at, reference}` |
| `DELETE …/requests/{type}/draft` | admin | | 200 "Draft cleared." |
| `POST …/requests/{type}` | admin, `throttle:10,1,commercial-request` | `answers` required\|array. `acknowledged` must be truthy, else 422 `acknowledgement_required` "Please confirm that you have checked your answers.". `RequestForm::validate` errors give 422 `validation_failed` with `errors.fields`. A locked request gives 409 `request_locked`. | **201** "Thank you. Your request was sent." plus the show payload |

**Required answers** (`M/Intake/RequestForm.php`):
- **Proposal:** `org`, `orgType`, `country`, `contact`, `email`, `role`, `problem`, `period` (`12m|3m|1m|custom`), `months` (only when `custom`, 1..120), `basis`, `readiness` (`broad|pilot|scope`), `initialScope` (`one|selected|full|discovery`), `success`.
- **Pilot:** `org`, `orgType`, `country`, `contact`, `email`.
- **Working payloads:** `cmProposalAnswers` and `cmPilotAnswers` at `tests/Feature/Commercial/CustomerRequestTest.php:26-39`.

**Submit side effects** (`M/Intake/CustomerRequests.php:101-119`):
- The lead gets `qualification={form,version:2,answers}`, `form_submitted_at`, `country`, `sector`, `contact_role` and related fields.
- `AutoScope::refresh` creates **scope v1** (created_by null) and moves the lead to **`scoping`** (`M/Intake/AutoScope.php:22-30`; `LeadService.php:58-68`).
- `LeadService::notifySubmitted` sends:
  - `commercial.lead_received` to the customer on the **first** submit only. This is the no-price auto-reply: subject "Thank you for your interest in Tujitume", body = `config('commercial.intake.auto_reply')`.
  - `commercial.new_lead` internally on every submit: subject "New request to price: <org> (<source>)", or "Request changed: …" for a resubmission.

### 3.5 Lead enums and duplicates

- **Statuses** (`M/Models/Lead.php:10-13`): `new, contacted, discovery, scoping, costing, proposal_draft, pending_approval, proposal_sent, accepted, contracted, launched, pilot_review, renewal, lost`.
- **Open statuses:** the first 8, `new` through `proposal_sent`.
- **Sources:** `start_pilot`, `request_proposal`.
- `LeadService::transition` (`LeadService.php:38-48`) accepts any status, **backwards included**. `lost` needs `lost_reason`, else 422 `lost_reason_required`.
- `advance()` (`:51-56`) only ever moves forward. The services call it automatically.
- **Duplicates:** there is no 24-hour window and no "duplicate" flag. While a lead of the same source is open, a second request returns 409 `request_already_open`. A different source (pilot vs proposal) for the same email is allowed (`PublicIntakeTest.php:124-142`).

---

## 4. Q3: the staff pipeline — every endpoint, in flow order

Every staff endpoint uses middleware `web` + `commercial.enabled` + `commercial.staff:<perm>`. A wrong actor gets the 401 or 403 described in §2. The base is `/api/v1/commercial/admin`.

### 4.1 Leads (`commercial.staff:manage`; `M/Http/Controllers/Admin/LeadAdminController.php`)

| Method + URI | Handler (lines) | Rules / query | Success |
|---|---|---|---|
| GET `/leads` | index 33-59 | `status` (csv), `source`, `q`, `view=todo\|waiting\|running\|closed`, `export=csv` | 200 "Leads." paginated rows. With `view`, also `counts`. |
| GET `/leads/{lead}` | show 61-72 | | 200 "Lead." row + `notes, staff_notes, integration_tags, utm, organization_id, demo_request_id, customer{organization,contact_email,lead_id,account,invite}, lost_reason, brief{type,sections,warnings}, scope, scopes, proposals, time_entries, contract{id,status,organization_id}` |
| PATCH `/leads/{lead}` | update 97-121 | Verbatim: `status` nullable,in:Lead::STATUSES · `lost_reason` nullable\|string\|max:500 · `owner_admin_id` nullable\|integer\|exists:admins,id · `staff_notes` nullable\|string\|max:10000 · `integration_tags` nullable\|array, `.*` string\|max:60 · `organization_id` nullable\|integer\|exists:organizations,id · `org_name` sometimes\|required\|string\|max:190 · `contact_name` sometimes\|required\|string\|max:120 · `contact_email` sometimes\|required\|email\|max:190 · `contact_phone` nullable\|string\|max:40 · `contact_role` nullable\|string\|max:120 · `country` nullable\|string\|max:80 · `sector` nullable\|string\|max:120 | 200 "Lead updated." row. `lost` without a reason → 422 `lost_reason_required`. |
| POST `/leads/{lead}/scopes` | storeScope 149-161 | Verbatim: `summary` nullable\|string\|max:5000 · `minimum_outcome` nullable\|string\|max:2000 · `inclusions`, `exclusions`, `third_party_dependencies` nullable\|array · `volumes` nullable\|array, `volumes.*` array · `custom_development_items` nullable\|array, `.*.description` required_with:custom_development_items\|string\|max:500, `.*.hours` nullable regex `/^\d{1,5}(\.\d{1,2})?$/` · `integrations` nullable\|array · `ai_control_preference` nullable\|in:hard_stop,admin_approval,capped_payg,auto_recharge | **201** "Scope saved." with the Scope model. The version is max+1, so **v2 after the auto scope**. Lead advances to `scoping`. Custom development items get `separately_priced:true`. Volumes format: `volumes.{normal\|high\|exceptional}.ai_actions.{action_type}=units`, which feed the calculator scenarios (`ProposalService.php:261-274`). |
| POST `/leads/{lead}/invite` | invite 124-134 (throttle 10/min) | | 200 "The link was emailed to <email>." + customer summary. Failure → 409 `invite_failed`. |
| GET `/leads/{lead}/calculator-defaults` | 79-95 | `proposal`, `fresh` | 200 "Calculator." `{input, output, assumptions, lead, limits{max_pilot_discount_months}, proposal, suggestions}` |
| GET `/organizations?q=` | 137-147 | | 200 `[{id, name, email}]` (trial orgs excluded) |
| GET/POST/PATCH/DELETE `/time-entries…` | 163-197 | | 200/201 |

**Lead row** (`LeadAdminController` `row`): `{id, reference, source{value,label}, status{value,label,color}, org_name, country, sector, contact_name, contact_email, contact_phone, contact_role, owner_admin_id, proposals_count, created_at, form_submitted_at, draft_saved_at, next_step}`.

### 4.2 Pricing setup (needed before any proposal)

Permissions: `manage|finance` to read, `finance` to write. Handlers are in `M/Http/Controllers/Admin/PolicyAdminController.php` and `CostingAdminController.php`.

**`GET /pricing-settings`** (30-33): 200 `{values, ai_costs:[{key,label,cost}], missing:[...], factors{prepaid,payg,credit_value,payg_per_credit}, policy{...}}`.

**`PUT /pricing-settings`** (35-59). Rules, verbatim:
```
min_subscription            required|regex:/^\d{1,9}(\.\d{1,6})?$/
min_gross_margin_pct        required|regex:/^\d{1,2}(\.\d{1,2})?$/     (below 100)
impl_target_margin_pct      required|same pct regex
contingency_pct             required|same pct regex
max_pilot_discount_months   required|integer|min:0|max:24
default_credit_validity_days required|integer|min:1|max:3650
default_control             required|in:hard_stop,admin_approval,capped_payg
implementation_hourly_cost  required|money regex
support_hourly_cost         required|money regex
ai_costs                    nullable|array ; ai_costs.* nullable|regex:/^\d{1,9}(\.\d{1,6})?$/
fx_rate                     nullable|regex:/^\d{1,6}(\.\d{1,8})?$/
```
- **Validation message:** `'*.regex' => 'Enter a number, e.g. 25 or 25.50 (percentages below 100).'`
- **200 message:** "Saved. These settings are used from now on." In four-eyes mode: "Saved. Waiting for approval: the price rules and the AI credit rates. The rest is used from now on."
- **Effects:**
  - In single-admin mode, a new active policy version and a re-derived active rate card take effect at once.
  - Staff rates are written for roles **`implementation`** and **`support`** only.
  - `ai_costs` sets `commercial_action_types.reference_loaded_cost_micros`.
  - The settings form **cannot** change the factors, the volume range, the credit value or the thresholds. Those come from the seeded policy, or from `POST /policies` + `PATCH /policies/{id}` + `POST /policies/{id}/request-approval` (rules at `PolicyAdminController.php:118-132`).
- **Working payload:** `cmSettings()` at `tests/Feature/Commercial/OneAdminFlowTest.php:36-40`.

**Costing** (`CostingAdminController.php:94-125`). Rules, verbatim. Money values must be **strings** matching `/^\d{1,12}(\.\d{1,6})?$/`.
- `POST /costing/staff-rates`: `role` required\|string\|max:60, `hourly_cost` required money string, `currency` nullable\|in:USD, `effective_from` required\|date, `effective_to` nullable\|date\|after_or_equal:effective_from.
- `POST /costing/cost-items`: `category` in hosting,database,storage,monitoring,backup,security,communications,other; `name`; `monthly_amount`; `allocation_driver` in applications,documents,storage_gb,users,programs,equal,fixed; `effective_from`; `effective_to`.
  - The `fixed` driver allocates 100% to every calculation.
  - Other drivers use live table counts, so they are not deterministic (`M/Costing/CostCatalog.php:32-54`).
- `POST /costing/ai-cost-rates`: `provider`; `model`; `unit` in input_token,output_token,ocr_page,document_page,request,storage_gb_month; `unit_cost_per_million`; `is_free_tier`; `effective_from`. These are created as draft; single-admin puts them in use at once (`:86-92`).
- `PATCH /costing/action-types/{id}`: `label`, `unit`, `is_billable`, `active`, `reference_loaded_cost`. `key` is prohibited on PATCH. In single-admin mode this calls `RateCards::refreshActive`, which derives a new active card (`:86-92`).

**Rate cards:**
- `POST /rate-cards/derive` gives 201, or 422 `reference_costs_missing` when a billable action has no reference cost (`M/Pricing/RateCards.php:48-56`).
- `POST /rate-cards/{id}/request-approval`.
- Formula: `credits_per_unit = reference_loaded_cost × prepaid_factor / credit_value` (`RateCards.php:77-83`).
- `RateCards::credits` returns **0 for non-billable actions** (`:30-37`).
- **A contract keeps the rate card that was active when its proposal was saved** (`ProposalService.php:307`; `ContractService.php:50`). Configure billable actions before saving the proposal.

### 4.3 Calculator (`commercial.staff:manage`; `M/Http/Controllers/Admin/ProposalAdminController.php`)

**`POST /calculator/run`** (31-38). Input rules are shared with proposals (`input()` 183-216, verbatim):
```
currency nullable|in:USD ; billing_period nullable|in:monthly,quarterly,annual ; policy_id nullable|integer|exists:commercial_policies,id
implementation_fee_minor nullable|integer|min:0 ; implementation.hours nullable|array ; implementation.hours.*.role required|string ; implementation.hours.*.hours required|regex:/^\d{1,6}(\.\d{1,2})?$/
subscription nullable|array ; subscription.proposed_minor nullable|integer|min:0 ; subscription.pilot_minor nullable|integer|min:0
subscription.discount_expiry_date nullable|date ; subscription.included_credits nullable|regex:/^\d{1,12}(\.\d{1,4})?$/
bundles nullable|array ; bundles.*.credits required|regex:/^\d{1,12}(\.\d{1,4})?$/ ; bundles.*.factor nullable|regex:/^\d(\.\d{1,4})?$/
prepaid_factor, payg_factor nullable|regex:/^\d(\.\d{1,4})?$/
control_mode nullable|in:hard_stop,admin_approval,capped_payg,auto_recharge ; monthly_cap_minor nullable|integer|min:1
custom_development, integrations, support_addons, concessions nullable|array ; concessions.*.expires_at nullable|date ; cost_components nullable|array
credit_terms nullable|array ; credit_terms.validity_days nullable|integer|min:1|max:3650 ; credit_terms.rollover nullable|boolean ; credit_terms.usage_period nullable|in:monthly,quarterly,annual
pilot_start nullable|date ; pilot_end nullable|date|after:pilot_start(if filled) ; valid_until nullable|date ; review_after_days nullable|integer|min:60|max:90
content, commitment, ai nullable|array ; concession_reason nullable|string|max:1000 ; auto nullable|array ; auto.* in:CalculatorDefaults::AUTO
subscription.support_hours_per_month nullable|array ; .*.role required|string ; .*.hours required|regex:/^\d{1,6}(\.\d{1,2})?$/
subscription.drivers nullable|array ; subscription.drivers.* nullable|regex:/^\d{1,12}(\.\d{1,4})?$/ ; subscription.platform_driver_totals.* same
cost_components.* nullable|regex:/^\d{1,12}(\.\d{1,6})?$/ ; ai.reference_costs_micros nullable|array ; ai.reference_costs_micros.* nullable|integer|min:1|max:100000000
ai.scenarios nullable|array ; ai.scenarios.* nullable|array ; ai.scenarios.*.* nullable|regex:/^\d{1,12}(\.\d{1,4})?$/
```
- JSON floats are converted to exact strings (`:209-213`).
- **Response:** 200 "Calculated (nothing saved)." When `auto` is sent, `data.input` is added.
- **Output `data`** (`M/Pricing/PricingCalculator.php:130-169`):
  - `currency`; `policy{id,version,status,missing}`; `rate_card_version`
  - `factors{prepaid,prepaid_markup_pct,prepaid_margin_pct,payg,payg_markup_pct,payg_margin_pct}`
  - `unit_economics` (null unless `cost_components` is sent)
  - `credits{credit_value,payg_price_per_credit,rate_lines[]}`
  - `implementation{hours,unknown_roles,cost,contingency_pct,target_margin_pct,recommended_minor,proposed_minor,proposed_margin_pct}`
  - `subscription{platform_cost,platform_items,support_cost,support_unknown_roles,included_credits,included_credits_ai_cost,contingency_pct,cost_base,cost_base_minor,min_gross_margin_pct,min_subscription_minor,recommended_floor_minor,proposed_minor,pilot_minor,proposed_margin_pct,pilot_margin_pct}`
  - `bundles[{name,credits,factor,price_minor,price,price_per_credit,margin_pct,validity_days}]`
  - `scenarios{normal|high|exceptional:{...}}`
  - `invoices{first_minor,first_with_one_bundle_minor,first_with_equivalent_payg_minor}`
  - `control{mode,monthly_cap_minor,default}`
  - `violations[]`
- **Formulas** (`PricingCalculator.php:72-128`):
  - impl recommended = ceil_to_increment(hours cost × (1+contingency) / (1 − impl margin));
  - included AI cost = credits × credit_value / prepaid;
  - subscription floor = max(ceil(cost_base / (1 − min margin)), min_subscription);
  - bundle price = credits × credit_value × factor / prepaid;
  - PAYG per credit = credit_value × payg / prepaid;
  - the first invoice uses the pilot price for months that start on or before the discount expiry (`:175-191`).
- `POST /calculator/save-to-proposal` is an alias of `POST /proposals` (`R:94`).

### 4.4 Violation catalogue (`M/Pricing/ViolationChecker.php:32-147`)

Messages are verbatim in the file.
- **block:**
  - `policy_values_missing` (field `policy`; also when the policy is not active)
  - `control_not_selected` (no `control_mode`)
  - `unlimited_payg` (`capped_payg` without `monthly_cap_minor`)
  - `auto_recharge_unavailable`
  - `volume_factor_out_of_range` (bundle factor below volume_min). This becomes **needs_approval** if a concession for that code carries `strategic_reason`.
  - `volume_pricing_without_commitment` (any bundle below the prepaid factor with no `commitment`)
  - `subscription_missing`, `implementation_fee_missing`
  - `pilot_discount_without_expiry`
  - `lifetime_discount` (12 months or more, or reaching contract_end)
  - `custom_dev_bundled_in_subscription`
  - `concession_without_reason`, `concession_not_time_limited`
- **needs_approval:** `prepaid_factor_below_standard`, `payg_factor_below_standard`, `volume_pricing`, `subscription_below_minimum` (proposed or pilot below min), `margin_below_floor`, `implementation_below_recommendation`, `pilot_discount_over_max_months`, `pilot_discount` (any pilot price below normal).
- **warn:** `staff_rate_missing` (unknown roles), `line_without_price`.
- **Coverage:** each item has `concession_type` (`CONCESSION_TYPES` at lines 20-30) and, for needs_approval items, `covered`. A concession covers an item when it has the matching `violation_code`, a non-empty `reason` and an `expires_at` (`:166-171`).
- **Single-admin mode:** uncovered needs_approval items get an **automatic concession** with reason `concession_reason` or "Agreed by the admin who prepared this proposal.", expiring at `subscription.discount_expiry_date` or now + 6 months (`ProposalService.php:241-259`). Blocks always stay blocks.

### 4.5 Proposals (`ProposalAdminController` + `M/Pricing/ProposalService.php`)

**Statuses** (`config/commercial.php:125-126`): `draft, pending_approval, approved, sent, accepted, declined, expired, superseded, changes_requested, rejected`. Editable statuses: `draft, changes_requested, rejected` (`M/Models/Proposal.php:12`). After approval only workflow fields can change; the model throws `LogicException` otherwise (`Proposal.php:28-37`).

**Proposal row:** `{id, lead_id, org_name, number (PRP-YYYY-NNNN), version, status{...}, currency, valid_until, prepared_by, approved_by, sent_at, accepted_at, control_mode, created_at}` (`:218-224`).

| Method + URI | Perm | Handler | Rules | Success / errors |
|---|---|---|---|---|
| GET `/proposals` | manage | 40-46 | `status` csv, `lead_id` | 200 paginated rows |
| POST `/proposals` | manage | 64-70 | `lead_id` required\|integer\|exists:commercial_leads,id + input() | **201** "Proposal draft saved." row + `violations`. Status `draft`; lead → `proposal_draft`. **Saving never blocks.** |
| GET `/proposals/{id}` | manage | 48-62 | | 200 row + `internal{calculator_snapshot, margin_snapshot, violations, bundle_options, concessions, approvals}`, `lines, content, credit_terms, customer_preview (sections), contact, contract{id,status}, share_url, versions[]` |
| PATCH `/proposals/{id}` | manage | 72-81 | input() | 200 "Proposal updated.", or "A new version was created; the approved one is superseded." (approved/sent/expired → new version vN+1, old one `superseded`). 409 `proposal_accepted`; 409 `proposal_superseded`; 409 `proposal_pending_approval` (four-eyes only; single-admin takes it back automatically) (`ProposalService.php:58-93`). |
| POST `/proposals/{id}/submit-for-approval` | manage | 83-86 | | 200 "Submitted for approval." (status `pending_approval`, Approval row, lead → `pending_approval`, internal `commercial.proposal_pending_approval` in four-eyes mode). 409 `proposal_not_editable`; 422 `proposal_blocked` with violations (policy_values_missing excluded here); 422 `concession_required` with the uncovered items (`:95-118`). |
| POST `/proposals/{id}/approve` | approve | 88-91 | `comment` optional | 200 "Proposal approved." 409 `proposal_not_pending`; **403 `four_eyes`** (four-eyes and preparer = approver); 422 `policy_values_missing` / `proposal_blocked` / `concession_required`. Concessions → `approved`; Approval decided; audit `proposal.approved` (`:120-141`). |
| POST `/proposals/{id}/approve-and-send` | approve | 94-100 | `email` nullable\|email | 200 "Proposal sent to the customer." + `share_url`. Four-eyes mode → **403 `four_eyes`**. Otherwise submit → approve → send in one transaction (`:158-168`). |
| POST `/proposals/{id}/reject` and `/request-changes` | approve | 102-114 | `comment` required\|string\|max:2000 | 200 "Proposal rejected." / "Changes requested." Same 409 and 403 cases (`:143-155`). |
| POST `/proposals/{id}/send` | manage | 116-121 | `email` nullable\|email | 200 "Proposal sent." + `share_url`. Not approved or sent → **409 `proposal_not_approved`**. Sets a 48-character `share_token`, `sent_at`, and an FX snapshot on the first send; lead → `proposal_sent`; after commit: PDF stored (errors swallowed) + customer email `commercial.proposal_ready` to `email` or lead `contact_email` (`:170-198`). |
| POST `/proposals/{id}/accept` (staff records it) | manage | 123-129 | `name` required\|string\|max:120, `title` nullable\|string\|max:120, `email` nullable\|email, `first_payment` nullable\|in:trial,pay_now | 200 "Acceptance recorded." `method` = `staff_recorded`. |
| GET `/proposals/{id}/pdf` | manage | 131-137 | | 200 "Proposal PDF." `{url}` (signed, valid 10 minutes) |
| GET `/proposals/{id}/preview` | manage | 139-142 | | 200 "Customer view." (same payload as the public view) |
| GET `/approvals?all=1` | manage | 144-149 | | 200 paginated |
| POST `/approvals/{approval}/decide` | approve | 151-162 | `decision` required\|in:approved,rejected, `comment` nullable\|string\|max:2000 | Subject is a proposal → 422 `use_proposal_endpoint`. |
| GET `/concessions?status&type` | manage | 164-170 | | 200 paginated |

**Customer sections** (`M/Pricing/ProposalBuilder.php:75-143`). There are always seven, in this order: `pilot_scope, implementation, subscription, included_ai_allowance, additional_ai_usage, controls, pilot_terms`.
- Lines are `{description, normal_price{money}, pilot_price{money}|null, pilot_price_expires_at, recurring, billing_period}`.
- **Pilot wording** ("Pilot scope", "Pilot terms", "Pilot price ends") is used **only** when the lead source is not `request_proposal` **or** the request answer `readiness` = `pilot` (`:146-151`). Otherwise the text reads "Scope", "Terms" and "Introductory price ends".
- Expiry text: `"<j M Y> (then the normal price applies; never extended automatically)"`.
- The PDF renders the same sections with the Blade view `commercial.pdf.proposal` (`M/Documents/ProposalPdf.php:11-16`). dompdf compresses the output, so assert on the rendered view HTML or on the sections JSON.

### 4.6 Public proposal (customer link)

Middleware is `api` + `commercial.enabled` + throttle. There is no authentication. Handler: `M/Http/Controllers/Public/PublicProposalController.php`.

| Method + URI | Throttle | Rules | Success / errors |
|---|---|---|---|
| GET `/api/v1/public/commercial/proposals/{token}` | 60/min | | 200 "Proposal." with the view payload. A token shorter than 32 characters, or not found among statuses sent/accepted/expired/superseded → 404 `not_found` "Proposal not found.". A superseded link opens the newest sent version. |
| POST `/api/v1/public/commercial/proposals/{token}/accept` | **10/min** | `name` required\|string\|max:120, `title` nullable\|string\|max:120, **`email` required\|email\|max:190**, **`agree` accepted**, `version` nullable\|integer, `first_payment` nullable\|in:trial,pay_now | 200 "Thank you. Your acceptance is recorded." with the view. Version mismatch → 409 `proposal_replaced` "A newer version of this proposal was sent. Please read it before accepting." Not sent or past valid_until → 409 `proposal_not_acceptable`. |
| GET `/api/v1/public/commercial/files/{proposal\|invoice}/{id}` | 60/min | needs a valid URL signature | 200 `application/pdf`. Bad signature → 403. |

**View payload** (`:23-38`): `{number, version, status{...} (superseded → {value:'superseded',label:'Being updated',color:'neutral'}), organization_name, currency, valid_until, can_accept, accepted_at, accepted_by, first_payment, start_options{trial:{days:7,share_pct:25,credits},pay_now:{credits}}, sections[7], pdf_url, fx{base,quote,rate,as_of}}`.

**Accept side effects** (`ProposalService.php:201-221`):
- `status=accepted`, `accepted_at`.
- `acceptance_meta = {name, title, email, ip, user_agent, at, method:'link', recorded_by_admin_id:null, first_payment:'trial'|'pay_now'}`.
- Lead → `accepted`.
- `CustomerAccount::inviteOnAcceptance`: an unclaimed account is emailed `commercial.account_ready` "Open your Tujitume account".
- **The contract is created automatically** (`ContractService::prepare`), so the lead → `contracted`.
- Internal email `commercial.proposal_accepted`, subject "Proposal accepted: <number>".

### 4.7 Contracts (`commercial.staff:manage`; `M/Http/Controllers/Admin/ContractAdminController.php` + `M/Pricing/ContractService.php`)

- **Statuses:** `pending, active, suspended, ended` (`renewed` exists only in the colour map).
- **Controls offered:** `AVAILABLE_CONTROLS = ['hard_stop','admin_approval','capped_payg']` (`ContractService.php:32`). `auto_recharge` is always refused.
- **Contract row** (`:156-163`): `{id, organization_id, organization_name, proposal_id, status{...}, plan_code:'custom', start_date, end_date, control_mode, subscription_minor, pilot_subscription_minor, discount_expiry_date, review_due_at, rate_card_version, policy_version}`.

| Method + URI | Handler | Rules (verbatim) | Success / errors |
|---|---|---|---|
| GET `/contracts?status=` | 29-36 | | 200 paginated row + `customer_name` |
| GET `/contracts/{id}` | 38-53 | | 200 row + `detail`(toArray), `checklist[]`, `balance`, `usage` (active only), `pilot_review`, `customer`, `customer_name`, `first_invoice_minor` (pending only) |
| POST `/contracts` | 55-66 | `proposal_id` required\|integer\|exists:commercial_proposals,id · `organization_id` nullable\|integer\|exists:organizations,id · `start_date` nullable\|date · `end_date` nullable\|date\|after:start_date · `billing_contact_user_id` nullable\|integer\|exists:users,id · `billing_email` nullable\|email | 201 "Contract created. Complete the launch checklist." + `checklist`. **409 `contract_exists`** (normal after a link acceptance, `ProposalFlowTest.php:110`); 409 `proposal_not_accepted`. |
| PATCH `/contracts/{id}` | 68-81 | `billing_contact_user_id` nullable\|integer\|exists:users,id · `billing_email` nullable\|email · `start_date`, `end_date`, `review_due_at` nullable\|date · `organization_id` nullable\|integer\|exists:organizations,id · `control_mode` nullable\|in:hard_stop,admin_approval,capped_payg,auto_recharge · `monthly_cap_minor` nullable\|integer\|min:1 · `credit_terms` nullable\|array · `credit_terms.validity_days` nullable\|integer\|min:1\|max:3650 · `credit_terms.rollover` nullable\|boolean · `credit_terms.usage_period` nullable\|in:monthly,quarterly,annual | 200 "Contract updated." + checklist. **422** for `auto_recharge_unavailable`, `invalid_control`, `cap_required`, `end_before_start`, `organization_locked` (`ContractService.php:170-223`). |
| POST `/contracts/{id}/launch` | 83-95 | `end_current` sometimes\|boolean | 200, message "Launched. The first invoice was sent. The customer has 25% of their AI credits for 7 days; paying the invoice gives the rest." (trial) or "… The customer chose to pay first: their AI credits are added when it is paid." 422 `contract_not_pending`; **422 `launch_checklist_incomplete`** with `errors.violations=[{code:<checklist key>,severity:'block',message:<label>}]`. |
| POST `/contracts/{id}/{suspend\|resume\|end}` | 97-106 | | 200 "Contract <status>." 409 `invalid_transition`. Allowed: suspend active→suspended; resume suspended→active (resumes paused AI); end active/suspended/pending→ended (then a final PAYG `usage` invoice) (`:225-244`). |
| GET `/contracts/{id}/pilot-review` | 108-111 | | 200 "Pilot review report." `RenewalAdvisor::report` (§7) |
| POST `/contracts/{id}/pilot-review/complete` | 113-122 | `outcome_notes` required\|string\|max:10000 | 200 "Pilot review completed." |
| POST `/contracts/{id}/renewal-draft` | 124-129 | | **201**, message "The renewal is filled in from how it went. Check the price and send it." (single-admin) or "Renewal draft created (suggestions only; edit and submit for approval)." `data={proposal_id, suggestions:[{code,message,value?}]}` |
| GET `/contracts/{id}/ledger` | 131-136 | | 200 paginated ledger entries |
| POST `/contracts/{id}/credits/adjust` | 138-147 | `source` required\|in:goodwill,adjustment · `credits` required regex `/^-?\d{1,12}(\.\d{1,4})?$/` · `reason` required\|string\|max:1000 · `expires_at` nullable\|date\|after:today | 201 "Credits updated." (single-admin). 422 `validation_failed` "Goodwill credits must be positive."; 422 `organization_not_linked`. |

**Launch checklist** (`ContractService.php:113-132`). Keys and labels, verbatim:
- `control_selected` — "Choose what happens when AI credits run out (pay as you go needs a monthly cap)"
- `billing_contact` — "Add the email invoices go to"
- `organization_linked` — "The customer needs an account (linked by itself once they have one)"
- `rate_card_pinned` — "Fill in and save Pricing settings (what AI credits cost)"
- `credit_terms` — "Set how long included credits stay valid". OK requires `validity_days` **and the `rollover` key present**.
- `dates_valid` — "The end date has to be after the start date"
- `no_other_active_contract` — "No other contract is running" / "Their current contract runs …"

**What the automatic contract contains** (`ContractService.php:41-81`):
- From the proposal: start date, end date, pilot end, the subscription and pilot prices, `discount_expiry_date`, the implementation fee, `control_mode`, `monthly_cap_minor` and `rate_card_id`.
- `credit_terms` = merge(`{validity_days: policy default}`, proposal credit_terms). The proposal side is `{included_credits_per_period, …input credit_terms}`.
- `organization_id` = lead.organization_id when the website intake ran. That makes `organization_linked` OK straight away.
- `billing_email` = lead contact email.
- `review_due_at` = start + `review_after_days` (60 by default).
- Bundle options are copied.

**Launch effects** (`:141-168`):
- Status `active`, `launched_at`, `next_invoice_date` = start + 1 period; PilotReview opened.
- `InvoiceBuilder::first` is issued (see 4.8).
- `allotIncluded` gives the **starter** credits (see Q5).
- Lead → `launched`.

### 4.8 Invoices and payments

Staff reads need `manage|finance` and writes need `finance`. Handler: `M/Http/Controllers/Admin/BillingAdminController.php`.

| Method + URI | Handler | Rules | Success / errors |
|---|---|---|---|
| GET `/invoices?status&organization_id&contract_id` | 25-34 | | 200 paginated `InvoiceResource::shape` (no lines) + org fields |
| GET `/invoices/{id}` | 36-42 | | 200 shape + lines + `payments[]` |
| POST `/invoices` | 44-52 | `contract_id` required\|integer\|exists · `issue` nullable\|boolean · `lines` required\|array\|min:1 · `lines.*.description` required\|string\|max:500 · `lines.*.kind` nullable\|string\|max:30 · `lines.*.quantity` nullable regex `/^\d{1,8}(\.\d{1,4})?$/` · `lines.*.unit_price_minor` required\|integer | 201 "Invoice created." |
| POST `/invoices/{id}/issue` | 54-57 | | 200 "Invoice issued." |
| POST `/invoices/{id}/void` | 59-67 | `reason` required\|string\|max:500 | 200. Paid → 409 `invoice_paid`. |
| GET `/invoices/{id}/pdf` | 69-75 | | 200 `{url}` (signed, 10 minutes) |
| GET `/payments?status` | 77-84 | | 200 paginated |
| **POST `/invoices/{id}/payments`** | 86-97 | `amount_minor` required\|integer\|min:1 · `method` required\|in:bank,manual,mpesa · `reference` nullable\|string\|max:120\|**unique:commercial_payments,reference** · `received_at` nullable\|date | **201** "Payment recorded." `{id, invoice_id, invoice_number, status{succeeded}, method{value,label}, amount, amount_kes, reference, received_at, failure_reason, created_at}`. The body does not carry the invoice status: GET the invoice. 409 `invoice_not_payable`; 422 `amount_invalid`. |
| GET/POST `/fx-rates` | 99-110 | `rate` required regex `/^\d{1,6}(\.\d{1,8})?$/` | 201 "Rate stored." |
| POST `/credits/reconcile` | Contract 149-154 | | 200 "Ledger and balances agree." / "Drift detected." `{drift}` |

**Invoices** (`M/Billing/InvoiceBuilder.php`):
- Kinds: `first, period, usage, bundle, manual`. Statuses: `draft, issued, paid, overdue, void`.
- **Issue** (`:100-125`):
  - number `INV-YYYY-NNNNNN`;
  - due date: the **first** invoice in **7** days (`starter.days`), others in 14;
  - FX snapshot;
  - email `commercial.invoice_issued` ("Invoice <number> from Tujitume") **only to account admins who have a password**. `billing_email` is never used to send.
- **First invoice** (`:170-180`): implementation fee + one-time proposal lines + subscription for the first period at `subscriptionMinorOn(month start)`. That is the pilot price for any month starting on or before `discount_expiry_date` (`M/Models/Contract.php:35-42`).
- **Payment applied** (`M/Billing/PaymentRecorder.php:26-95`):
  - the payment becomes `succeeded` and the invoice `paid` once the total is covered;
  - `commercial.payment_received` email;
  - for the first invoice: the starter allotment is expired and the rest of the period's credits are allotted;
  - for a bundle invoice: a `prepaid_bundle` allotment and a `commercial.bundle_purchased` email;
  - in every case: `PausedWork::resume(org)`.
- **M-Pesa (customer):** `POST /api/v1/commercial/org/payments/mpesa/initiate` with `{invoice_id, phone}` (`throttle:6,1`); then `GET payments/{id}/status`; the callback is `POST /api/lipr-callback/commercial` (`R:33-35`). This belongs to the LIPR slice.

### 4.9 Status enums (from `config/commercial.php:121-134` and the models)

- lead: see §3.5.
- proposal: see §4.5.
- contract: pending, active, suspended, ended, renewed (unused).
- invoice: draft, issued, paid, overdue, void.
- payment: pending, succeeded, failed. Methods: bank, manual, mpesa (stripe label only).
- continuation: open, approved, declined, expired. Types: `bundle`, `payg_continuation`.
- allotment (derived in `BillingResource.php:64-74`): active, expired, used, scheduled. Sources: included, prepaid_bundle, goodwill, adjustment, rollover.
- concession: pending, approved, rejected, expired.
- record (policy, rate card, cost rates, allocation rules): draft, pending_approval, active, retired, rejected.
- ledger `entry_type`: allot, reserve, release, consume, expire, adjust, refund.
- usage_class: system, internal_test, failure, retry, customer. Usage event `status`: success, failed, cancelled. `charge_basis`: included, prepaid, payg, none.
- gate decision: allow, pause, pending_approval. Reasons: credits_exhausted, pending_approval, monthly_cap_reached, contract_suspended, invoice_overdue (messages at `M/Credits/GateDecision.php`).
- AI review paused status: `paused_credits` (`M/Credits/PausedWork.php:17`).

---

## 5. Q4: organization billing API (customer side)

- **Group:** `R:47-74`, prefix `/api/v1/commercial/org`.
- **Middleware:** `api`, `commercial.enabled`, `auth:sanctum`, `throttle:api`, `commercial.org` (`M/Http/Middleware/EnsureOrganizationMember.php:13-24`).
- **Wrong actors:**
  - no token → **401** (Sanctum);
  - user not type 4, without an org, or with role `none` → **403** `{"success":false,"message":"Billing is available to organization members.","errors":{"code":"forbidden"}}`;
  - routes under `commercial.org:admin` when the user is not the owner or an active role 10001 (super_admin) → **403** `not_account_admin`, "Only your organization's account administrator can do this.".
- **Tenant isolation.** The organization comes only from the session user (`commercial_organization_id`).
- **"Account admin"** means the org owner or an active membership with `role_id` 10001 (`OrgAccess.php:26-40`). Editors (10002) and viewers are members but not admins.

| Method + URI | Perm | Handler | Success `data` |
|---|---|---|---|
| GET `billing/overview` | member | `M/Http/Controllers/Org/BillingController.php:33-36,114-132` | `{has_contract, can_manage, contract: BillingResource::contract\|null, metering_only (enforcement≠enforce), alerts:[{threshold,percent_used,message}], ai_paused:{paused,reason,message}, fx:{base,quote,rate,as_of}}` |
| GET `credits` | member | 38-58 | `{totals:{available,reserved,used_this_period,total_this_period,percent_used}, by_source:[allotment], payg:{accrued_this_period(money), monthly_cap(money\|null), price_per_credit(unit)}}`. No contract → **404 `no_contract`** "Your organization has no commercial contract." |
| GET `usage?from&to&program_id` | member | 60-84 | `{period{from,to}, total_credits, by_program:[{program_id,program_title,credits,actions}], by_action:[{action_type,label,units,credits}], recent:[{occurred_at,action_label,program_title,credits,charge_basis{value,label}}]}`. **Only** `usage_class=customer`, `status=success`, `credits_charged>0`. Credits only, no costs. |
| GET `ai-status` | member | 100-112 | `{paused, reason, message, alert, open_continuation_request_id, can_manage, request}` |
| PATCH `controls` | admin | 86-98 | Rules: `control_mode` required\|string\|in:hard_stop,admin_approval,capped_payg,auto_recharge; `monthly_cap_minor` nullable\|integer\|min:1\|max:100000000000. 200 "Controls updated." + overview. 404 `no_contract`; 422 `auto_recharge_unavailable` / `cap_required` / `invalid_control`. Audited as the user; resumes paused work. |
| GET `bundle-options` | member | `BundleController.php:23-31` | `[{id,name,credits,price(money),validity_days}]` (`[]` without a contract) |
| POST `bundle-options/{id}/purchase` | admin | 33-42 | **201** "Invoice issued. Pay it to add the credits." `{invoice}`. No active contract → 404 `no_contract`; unknown option → 404 `not_found`. |
| GET `continuation-requests` | member | 44-54 | `[{id,status{...},reason,requested_at,expires_at,decided_at,decision(type),approved_up_to(money\|null),invoice_id,bundle_options[],payg_price_per_credit(unit)}]` |
| POST `continuation-requests/{id}/approve` | admin | 56-78 | Rules: `type` required\|in:bundle,payg_continuation · `bundle_option_id` required_if:type,bundle\|nullable\|integer · `approved_up_to_minor` required_if:type,payg_continuation\|nullable\|integer\|min:1\|max:100000000000 · `valid_days` nullable\|integer\|min:1\|max:31. 200 "Request approved." `{request, invoice\|null}`. 409 `request_not_open`; 404 `not_found`; 422 `approved_up_to_required`. |
| POST `continuation-requests/{id}/decline` | admin | 80-92 | 200 "Request declined." 409 `request_not_open`. |
| GET `invoices?status`, `invoices/{id}`, `invoices/{id}/pdf` | member | `InvoiceController.php:19-41` | `InvoiceResource::shape` (`M/Http/Resources/Customer/InvoiceResource.php:13-33`): `{id,number,status,kind,issue_date,due_date,period_start,period_end,currency,subtotal,tax,total,amount_paid,balance_due,fx,can_pay,paid_at,lines[{kind,description,quantity,unit_price,amount}]}`. Drafts are hidden; other orgs' invoices → 404. |
| GET `payments`, `payments/{id}/status` | member | 43-48; Mpesa 46-52 | payment shape |
| GET/PUT/DELETE/POST `requests…` | §3.4 | | |

**`BillingResource::contract`** (`M/Http/Resources/Customer/BillingResource.php:19-43`): `{id, plan_code, status, start_date, end_date, pilot_end_date, review_due_at, billing_period{value,label}, subscription:{normal, pilot\|null, current, discount_expiry_date, discount_active}, control_mode:{value:'admin_approval',label:'Administrator approval'}, available_controls:['hard_stop','admin_approval','capped_payg'], monthly_cap, credit_terms:{included_credits_per_period, usage_period, rollover, validity_days}}`.

**Allotment:** `{id, source{value,label}, credits_total, credits_remaining, valid_from, expires_at, rollover, status{...}}`.

**Fields customers must never see (E-1).** This is the guard list used by the tests (`tests/Feature/Commercial/CommercialFixtures.php:109-117`). It is a case-insensitive substring check on the JSON:
`cost_micros, loaded_cost, direct_cost, "factor", factor_used, margin, markup, reference_loaded, calculator_snapshot, cost_components, unit_cost, "provider", groq, openrouter, gpt-, policy_version, violations`.
The org endpoints build their output from explicit whitelists (`BillingResource`, `InvoiceResource`) and never call `toArray()`.

---

## 6. Q5: credits and metering

**Actions and units.**
- Seeded action types are listed in §1. Only `application_review` (per_application) is billable.
- The AI pipeline calls three hooks (`CommercialServiceProvider.php:86-91`; `M/Metering/AiReviewMetering.php`):
  - `gate()` before a run: it reserves `application_review` × **1** (`:46-62`).
  - `meter()` after the run (`:65-115`):
    - **one** `application_review` event per run, with key `ai_review:{id}:{input_hash16}:{started_at}:review`;
    - plus a document event per extracted file: action `document_analysis`, or `ocr_page` when OCR was used; `units` = pages; key `doc_extract:{file_hash}:{org}`, so **once per file hash per organization**;
    - document events are recorded only when `metering=true` because they carry no reservation key.
  - `aiLog()`: other router calls; `provider_probe` → class `system`.
- **There is no `document_page` action.** `document_page` exists only as a cost-rate *unit*.

**Rate card.** `credits = units × credits_per_unit`.
- `credits_per_unit` comes from contract `credit_terms.credits_per_unit[action]` (set when the calculator input carried `ai.reference_costs_micros`), else from the contract's pinned card.
- Non-billable actions give 0 (`RateCards.php:30-37`).
- Example: with `ai_costs.application_review = "10"`, prepaid 2.00 and credit value 1.00, a review costs **20 credits**.

**Gate** (`M/Credits/CreditGate.php:41-114`). Checks run in this order:
1. Module off, or no org → allow (shadow).
2. **No active or suspended contract → allow, shadow** (Q-UNCONTRACTED, `:43-46`).
3. Enforcement `off` → allow with **no reservation** (`:47`).
4. Internal org (`commercial_org_flags.is_internal`, or org `is_trial`) → allow (`:48`).
5. Suspended contract → pause `contract_suspended` (with `warn`: allow + warning).
6. A non-bundle invoice past its due date and unpaid → pause `invoice_overdue` (with `warn`: warning).
7. Billable credits = 0 → allow.
8. **Reserve** the credits (`CreditLedger::reserve`). On success → allow `prepaid`.
9. Otherwise `exhausted()` (`:75-114`):
   - First invoice unpaid → pause `credits_exhausted` whatever the control. A trial customer gets the email "AI actions are paused until the first invoice is paid…" once.
   - Otherwise email `commercial.credits_exhausted` (once per contract and period), then by control:
     - `capped_payg`: allow at PAYG (reserved as payg) while `(payg credits this month + needed) × 1.125 ≤ cap`; else pause `monthly_cap_reached` (separate once-email).
     - `admin_approval`: an approved `payg_continuation` with headroom → allow payg. Otherwise `ContinuationService::openFor` (**one open request per contract**, valid 7 days, email `commercial.continuation_requested` "Approval needed: continue AI usage") → `pending_approval`.
     - `hard_stop` (and anything else) → pause `credits_exhausted`.
   - With `warn`, any refusal turns into allow + `warning`.

On a pause, the core runner moves the review to `paused_credits`, not failed (AI slice).

**Ledger** (`M/Credits/CreditLedger.php`). A settled run writes `reserve` → `release` → `consume`. With enforcement `off` it writes only `consume`. `UsageMeter::write` charges credits for successful billable `customer` usage **whatever the enforcement mode** (`UsageMeter.php:123-139`). Without a reservation, PAYG is not allowed and any shortfall is stored in `meta.uncharged_credits`. The balance never goes negative.

**Usage classes** (`M/Metering/UsageClassifier.php:17-25`). The first match wins:
1. `system` — the `system` flag (provider probes).
2. `internal_test` — `is_test`: the application came from the test generator (`reviewer_notes` starts with `[TEST_DATA_GENERATOR]`, or the email matches `testuser\d*@example\d*.com`), or the org is internal or a trial.
3. `failure` — status ≠ success.
4. `retry` — already delivered (a `customer` event exists for the same review id **and** input hash), or attempt > 1 with `retry_of` set.
5. `customer` — everything else.

Only `customer` is charged, through `policy.charge_policy` (seeded all false for the others). Cost is still recorded for every class.

**Starter credits** (`M/Credits/AllotmentService.php:43-73`; `config/commercial.php` `starter`):
- At launch, while the first invoice is unpaid, **25%** of the included credits are allotted, expiring at end of day + **7** days. Idempotency key `starter:c{id}`.
- If the customer chose `pay_now`: nothing until the invoice is paid.
- When the first invoice is paid: the starter allotment is expired, and an included allotment of (period credits − starter consumption) is created with key `included:c{id}:{period_key}`.
- Evidence: `CreditGateTest.php:142-195`; `ProposalFlowTest.php:117-121`.

**Periods** (`AllotmentService.php:27-40`). Periods start at the contract start and last 1, 3 or 12 months (`credit_terms.usage_period`). Included credits are allotted **every period** by the hourly `included-credits` task. Expiry = min(period end, period start + `validity_days`). With rollover, unused credits move once to the next period.

**Threshold alerts** (`M/Credits/ThresholdAlerts.php:25-59`):
- Run after every charged consume (after commit) and by the daily `thresholds` task.
- `usage()` sums `credits_total` of **every allotment overlapping the period, expired ones included**, and `remaining` of the unexpired ones only. So `used = total − remaining`.
- Each of 70, 85 and 100 fires **once per contract and period_key** (unique `commercial_alerts_sent` row). Several thresholds can fire in one check.
- Email `commercial.credit_alert`, subject "You have used <t>% of your AI credits".

**Continuation, bundle and resume:**
- Approving with `type=bundle` issues a bundle invoice. **Credits arrive only when it is paid** (staff `POST invoices/{id}/payments`).
- Approving `payg_continuation` allows PAYG up to `approved_up_to_minor` for `valid_days` (default 7, max 31) (`ContinuationService.php:66-94`).
- `PausedWork::resume(org)` (`PausedWork.php:33-46`) runs after: bundle payment, any paid invoice, continuation approval, controls change, contract resume, and the `resume-paused` task every 10 minutes.
  - It does nothing while `pauseState` says paused.
  - Otherwise each `paused_credits` review becomes `queued` and `RunApplicationAiReviewJob` is dispatched with a delay of min(600, n×2) seconds.
- **On the sync queue these jobs run inside the payment or approval request.**

**Enforcement modes:** `off` (default), `warn`, `enforce`. `pauseState` is only ever "paused" under `enforce` (`CreditGate.php:143-179`).

**Organizations without a contract (NEG-3):**
- The gate allows (shadow).
- The review event is still recorded with `contract_id` null, `credits_charged` 0, class `customer`.
- The event's `shadow` column = (enforcement == `off`). It does **not** mean "uncontracted".

---

## 7. Q6: scheduled tasks and the clock

- **Command:** `php artisan commercial:task {name} [--period=YYYY-MM]` (`M/Console/CommercialTask.php:28-70`). It prints `<name>: <json result>` and is idempotent.
- **Schedule** (`CommercialServiceProvider.php:107-126`). Every task runs with `withoutOverlapping(30)->onOneServer()`, so it needs a cache store that supports locks.

| Task | When | What it does |
|---|---|---|
| release-reservations | every 5 min | Releases open reservations past their TTL (30 min). |
| metering-retry | every 10 min | Retries `commercial_metering_failures`; `stuck` at 5 or more attempts gives the internal `commercial.metering_health` email once per day. |
| resume-paused | every 10 min | `PausedWork::resume` for orgs with an active contract. |
| expire-allotments | hourly | Expires due allotments; rolls over included credits when `rollover`. |
| included-credits | hourly | `allotIncluded` for each active contract (the next period's credits). |
| invoices | hourly | `runDue`: a period invoice for each contract whose `next_invoice_date` ≤ today (missed periods are caught up in a loop); a usage invoice for ended contracts holding uninvoiced PAYG. |
| expire-continuations | hourly | Open requests past `expires_at` → `expired`. |
| thresholds | daily 06:00 | `ThresholdAlerts::check` for active contracts. |
| **discount-reminders** | daily 07:00 | For each N in `[30,14,7]`: active contracts with a pilot price whose **`discount_expiry_date` = today + N exactly** (`whereDate` equality) → `commercial.pilot_discount_expiring` "Your pilot price ends on <date>" to account admins. Once per contract and N. Never extends anything (`:73-89`). |
| overdue | daily 01:00 | Issued invoices with `due_date` < today → `overdue`. |
| pilot-reviews | daily 07:30 | Open PilotReview due within 7 days → report + internal `commercial.pilot_review_due`, once. |
| reconcile | daily 02:30 | Ledger vs balances; drift → internal email. |
| expire-proposals | daily 00:30 | `sent` proposals past `valid_until` → `expired`. |
| fx-refresh | daily 05:00 | **HTTP call to frankfurter.** Fake it or skip it. |
| period-close | monthly, 1st 03:00 | `PeriodCloser::close(prev month)`: internal margin snapshot per org (`M/Billing/PeriodCloser.php:31-85`). |
| clean-unclaimed | daily 02:00 | Deletes accounts nobody claimed after 60 days, only when they hold nothing (no contract, program or member). |

**Clock rules for S13.6.**
- Price by date: `Contract::subscriptionMinorOn(date)` returns the pilot price while date ≤ `discount_expiry_date`, else the normal price (`Contract.php:35-42`).
- Monthly invoices price each month **by the month's start date**. So "next invoice at normal 1,500" holds only for the first period that **starts after** the expiry date.
- To get all three reminders, **run `discount-reminders` on expiry−30, expiry−14 and expiry−7 exactly**. Do not jump the clock over those days.

**Renewal draft** (`M/Pricing/RenewalAdvisor.php:69-130`, endpoint in §4.7):
- It creates a new draft proposal on the same lead (or a new lead with status `renewal`) and sets the lead to `renewal`.
- The pilot discount is **never carried over**.
- Suggestion codes: `raise_allowance`, `lower_allowance`, `support_underpriced`, `unused_feature`, `recurring_custom_work`, `pilot_discount_removed`.
- Suggestions are stored in `content.renewal_suggestions`.

**Other time-sensitive behaviour:**
- The first invoice is due in 7 days. If the harness jumps more than 7 days before paying, `invoice_overdue` pauses AI under `enforce` (`CreditGateTest.php:166-175`).
- Signed PDF URLs expire after 10 minutes.
- The FX rate goes stale after 24 h, which triggers an HTTP fetch.

---

## 8. Q7: report endpoints (staff, `commercial.staff:manage`; `M/Http/Controllers/Admin/ReportAdminController.php`; `M/Pricing/Reporting.php`)

- **Date range:** `from` and `to` (dates). The default is the **current calendar month** (`Reporting.php:173-179`), so pass them explicitly after time travel.
- **CSV:** `export=csv` returns `text/csv`. Formula-injection characters are prefixed with `'`.

| Method + URI | `data` |
|---|---|
| GET `/reports/margin?group_by=customer\|program\|action&from&to&organization_id&export=csv` (20-25) | `{group_by, from, to, rows:[{key, name, events, loaded_cost_micros, direct_cost_micros, credits_charged, credit_revenue_minor, revenue_minor, ai_margin_pct, free_tier_events, free_tier_flag}], note: FREE_TIER_NOTE}`. `revenue_minor` = invoiced totals (non-draft/void, by `issue_date`) for **customer**; credits × credit_value for program and action (`Reporting.php:31-59`). FREE_TIER_NOTE = "Actual AI cost is near zero while providers run on free tiers, so margins on actual cost look high. Prices use the reference (paid-equivalent) cost on the rate card." |
| GET `/reports/usage-classes?from&to&export=csv` | `[{usage_class, action_type, events, loaded_cost_micros, credits_charged}]` |
| GET `/reports/free-tier?from&to` | `{note, rows:[{provider, model, free_tier, events, tokens_in, tokens_out, direct_cost_micros}]}` |
| GET `/reports/credits?from&to` | `{allotted:[{source, credits, price_minor}], consumed, payg}` |
| GET `/reports/evidence?export=csv` | `[{organization, organization_id, programs, applications, applications_per_program, documents, users, reviewers, review_rounds, milestones, verification_actions, ai_cost_by_action{}, implementation_hours, support_hours, custom_work_hours, integration_tags, gross_margin_pct, feature_adoption{ai_reviews, ocr_pages, imports_ai}, staff_notes}]` |
| GET `/reports/usage-events?organization_id&usage_class&action_type` | paginated raw `UsageEvent::toArray()`. Internal: it contains costs and the provider. |
| GET `/health` | `{flags:{enabled, metering, enforcement}, open_failures, failures[], drift, last_event_at}` |
| GET `/audit?subject_type&subject_id` | paginated audit rows |
| GET `/me` (manage\|approve\|finance) | `{id, name, email, permissions[], flags:{metering, enforcement, public_tiers_enabled:false, single_admin}}` |
| GET `/contracts/{id}/pilot-review` | `{contract_id, months_elapsed, scope{contracted_included_credits_per_period, eligible_actions}, usage{credits_allotted, credits_used, avg_credits_per_month, by_action[], retries_failures_tests}, ai_economics{loaded_cost_micros, revenue_minor, margin_pct}, support{assumed_hours_per_month, actual_hours_per_month}, concessions_in_force[], pilot_discount{expiry, pilot_minor, normal_minor}}` (`RenewalAdvisor.php:37-66`) |

**Customer usage report (S13.4, "credits only"):** `GET /api/v1/commercial/org/usage` (§5). It has no cost fields and only `customer` usage.

---

## 9. Notification catalogue (subjects verbatim; `CommercialNotifier.php:106-202`)

**Customer events** (`:21-25`) go to account admins unless stated. They are skipped for users with a null password, `@trial.invalid` addresses and `testuser…@example….com` addresses:

| Event | Subject | Recipient / note |
|---|---|---|
| `request_link` | "Set your password to continue your <pilot\|proposal> request" / "Continue your …" | sent to the address string |
| `account_ready` | "Open your Tujitume account" | |
| `lead_received` | "Thank you for your interest in Tujitume" | auto-reply text |
| `proposal_ready` | "Your Tujitume proposal <number>" | to the contact address |
| `invoice_issued` | "Invoice <number> from Tujitume" | |
| `payment_received` | "Payment received for <number>" | |
| `credit_alert` | "You have used <t>% of your AI credits" | |
| `credits_exhausted` | "Your AI credits are used up" | |
| `continuation_requested` | "Approval needed: continue AI usage" | |
| `continuation_decided` | "AI usage request <approved\|declined>" | |
| `bundle_purchased` | "Credits added: <n> credits" | |
| `pilot_discount_expiring` | "Your pilot price ends on <date>" | |
| `ai_paused_deadline` | "AI review paused in <round>" | |

**Internal events** go to `COMMERCIAL_STAFF_EMAILS` + admins. In single-admin mode that is all permission holders, else `mail.tujitume.contact_email`:

| Event | Subject |
|---|---|
| `new_lead` | "New request to price: <org> (<source>)" |
| `proposal_pending_approval` | "Proposal awaiting approval: <number>" (four-eyes only) |
| `proposal_decided` | "Proposal <number> <decision>" |
| `proposal_accepted` | "Proposal accepted: <number>" |
| `pilot_review_due` | "Pilot review due: <org>" |
| `metering_health` | "Metering needs attention" |
| `reconciliation_drift` | "Credit ledger drift detected" |

---

## 10. Appendix A.2 expressed as payloads the code accepts

Run these in order, single-admin. For four-eyes, also approve the records through `approvals/{id}/decide` or `request-approval`.

1. **Settings:** `PUT /api/v1/commercial/admin/pricing-settings`:
   ```json
   {"min_subscription":"1000","min_gross_margin_pct":"50","impl_target_margin_pct":"50","contingency_pct":"10","max_pilot_discount_months":6,"default_credit_validity_days":90,"default_control":"admin_approval","implementation_hourly_cost":"35","support_hourly_cost":"30","ai_costs":{"application_review":"10"},"fx_rate":"130"}
   ```
   - This gives application_review = 10 × 2.00 / 1.00 = **20 credits**.
   - The factors (2.00, 2.25, 1.75–2.00), credit value 1.00, thresholds (70/85/100) and max pilot months (6) are already seeded.
2. **Two implementation roles.** A.2 uses 20 h developer at 35 and 10 h project manager at 30, but settings only know `implementation` and `support`. Add:
   - `POST /costing/staff-rates {"role":"developer","hourly_cost":"35","effective_from":"<≤ today>"}`
   - `POST /costing/staff-rates {"role":"project_manager","hourly_cost":"30","effective_from":"<≤ today>"}`
3. **Platform 200 per month:** `POST /costing/cost-items {"category":"hosting","name":"Platform (A.2)","monthly_amount":"200","allocation_driver":"fixed","effective_from":"<≤ today>"}`. Any other active cost item also enters every calculation.
4. **Document pages (only if S13.2's 36 credits per application is wanted):** `PATCH /costing/action-types/{document_analysis id}` (and `ocr_page`) `{"is_billable":true,"reference_loaded_cost":"1"}`.
   - That gives 2 credits per page.
   - Single-admin re-derives the active card.
   - **Do this before saving the proposal**, because the card is pinned then.
   - Also set `COMMERCIAL_METERING=true` and make the fake AI report `documents[{file_hash,page_count,method,status:'ok'}]`.
   - Use **different file bytes for each applicant**: page events are charged once per file hash per organization.
5. **Calculator** (S1.4): `POST /calculator/run`, then save (S1.5) with `POST /proposals` + `lead_id`:
   ```json
   {"currency":"USD","billing_period":"monthly","implementation_fee_minor":250000,
    "implementation":{"hours":[{"role":"developer","hours":"20"},{"role":"project_manager","hours":"10"}]},
    "subscription":{"proposed_minor":150000,"pilot_minor":120000,"discount_expiry_date":"<D+90>","pilot_start":"<start>","included_credits":"300",
                    "support_hours_per_month":[{"role":"support","hours":"5"}]},
    "bundles":[{"name":"250 credits","credits":"250","factor":"2.00","validity_days":90}],
    "control_mode":"admin_approval",
    "credit_terms":{"usage_period":"quarterly","rollover":false,"validity_days":90,"eligible_actions":["application_review"]},
    "pilot_start":"<start>","pilot_end":"<end>","review_after_days":60,
    "concessions":[{"violation_code":"pilot_discount","reason":"pilot adoption","expires_at":"<D+90>"}]}
   ```
   - **Expected output:**
     - `implementation.cost` "1000.00", `recommended_minor` **220000**;
     - `subscription.cost_base` "550.00", `recommended_floor_minor` **110000**, `included_credits_ai_cost` "150.00";
     - `credits.payg_price_per_credit` **"1.1250"**;
     - `bundles[0].price_minor` 25000, `price_per_credit` "1.0000";
     - `invoices.first_minor` **370000**;
     - violations: `pilot_discount` (needs_approval, `covered:true`).
   - **Volume bundle check:** a bundle with `"factor":"1.75"` gives `price_per_credit` "0.8750" plus `volume_pricing` (needs_approval) and `volume_pricing_without_commitment` (block) unless `commitment` is set.
   - **Always send `credit_terms.rollover`**, or launch fails the checklist with key `credit_terms`.
   - **Why quarterly.** "Usage period = contract term" does not exist. `quarterly` (or `annual`) avoids a fresh 300 credits every month.

---

## 11. MISMATCHES vs design

| Step | Expected (design) | Actual (code) | file:line |
|---|---|---|---|
| S1.1 | 201; lead `new` / `request_proposal`; no-price auto-reply; staff notified; no price | The intake is `POST /api/v1/contact/request-demo` with `request_type:"proposal"`. The 201 body is `{message, link_sent:true}`: no lead data and not the envelope. The lead is `new` / `request_proposal` ✓. The request **also opens** a type-4 user (no password), an org, a workspace and a pending super_admin membership. The only customer email is `commercial.request_link` (set password), not the auto-reply. Staff get a team notice at `mail.tujitume.contact_email`. The no-price auto-reply (`lead_received`) goes out only after the private form is submitted, and that submit moves the lead to **`scoping`**. | `app/Http/Controllers/Misc/DemoRequestController.php:28-75`; `M/Intake/RequestAccounts.php:44-121,273-296`; `M/Intake/CustomerRequests.php:101-119` |
| S1.2 | `start_pilot`, same pipeline, different copy, no prices | ✓ `request_type:"pilot"` (legacy `trial`) → `start_pilot`; the copy says "pilot request". | `RequestAccounts.php:76-86` |
| NEG-1 | 6th request in a minute → 429 | The limit is `throttle:10,1,request-demo`, so the **11th** gets 429. | `routes/api/v1/public.php:108` |
| NEG-1 | duplicate email within 24 h → flagged duplicate | There is no time window and no flag. While a same-source lead is open (new..proposal_sent), the request gets **409 `request_already_open`** (+ `status`) and the link is re-sent if the last one is over 10 minutes old. Pilot and proposal for the same email are both allowed. | `RequestAccounts.php:62-69,210-224` |
| NEG-1 | invalid email 422; honeypot dropped | ✓ 422 (Laravel validation); honeypot → 201 success text, nothing stored. Also: disposable → 422 `disposable_email`; another account type → 409 `email_in_use`; team member → 409 `not_account_admin`. | `DemoRequestController.php:30-48`; `RequestAccounts.php:51-60` |
| S1.3 | Move to discovery, create scope **v1**, status scoping | The form submit already created an auto scope v1 and set `scoping`. PATCH `status:"discovery"` is allowed (backwards too). The staff scope is **v2**, and the status goes back to `scoping`. | `M/Intake/AutoScope.php:22-30`; `M/Pricing/LeadService.php:38-68` |
| S1.4 | 2,200 / 1,100 / 1.125 / 0.875; nothing persisted; no violations | The numbers are reproducible only with extra setup: (a) staff rates for roles `developer` and `project_manager` (settings only store `implementation` and `support`); (b) platform 200 as a `fixed` cost item; (c) margins and contingency from settings. Recommendations are rounded **up** to whole dollars. A 1.75 volume bundle adds `volume_pricing` (needs_approval) and `volume_pricing_without_commitment` (block) without `commitment`. A pilot price always adds `pilot_discount` (needs_approval). | `M/Pricing/PricingCalculator.php:72-128`; `M/Policy/PricingSettings.php:61-66`; `ViolationChecker.php:60-73,100-119` |
| S1.5 | Draft; needs_approval pilot discount with concession "pilot adoption", D+90 | ✓ `pilot_discount` needs_approval. Four-eyes: the concession must be in `concessions[]` (`violation_code`, `reason`, `expires_at`), or **submit** → 422 `concession_required`. Single-admin (default): the concession is added automatically with reason "Agreed by the admin who prepared this proposal." unless `concession_reason` is sent. Saving a draft never blocks. | `M/Pricing/ProposalService.php:95-118,241-259` |
| NEG-2 | approve own proposal → 403 four-eyes | Only with `COMMERCIAL_SINGLE_ADMIN=false`. The default `true` lets the preparer approve (and `approve-and-send`). In four-eyes mode `approve-and-send` → 403 `four_eyes`. | `ProposalService.php:120-124,158-160`; `config/commercial.php:21` |
| NEG-2 | send unapproved → 422 | **409** `proposal_not_approved`, "Only an approved proposal can be sent." | `ProposalService.php:170-172`; `Responds.php:24` |
| NEG-2 | factor 1.5 → block `volume_factor_out_of_range` | ✓, plus block `volume_pricing_without_commitment` when there is no `commitment`. A concession with `strategic_reason` lowers it to needs_approval. | `ViolationChecker.php:60-73` |
| NEG-2 | no control / unlimited PAYG / discount without expiry / subscription 900 | ✓ `control_not_selected`, `unlimited_payg` (= `capped_payg` without `monthly_cap_minor`), `pilot_discount_without_expiry` (+ `pilot_discount` needs_approval), `subscription_below_minimum` + `margin_below_floor` (900 vs cost base 550 → 38.9%). They show on `calculator/run` and on save. They **block only at submit or approve** (422 `proposal_blocked`). | `ViolationChecker.php:48-51,75-88,100-119` |
| S1.6 | approval + audit; concession time-limited; immutable, edit → v2 supersedes | ✓ After approval, PATCH creates vN+1 (`draft`) and marks the old one `superseded`, which needs re-approval and re-sending. A direct model change throws `LogicException`. The old public link shows "Being updated". | `ProposalService.php:58-93,120-141`; `M/Models/Proposal.php:28-37`; `PublicProposalController.php:27,104-110` |
| S1.7 | email + link; PDF shows 1,500 / 1,200 / exact expiry; no internal data | ✓ `proposal_ready` with link `{FRONTEND_URL}/proposal/{48-char token}`; the token is also in `data.share_url` of the send response. **"Pilot" wording** appears only for `start_pilot` leads or `readiness:"pilot"`. A `request_proposal` lead otherwise reads "Introductory price ends". The PDF goes to the `s3` disk by default, and a write failure is swallowed. | `M/Pricing/ProposalBuilder.php:75-151`; `ProposalService.php:170-198` |
| S1.8 | accepted; meta name/time/IP; staff notified | ✓ The meta also has `email`, `user_agent`, `method`, `first_payment`. **The public accept requires `email` and `agree`.** The lead goes on to `contracted` because the contract is created automatically. An unclaimed account also gets `account_ready`. | `PublicProposalController.php:58-74`; `ProposalService.php:201-221` |
| S1.9 | admin creates contract → pending; checklist lists missing org link | The contract **already exists** after acceptance (`contracts.auto_create`), so `POST /contracts` → **409 `contract_exists`**. Its org is already linked through the intake account (lead.organization_id), so `organization_linked` is OK and the checklist can be all green. | `ContractService.php:41-101,113-132`; `ProposalService.php:216`; `ProposalFlowTest.php:108-110` |
| S1.10 | PO registers user + org + workspace + settings; token returned | Everything was created at S1.1. Workspace slug = slugified org name (`harvest-forward-foundation`, **not `hff`**). The PO **claims** the account: `POST /api/v1/organization-invitations/accept {token,password,password_confirmation}` → 200 "Your account is ready." **with no token**; a separate login is needed. A new registration with the same email collides. | `RequestAccounts.php:273-296`; `app/Http/Controllers/Account/UserController.php` (`acceptOrgTeamInvitation`) |
| S1.11 | launch → allotment of 300; invoice 3,700; invoice email; paid | Launch allots **75 starter credits** (25%, 7 days). The other credits arrive when the first invoice is **paid** (300 − starter usage). Invoice 3,700 ✓, but due in **7 days** (not 14). The invoice email goes **only to account admins with a password**; `billing_email` is required by the checklist ("Add the email invoices go to") but **never used to send**. | `ContractService.php:141-168`; `AllotmentService.php:43-73`; `InvoiceBuilder.php:100-125`; `CommercialNotifier.php:97-104` |
| S1.12 | billing shows 300 credits, usage 0 | The overview has no usage; it is in `GET credits`. **Likely bug:** once the first invoice is paid with nothing used, `credits.totals` = used **75.0000** of **375.0000** (20.0%). The expired starter's `credits_total` counts in the period total but not in remaining. This also shifts the alert points (85% fires one application earlier in S13.2). | `M/Credits/ThresholdAlerts.php:25-39`; `AllotmentService.php:118-126`; `M/Credits/CreditLedger.php:149-168` |
| NEG-3 | no contract: allowed + metered in shadow | ✓ The gate allows (shadow). The review event is recorded with `contract_id` null and 0 credits. The `shadow` column reflects enforcement=`off`, not "uncontracted". Document events need `COMMERCIAL_METERING=true`. | `M/Credits/CreditGate.php:43-47`; `UsageMeter.php:49-60,123-158` |
| E-1 | billing JSON has no internal fields | ✓ Whitelisted resources; guard list in §5. | `BillingResource.php`; `InvoiceResource.php`; `CommercialFixtures.php:109-117` |
| S13.2 | 288/300 (96%); 85% fires once; next app needs 36 but 12 remain → `paused_credits`; `credits_exhausted`; one continuation | The gate reserves only `application_review` × 1 (20). Pages are charged afterwards without a reservation, only if document actions were made billable, metering is on, **once per file hash per org**; a shortfall becomes `meta.uncharged_credits`. 70% and 85% can fire in the same check. Percentages use the 375 total (S1.12 bug). The pause → `paused_credits` ✓; `credits_exhausted` + `continuation_requested` emails ✓; one open continuation per contract ✓. `usage_period` monthly re-allots 300 each month. | `M/Metering/AiReviewMetering.php:46-115`; `ThresholdAlerts.php:42-59`; `M/Credits/ContinuationService.php:27-42`; `AllotmentService.php:27-73` |
| S13.3 | approve 250 bundle → invoice; staff payment → +250; resume; alerts once in total | ✓ Approve `type:"bundle"` → bundle invoice (credits come only when paid). Payment → `prepaid_bundle` +250 → `bundle_purchased` → `PausedWork::resume` (on the sync queue, inside the payment request). **Q-ALERTS:** thresholds never re-fire within the same usage period after a bundle (unique contract + period + threshold); they re-fire in each new period. | `M/Http/Controllers/Org/BundleController.php:56-78`; `M/Billing/PaymentRecorder.php:72-95`; `ThresholdAlerts.php:42-59` |
| E-6 | failure 0 credits + cost recorded; retry 0; internal_test | ✓ Classes as designed, except: (a) `retry` = **re-delivery** (a customer event exists for the same review id and the same input hash); a re-run after a failure is charged as `customer` (D-007). (b) The cost of a failed run counts only non-failed calls' tokens, and the seeded provider rates are 0 (free tier), so the cost is usually **0** unless paid `ai-cost-rates` are set for the fake provider. (c) `internal_test` needs `commercial_org_flags.is_internal` (**no API**), a trial org, or generator-made applicants. | `M/Metering/UsageClassifier.php:17-25`; `AiReviewMetering.php:65-99`; migration `000004:54-69` |
| S13.4 | margin by customer/program/action; free-tier flagged; classes split; PO sees credits only | ✓ Endpoints exist. Customer revenue = invoiced totals by `issue_date`; program/action revenue = credits × credit value. **The default range is the current month.** The PO report is `GET /org/usage` (customer class only, credits only). | `M/Pricing/Reporting.php:31-92,173-179`; `BillingController.php:60-84` |
| S13.6 | reminders 30/14/7; next invoice 1,500; no auto-extension; renewal draft suggestions | ✓ But reminders fire **only on the exact day** (expiry − N) when the daily task runs, and only to admins with a password. Each month is priced by its start date, so the first 1,500 invoice is the first period **starting after** the expiry. Renewal: `POST contracts/{id}/renewal-draft` → **201** `{proposal_id, suggestions[]}` including `pilot_discount_removed`. | `M/Console/CommercialTask.php:73-89`; `M/Models/Contract.php:35-42`; `M/Pricing/RenewalAdvisor.php:69-130` |
| S13.7 | hard_stop; capped_payg (cap reached → like hard stop); auto_recharge only if a payment store exists; enforcement off by default | ✓ Enforcement defaults to `off` (`/me` and `/health` flags). `auto_recharge` is refused everywhere: 422 `auto_recharge_unavailable` (org PATCH controls and staff PATCH contract) and a block in the calculator. capped_payg → `monthly_cap_reached`. **Credits are consumed even with enforcement off.** **One running contract per org** (launch checklist), so variants need separate orgs or `end_current:true`. The per-org enforcement override has no API. | `config/commercial.php:17`; `M/Pricing/ContractService.php:32,113-132,170-175`; `CreditGate.php:41-114`; `OrgAccess.php:52-66` |
| A.1 | admin1 and admin2 are user type 7 | Staff are rows in **`admins`** (`App\Models\Admin`) on the session guard `admin`; permissions are in `commercial_staff_permissions`. | `config/auth.php:44-47`; `M/Http/Middleware/EnsureStaffPermission.php:14-23` |
| A.2 | credit actions `application_review` + `document_page`; usage period = contract term; golden 4,000 / 4,200 / 4,225 | There is **no `document_page` action**: metering emits `document_analysis` / `ocr_page`, both non-billable by default. `usage_period` is only monthly, quarterly or annual, and included credits are re-allotted each period. `first_with_one_bundle` uses the **first bundle in the input**, so A.2's 250-credit bundle gives 3,700 + 250 = 3,950, not 4,200. The 4,000/4,200/4,225 figures match only `GoldenExampleTest` (200-credit bundle, no pilot price). | migration `000004:19-34`; `ProposalAdminController.php:196`; `PricingCalculator.php:126-128`; `tests/Feature/Commercial/GoldenExampleTest.php:65-68` |
| (S2 dependency) | — | Creating programs, publishing rounds and imports need an active plan (`subscribed` middleware → 402 `subscription_required`). An **active** commercial contract satisfies it, so S2 must run after the S1.11 launch, and suspending the contract blocks S2 again. | `app/Service/Subscription/SubscriptionAccess.php:34-48`; `routes/api/v1/programs.php:99,199,226,234` |

---

## 12. Harness risks (summary)

1. **Mail capture.** `Mail::fake()` misses commercial mail. Use the array or log transport. `CommercialNotifier::$sent` has no URLs. Get tokens from the email HTML (regex at `PublicIntakeTest.php:46-51`) or from `data.share_url`.
2. **Unclaimed users get no customer email.** A null password means no invoice, alert, continuation or reminder emails. Claim the PO account before launch.
3. **FX makes an HTTP call** whenever the newest rate is over 24 h old, unless `APP_ENV=testing`. Seed the rate and fake HTTP, and re-seed after clock jumps. The `fx-refresh` task always calls out.
4. **Storage disk** defaults to `s3` for PDFs.
5. **CSRF** applies to the staff API (web group) unless `APP_ENV=testing`. Over HTTP the runner needs a session login with an XSRF header.
6. **Reset auth guards between actors**, or audit actors and Sanctum users leak between requests.
7. **Throttles are per IP** and the in-process IP is shared:
   - request-demo 10/min
   - public accept 10/min
   - request submit 10/min
   - lead invite 10/min
   - M-Pesa initiate 6/min
   - org routes `throttle:api`
8. **Sync queue.** Resumed AI reviews run inside the staff payment or continuation-approval request.
9. **Setup order.** The rate card is pinned when the proposal is saved. Always send `credit_terms.rollover`. RoleSeeder is required. Only one running contract per org.
10. **Clock.**
    - The first invoice is due in 7 days, then `invoice_overdue` pauses AI under enforce.
    - Discount reminders need the exact days.
    - Monthly periods re-allot included credits.
    - Signed URLs last 10 minutes.
    - The default range of the margin and usage reports is the current month.
11. **`commercial:task` with the module off** prints "commercial.enabled is off: nothing to do." and exits 0. Check the output, not just the exit code.
