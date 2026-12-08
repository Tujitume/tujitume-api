# B. Program setup by the PO: S1.10, S2.1-S2.10, NEG-4..NEG-9, A.1 / A.3 / A.4

Repo: `d:\Projects\Tujitume Split\tujitume-api` (Laravel v10.50.3, Sanctum bearer tokens). Read-only discovery.
`php artisan route:list` cannot run here (CheckoutStripeController::__construct queries MySQL `settings`), so routes were read by hand.
All paths below are relative to the repo root. "file:line" ranges are the method bodies.
The code is authoritative; design values are only mapped onto it.

---------------------------------------------------------------------
## 0. Cross-cutting rules (read first)

### 0.1 Route groups
- `routes/api.php:53`: `v1` group requires `routes/api/v1/public.php` and `routes/api/v1/auth.php` (public).
- `routes/api.php:65-106`: protected group, middleware `auth:sanctum`, `extend-token`, `throttle:api`, `format.dates`.
- `routes/api/v1/programs.php:50`: `Route::prefix('/programs')->middleware(['program', 'program.response'])`. So every program URI is `/api/v1/programs/...`.
- The api middleware group (`app/Http/Kernel.php`) is `CloseOpenTransactions`, `throttle:api`, `SubstituteBindings` and `ParseMultipartFormData`. Multipart works on PATCH as well.
- LIPR callbacks live outside v1, at `/api/lipr-callback` and `/api/lipr-callback/timeout`, with middleware `lipr.callback`. See 8.6.

### 0.2 Response envelope on program routes (`program.response`)
`app/Http/Middleware/Api/StandardizeProgramMutationResponse.php:18-53` applies only to POST/PUT/PATCH/DELETE responses that are `JsonResponse`. GET responses are never wrapped.
- **Payload already has a `success` key** → returned unchanged (lines 32-34). This covers the Handler 403/404 shapes, `OrganizationPermission` denials, `ApiContract` lists and the org-wallet `deposit-status`.
- **Status >= 400** → `{"success":false,"message":<payload.message ?? payload.error ?? 'Request failed.'>,"errors":<payload.errors ?? payload.error ?? null>}`.
  - Extra keys are lost, e.g. `code`, `configuration_progress`, `status`.
  - When the controller used `{"error":"X"}`, the result is `message:"X"` and `errors:"X"` (a string).
- **Status < 400** → the keys `message` and `status` are removed.
  - `data` = `payload.data` if `data` was the only remaining key; otherwise `data` = the remaining payload (or `null` if empty).
  - Result: `{"success":true,"message":<payload.message ?? 'Request completed.'>,"data":...}`.
  - A controller key named **`status` is silently dropped**. This breaks program `deposit-status`; see 8.3.
- **ValidationException thrown inside a controller** never reaches the middleware's own `catch`. The routing pipeline renders it first, so the middleware's 'Validation failed.' branch (line 23) is effectively unreachable. Two cases:
  - Controllers that catch it themselves return `{"message":"Validation failed.","errors":{...}}` → wrapped as `{"success":false,"message":"Validation failed.","errors":{field:[...]}}`. This applies to program store, round store/update and reviewer store.
  - Uncaught `$request->validate()` (question store/update, confirmStep, privacyAck, accept, ...) → Laravel default `{"message":"<first error> (and N more errors)","errors":{...}}` → wrapped with that message.

### 0.3 Standard errors
| Case | Status | Body | Where |
|---|---|---|---|
| No / expired token | 401 | `{"message":"Unauthenticated."}`, not wrapped (auth runs before `program.response`) | `app/Exceptions/Handler.php:72-79` |
| AuthorizationException / AccessDenied | 403 | `{"success":false,"code":"forbidden","message":<msg or "You don't have access to this.">,"error":<same>}` | Handler.php:47-56 (render 36-70) |
| ModelNotFound / NotFoundHttp (route binding) | 404 | `{"success":false,"code":"not_found","message":"Resource not found."}` | Handler.php:58-67 |
| Role denial (OrganizationPermission) | 403 | `{"success":false,"code":"forbidden","message":"Your role doesn't allow this action.","error":...}`; a deactivated member gets message `Your access to this organization has been deactivated.` | `app/Service/Organization/OrganizationPermission.php` |
| `subscribed` middleware | 402 | raw `{"message":"Choose a plan for your organization to do this. Go to Subscription to pick one.","code":"subscription_required"}`; on program routes → `{"success":false,"message":"Choose a plan ...","errors":null}` (the `code` is lost) | `app/Http/Middleware/EnsureSubscribed.php` |
| Controller ownership check (`ProgramAccess::owns` false) | 403 | raw `{"error":"Unauthorized"}` → `{"success":false,"message":"Unauthorized","errors":"Unauthorized"}` | round/question/reviewer controllers |

### 0.4 Who "owns" a program (`app/Service/Program/ProgramAccess.php:37-53`)
`owns()` is true for:
- the creator (`programs.user_id`);
- or a user with `user_type_id` 4 in the same organization who is either the org owner or has role in `['super_admin','super-admin','admin','editor','viewer']` (line 30).

Internal reviewers (`internal_reviewer` role) and other orgs do not own the program.

### 0.5 Role layer (`ProgramMiddleware` → `OrganizationPermission::check($request,'programs')`)
`app/Http/Middleware/Api/ProgramMiddleware.php:20-54`

**Roles and abilities** (OrganizationPermission.php:31-38):

| Role | Abilities |
|---|---|
| owner, super_admin | `*` |
| editor | view, create, edit, review |
| viewer | view |
| internal_reviewer | view, review |
| none | nothing |

**roleOf** (89-124):
- the org owner → `owner`;
- a membership with status `revoked` or `declined` → `none`;
- **no membership row → `null`, which allows everything** (e.g. an external reviewer, type 6, with `organization_id` set but no `organization_user_roles` row);
- no `organization_id` → `null`.

**Ability per request:**
- GET → view
- DELETE → delete
- POST whose last URI segment contains create or store → create
- anything else → edit

Special route lists:
- REVIEW_ROUTES include `rounds/{round}/reviewers/accept` and `.../decline`.
- PERSONAL_ROUTES include `ai-privacy-ack`.

**KYC gate (dead code), lines 38-44:**
```php
if ($isOrgnizationUser && $role === 'super-admin'
    && $user->currentKycVerification()->value('status') !== 'verified') {
    return response()->json(['message' => 'KYC verification is required to access program functionality.','status' => 403], 403);
}
```
The seeded role is `super_admin` (underscore; `database/seeders/RoleSeeder.php:16-19`), so **this never fires**.

### 0.6 Test environment facts
- phpunit uses sqlite `:memory:`, `MAIL_MAILER=array` and `QUEUE_CONNECTION=sync`.
- **Roles and user types are not created by migrations.** Run `RoleSeeder` and `UserTypeSeeder`.
  - Roles: 10001 `super_admin`, 10002 `editor`, 10003 `viewer`, 10004 `internal_reviewer`.
  - User types: 1 business_owner, 2 investor, 3 service_provider, 4 organization, 5 capital, 6 external_reviewer, 7 admin.
- **Program industries are not created by migrations either.** Run `ProgramIndustrySeeder` (ids 1-14; `database/seeders/ProgramIndustrySeeder.php:12-27`). **There is no "Agriculture" industry.** See the mismatches.
- `app/Http/Controllers/Controller.php:33-49`: every controller constructor reads Setting `tujitume_fee` and calls `app(CurrencyConverter::class)->UsdToKes()`. That hits a real rates API unless bound; `tests/TestCase.php` binds 130 KES/USD.
- **Sanctum idle timeout:** `config/sanctum.php:58` `'idle_timeout' => (int) env('SANCTUM_IDLE_MINUTES', 60)` (check in `AppServiceProvider.php:57-66`; a value <= 0 disables it). **A flow clock jump of more than 60 minutes expires every token.** Set `SANCTUM_IDLE_MINUTES=0` or log in again after each jump.
- **E-mail:** almost all mail is view-based `Mail::send(view, data, closure)`. This includes `EmailService::send` (`app/Service/Notification/EmailService.php:~18`) and the invitation mails.
  - `Mail::fake()` **silently drops these**: MailFake line 429, `if (! $view instanceof Mailable) return;`.
  - Use the `array` transport and/or listen for `Illuminate\Mail\Events\MessageSent` (`$event->data` holds the view data, e.g. `invitationUrl`).
- **`excludeUnvalidatedArrayKeys` = true** (`vendor/.../Validation/Factory.php:74`). For an array field that has child rules, keys without a rule are dropped from `$validated`.
  - Consequence: `knockout_questions.*.id` has no rule, so it is always dropped. See E-12.
- **Validator dates use `Date::parse`**, so `after_or_equal:today` follows `Carbon::setTestNow` / `travelTo`.
- **Opening/closing moments** (migration `2026_11_26_000201_*`, `App\Support\ProgramSchedule`):
  - A date-only value means 00:00 (open) or 23:59:59 (close) in the program timezone (default `Africa/Nairobi`). Moments are stored in UTC.
  - JSON format is `Y-m-d\TH:i:sP` (`ProgramSchedule::JSON_FORMAT`).

---------------------------------------------------------------------
## 1. Accounts, registration, login (Q1, S1.10, A.1)

### E-1 POST /api/v1/register (organization, user_type_id 4) — S1.10
- **Handler:** `RegisterController@register` (`app/Http/Controllers/Auth/RegisterController.php:15-29`). The rule `user_type_id` `required|integer|in:1,2,3,4,5` means **type 6 is not accepted here**. Type 4 → `RegisterService::registerOrganization` (`app/Service/Account/RegisterService.php:265-435`).
- **Auth:** public (`routes/api/v1/auth.php:24`).
- **Format:** JSON, or multipart when `image` is sent.
- **Invite gate (runs before validation), lines 269-281:**
  - `invite_token` is looked up with `ProgramRegistrationInvite::findUsable` (64-char plain token, valid 14 days).
  - Missing or invalid → **403** `{"message":"Program provider accounts are created by invitation. Open the link in your invitation email, or request one from our website.","errors":{"invite_token":["This invitation link is invalid, has expired or has already been used."]}}`
  - Email not equal (case-insensitive) to the invite's email → **422** `{"message":"This invitation is for <email>. Sign up with that email address.","errors":{"email":["This invitation is for <email>."]}}`
  - Make an invite in the harness with `[$invite, $plain] = ProgramRegistrationInvite::issue($email, $name, $demoRequestId, $adminId)` (`app/Models/ProgramRegistrationInvite.php:28-45`; revokes older open invites). Normal issuers are `DemoRequestService::inviteEmail` / `[legacy]FullAccess` (`app/Service/DemoRequests/DemoRequestService.php:198-227`) and the admin web form `POST /admin/demo-requests/invites` (session auth, `routes/web.php:77-79`).
- **Rules (verbatim, lines 287-331):**
  ```
  first_name, last_name: required string max:255
  email: required email max:255 Rule::unique('users','email')->ignore($trialUserId)
  password: [$demoPasswordHash ? 'nullable' : 'required', 'string', Password::min(8)->mixedCase()->numbers()]
  phone: nullable string max:50
  org_name, org_display_name, org_legal_name: required string max:255
  organization_type: required in:company,ngo,foundation,government,cooperative,other
  year_established: required integer min:1800 max:date('Y')
  org_email: required email
  org_phone: required string max:50
  org_website: required url max:255
  description: required string max:2000
  program_industry_id: required integer exists:program_industries,id
  focus_sectors, operating_countries, target_regions: required array
  country: required max:10
  region, city: required max:100
  financial_year_start_month: required integer between 1 and 12
  workspace_slug: required string max:100 unique:workspaces,slug regex:/^[a-z0-9\-]+$/ Rule::notIn(WorkspaceDirectory::RESERVED_SLUGS)
  image: nullable image mimes:jpeg,png,jpg,gif,svg max:2048
  ```
  - RESERVED_SLUGS (`app/Service/Organization/WorkspaceDirectory.php:20-24`) does **not** include `hff`.
- **Creates:**
  - `users`: `user_type_id` 4, `display_name` = org_display_name
  - `organizations`: `owner_user_id`, `status` `pending_verification`
  - `workspaces`: `slug`, `subdomain` = slug, `domain_status` `pending`, `workspace_status` `pending_verification`
  - `users.organization_id` set
  - `organization_user_roles`: role `super_admin`, status `active`. If roles are not seeded → `RuntimeException('The super_admin role has not been seeded.')` → 500.
  - `user_settings`: `default_currency` USD, `default_language` en
  - the invite is marked used
- **Success:** **201** `{"message":"Organization registered successfully.","user":UserResource,"organization":{...,"workspaces":[...]},"token":"<plain sanctum token>"}`. Token key: `token`.
- **Not required here:** e-mail verification, OTP or captcha.

### E-1b Commercial pre-created PO account (S1.1 path) — alternative to E-1
`app/Modules/Commercial/Intake/RequestAccounts.php`
- **gate (44-73):**
  - captcha via `LeadService::verifyCaptcha`
  - disposable e-mail → 422
  - `email_in_use` → 409
  - `request_already_open` → 409
- **create (273-296) creates:**
  - `users`: type 4, `password` null, `invited_at`
  - `organizations`: `organization_type` `other`, status `pending_verification`
  - `workspaces`: slug = `Str::slug(org name)` made unique (line 302), e.g. `harvest-forward-foundation`, **not `hff`**
  - `organization_user_roles`: `super_admin`, status `pending`, token valid 14 days
  - `user_settings`: timezone, currency KES
- **open (92-121)** e-mails the link `organization-invitations/accept?token=..&next=/request/proposal`.
- If S1 already created `po@hff.test` this way, **E-1 is impossible for that address** (unique e-mail). Claim it instead: E-4 (accept, password only) → E-5 (login).

### E-2 POST /api/v1/register/org-team-member (editor, viewer, internal reviewer)
- **Handler:** `RegisterController@registerOrgTeamMember` (`RegisterController.php:49-61`) → `RegisterService::registerOrgRoleUser` (547-655).
- **Auth:** `auth:sanctum` (`auth.php:26`).
- **Controller rules:**
  ```
  user_type_id: required integer in:4,6
  organization_id: required integer exists:organizations,id
  role_id: required_if:user_type_id,4 integer exists:roles,id
  email: required email
  first_name, last_name: required string max:255
  ```
  The service then re-validates with `role_id: required integer exists:roles,id`, `email ... max:255` and `image: nullable image mimes:jpeg,png,jpg,gif,svg max:2048`.
- **Authorization:** the inviter must be the org owner or an **active** `super_admin` of that organization. Otherwise **403** `{"message":"Only an organization super admin can invite team members."}`.
- **E-mail conflict:** `InviteEmailCheck::conflict` → **422** `{"message":<conflict>,"errors":{"email":[<conflict>]}}`.
- **Creates:**
  - `users`: `password` null, `user_type_id` as sent (default 4), `organization_id`
  - `user_settings`: timezone = device zone
  - `organization_user_roles`: `role_id`, status `pending`, `invited_by_user_id`, `invited_at`, `invitation_token_hash` = `hash('sha256', $token)`, `invitation_expires_at` = now+7d
- **E-mail:** `Mail::send('organization_team_invitation', [... 'invitationUrl' => RecipientUrl::url('organization-invitations/accept?token='.$token, $user) ...])` with subject `You've been invited to join {$organization->name}`. The plain token exists **only in the e-mail**, so capture it from `MessageSent` data `invitationUrl`.
- **Success:** **201** `{"message":"Team member invited successfully.","email_sent":true,"user":UserResource,"invitation_expires_at":"<ISO>"}`. If the mail failed, the message is `Team member added, but the invitation email could not be sent. Check the mail settings, then resend the invite.`
- **A.1 roles:**
  - po.editor → role_id 10002
  - po.viewer → 10003
  - Reviewers A and B ("internal") → user_type_id 4 + role_id 10004 (`internal_reviewer`)

### E-3 POST /api/v1/register/external-reviewer (type 6, Reviewer C; D can be either type)
- **Handler:** `RegisterController@registerExternalReviewer` (31-42) → `RegisterService::registerExternalReviewer` (658-758).
- **Auth:** `auth:sanctum` (`auth.php:29`).
- **Rules:**
  ```
  user_type_id: required integer in:6
  organization_id: required integer exists:organizations,id
  email: required email max:255
  first_name, last_name: required string max:255
  image: nullable image mimes:jpeg,png,jpg,gif,svg max:2048
  ```
  There is no unique rule; `InviteEmailCheck::conflict` → 422 instead.
- **Authorization:** owner or active super_admin, otherwise **403** `{"message":"Only an organization super admin can invite reviewers."}`.
- **Creates:**
  - `users`: type 6, `password` null, `organization_id`, `invited_at`, `invitation_token_hash`, expiry +7 days
  - **no `organization_user_roles` row**, so roleOf is null and every program route is allowed at the role layer
- **E-mail:** `Mail::send('external_reviewer_invitation')` with subject `You've been invited to join Tujitume as a Business Coach for {org}`. It contains an **accept link only; there is no temporary password**.
- **Success:** **201** `{"message":"External reviewer invited successfully.","email_sent":...,"user":...,"invitation_expires_at":...}`.

### E-4 Invitation read / accept / resend
- **GET /api/v1/organization-invitations/{token}** (`auth.php:38`, `throttle:30,1`) → `UserController@organizationInvitation` (`app/Http/Controllers/Account/UserController.php:583-605`).
  - Success: `{"data":{"email","first_name","organization_name","expired","password_only","can_resend","next"}}`.
  - Unknown token → 404 with `code` `invitation_invalid`.
- **POST /api/v1/organization-invitations/accept** (public, `auth.php:35`) → `UserController@acceptOrgTeamInvitation` (632-724).
  - Rules:
    ```
    token: required size:64
    display_name: required (nullable for the org owner)
    image: nullable mimes:jpg,jpeg,png,webp max:2048
    phone: required max:20 (nullable for the org owner)
    password: required confirmed Password::min(8)->mixedCase()->numbers()
    ```
    Send `password_confirmation` too.
  - External reviewer: matched by `users.invitation_token_hash`.
  - Org member: the membership must be `pending` and not expired, otherwise **422** `This invitation is invalid or has expired.`. On success the membership becomes `active` and `email_verified_at` is set.
  - Success: **200** `{"message":"Your account is ready." | "Organization invitation accepted successfully.","user":...}`. **No token is returned; call E-5 next.**
- **POST /api/v1/organization-invitations/resend** (`throttle:5,10`).

### E-5 POST /api/v1/login
- **Handler:** `AuthController@login` (`app/Http/Controllers/Auth/AuthController.php:137-202`). `LoginRequest` rules: `email` required|email, `password` required.
- **Body must include a truthy `browserLoginCheck`**, otherwise **401** `{"error":"401! Unauthorized."}`.
- **Bad credentials return HTTP 200**, not 401: `{"message":"Incorrect password." | "No account found with this email." | "Your account is not set up yet. Open the invitation email and use its link to accept the invitation and choose a password.","auth":false}`.
- Deactivated member or workspace denial (optional body field `workspace`) → 200 `{"message":<reason>,"auth":false}`.
- **Success:** 200 `{"user":UserResource,"token":"<plain>","auth":true}`.
- No captcha, OTP or e-mail verification is needed. (OTP endpoints exist for other flows: `POST sendEmailOtp`, 4-digit code with subject `{code} – your Tujitume verification code`; `POST verifyEmailOtp` → `{verified:true,message,reset_token}`. AuthController 27-134.)

### E-6 Type 1 registration (applicants; for completeness)
`RegisterService::registerBusinessOwner` (29-98)
- **Rules:**
  - `first_name`, `last_name` required
  - `gender` nullable in:Male,Female,Other
  - `dob` nullable
  - `email` unique
  - same password rule as above
  - `phone` nullable max:50
- **Creates** a `user_settings` row with timezone.
- **Success:** **201** `{"message":"Registration successful.","user","token"}`.

### 1.7 KYC (Q1)
- **Program management:** the ProgramMiddleware gate is dead (0.5), so **no program route needs KYC.**
- **Only `POST /api/v1/programs/organization-wallet/setup` needs it** (`OrganizationWalletController.php:73-74, 170-173`): `RuntimeException("Verify your organization's KYC first; the organization wallet needs it.", 422)`.
- **Satisfying it in tests** (as `tests/Feature/Programs/ProgramTestCase.php:39-96` does): insert `kyc_verifications` with `{user_id, organization_id, verification_type:'organization', status:'verified', submitted_at, reviewed_at}`.
- **Applicant KYC to apply** is controlled by the program flag `require_kyc_verification_to_apply` (A.3: false). That belongs to another slice.

### 1.8 `subscribed` middleware (Q1)
- **Routes:** create-program (`programs.php:99`), round publish (`programs.php:199`) and imports.
- **`app/Service/Subscription/SubscriptionAccess.php:22-48`:** only `user_type_id` 4 needs a plan, and orgs with `is_trial` are exempt.
- **Access is active if either:**
  1. hook `commercial.contract_access` is true (`CommercialServiceProvider.php:81-85`): `config('commercial.enabled')` and a `Contract` with the user's `organization_id` and `status` `active`;
  2. or a `business_subscriptions` row has `investor_id` = `SubscriptionHolder::idFor` (the org's `owner_user_id`), `active=1` and `expire_date > now`.
- **Test fixture** (ProgramTestCase): `{plan:'gold', investor_id:<org owner id>, amount:29.99, start_date:now, expire_date:+1y, token_remaining:30, trial:0, active:1}`.
- `GET /api/v1/users/me` exposes `data.subscription_active`.

### 1.9 Org team endpoints (`routes/api/v1/account.php`)
- `GET /api/v1/organizations/team-members`
- `DELETE /api/v1/organizations/team-members/{teamMember}`
- `PATCH /api/v1/organizations/team-members/{teamMember}/status` (deactivate sets the membership to `revoked`; roleOf then returns `none`)
- `GET /api/v1/users/types`

---------------------------------------------------------------------
## 2. AI privacy acknowledgment (Q2)

### E-7 POST /api/v1/programs/ai-privacy-ack
- **Handler:** `AiReviewController@privacyAck` (`app/Http/Controllers/Program/Ai/AiReviewController.php:27-48`), route `programs.php:55`.
- **Format:** JSON `{"confirm": true}`. Rule: `confirm` required|accepted.
- **Who:** the org owner, or a role in `[super_admin, super-admin, admin, editor]`. Otherwise **403** `{"message":"Only an organization owner, admin or editor can do this."}` → wrapped `{"success":false,"message":...,"errors":null}`.
- **Provider check:** `config('ai_review.default_provider')` (groq unless `AI_REVIEW_PROVIDER` is set) must have a config entry, otherwise **422** `The AI provider is not configured.`.
- **Stores:**
  - `organizations.ai_data_ack_at` = now
  - `ai_data_ack_by` = user id
  - `ai_data_ack_provider` = provider
  - `AiAudit::record('privacy_ack', ...)`
- **Success:** 200 → `{"success":true,"message":"Acknowledgment recorded.","data":{"provider":"groq","acknowledged_at":"..."}}`.
- **Where the ack matters:**
  - **Not** at program create, round create/update, or publish. The publish check is commented out (`ApplicationRoundProgressController.php:343-345`).
  - **Only at AI run time:** `PrivacyGate::allowedProviders` (`app/Service/AiReview/PrivacyGate.php:47-53`) → `ProviderRouter::pick` (`app/Service/AiReview/ProviderRouter.php:24-55`). With no ack the result is `reason` `no_consent` and no AI review runs, unless the provider config has `allow_applicant_data` true and `trains_on_data === false` (`PrivacyGate::satisfied` 27-44; env `GROQ_ALLOW_APPLICANT_DATA` / `GROQ_TRAINS_ON_DATA`).
  - It is also reported as `privacy_gate_satisfied` in `GET /api/v1/programs/rounds/{round}/ai-reviews` (AiReviewController:79).
- **The strings `ai_privacy_ack_required`, `review_method_locked` and any `ai-config` endpoint do not exist in `app/` or `routes/`.**

---------------------------------------------------------------------
## 3. Programs (Q3, S2.1, NEG-4, S2.3, S2.10)

### E-8 POST /api/v1/programs/create-program
- **Handler:** `ProgramController@store` (`app/Http/Controllers/Program/ProgramController.php:188-338`), route `programs.php:99`.
- **Middleware:** `auth:sanctum`, `program`, `program.response`, **`subscribed`**.
  - Role layer: `create` ability (viewer → 403 forbidden).
- **Format:** JSON or multipart. Multipart is needed only for `cover_image`.
- **Rules (verbatim, 197-241):**
  ```
  program_title: required|string|max:255
  program_description: nullable|string|max:500
  program_industry_id: required|exists:program_industries,id
  organization_id: sometimes|exists:organizations,id
  total_program_amount: required|numeric|min:0
  available_amount: nullable|numeric|min:0
  funding_per_business: required|numeric|min:0
  disbursement_type: nullable|in:supplier,hybrid,beneficiary
  program_type: required|in:single_round,multi_round
  total_rounds: nullable|integer|min:1|max:10
  max_awardees: nullable|integer|min:1
  currency: nullable|string|max:3
  application_start_date: required|date|after_or_equal:today
  application_deadline: required|date|after:application_start_date   (after_or_equal when application_closes_at is sent)
  application_opens_at, application_closes_at: nullable|date
  timezone: nullable|string|max:64
  require_kyc_verification_to_apply: nullable|boolean
  use_match_score: nullable|boolean
  match_score_limit: nullable|integer|min:1|max:100
  application_round: nullable|array
    .round_name nullable|string|max:100
    .open_date/.close_date/.review_period_end/.announcement_date nullable|date
    .rubric_mode in:weighted,simple_total,pass_fail
    .scoring_criteria array
    .advancement_mode in:manual,score_threshold,fixed_quota
    .score_threshold 0..100
    .max_advancing min:1
    .tie_breaker_rule in:allow_over_cap,secondary_metric,manual
    .assignment_type in:owner_only,internal,external,both
    .assignment_method in:manual,round_robin,load_balanced
    .min_reviewers_required min:1
    .required_documents array
    .knockout_questions array
  status: nullable|in:draft,published,open,closed,under_review,awarded,cancelled,completed
  visible: nullable|boolean
  cover_image: ProgramMedia::COVER_RULES
  intro_video_url: ProgramMedia::videoRules()
  ```
  - **There is no `review_method` rule.** A `review_method` sent here is dropped (review method is per round).
  - Unknown legacy descriptive fields are silently dropped; the legacy columns were removed by `database/migrations/2026_11_04_000003_drop_legacy_program_fields.php`.
- **Checks after validation** (each returns 422 `{"success":false,"message":"Validation failed.","errors":{...}}`):
  - User has no organization → **403** `{"message":"Organization not found, Forbidden."}` → `{"success":false,"message":"Organization not found, Forbidden.","errors":null}`. **Validation runs first**, so an applicant sending an invalid payload gets 422, not 403.
  - `multi_round` with `total_rounds` < 2 (missing counts as 1) → `total_rounds`: `Total rounds must be greater than 1 for multi-round programs`. `single_round` forces `total_rounds` = 1.
  - `funding_per_business` > `total_program_amount` → `funding_per_business`: `Funding per business cannot exceed total program amount`.
  - `withMoments` (1206-1222): close not after open → `application_closes_at`: `Applications must close after they open.`.
  - Deadline before start → `application_deadline` with the Laravel default `after` message.
- **Defaults:**

  | Field | Default |
  |---|---|
  | `status` | `draft` (the client may send another value) |
  | **`visible`** | **`true`** |
  | `currency` | `KES` |
  | `use_match_score` | `true` (if false, `match_score_limit` becomes null) |
  | `available_amount` | total |
  | `max_awardees` | `(int) floor(total / max(fpb,1))` |

  - The `Program::saving` hook forces `visible=false` for trial (`is_trial`) orgs.
  - `public_id` is a ULID.
- **Side effects:**
  1. A `programs` row.
  2. **Round 1 is auto-created** (291-307):
     - `round_name` `Round 1` (or `application_round.round_name`), `round_number` 1
     - `rubric_mode` weighted, `assignment_type` owner_only, `assignment_method` manual, `min_reviewers_required` 1, `advancement_mode` manual
     - `status` draft (DB default)
     - window = the program's opens_at/closes_at unless `application_round.open_date/close_date` is sent
     - `knockout_questions` sent here are stored only as JSON; **no question rows are created**
  3. A `program_wallets` row (309-315): `total_deposited`, `total_disbursed`, `total_reserved` and `balance` all 0.00, `status` `inactive`, `currency`.
- **Success:** **HTTP 200** (not 201): `{"success":true,"message":"Program created successfully","data":{"program":{...},"firstRound":{...},"rounds":[{...}]}}`. The program id is at `data.program.id`.

### E-9 POST /api/v1/programs/programs/{program} (update)
- **Handler:** `ProgramController@update` (501-643), route `programs.php:100`.
- **Auth:** not owner → 403 `{"error":"Unauthorized"}`.
- **Rules:** the store rules as `sometimes` variants. The start date is checked against today only when it changes.
- **Errors:**
  - Start date changed after applications opened (program not draft) → 422 `application_start_date`: `The start date can no longer be changed because applications have already opened.`.
  - `syncFirstRoundWindow` (1228-1256) → 422 `application_closes_at`: `Applications must close before Round 2 opens on ...`.
- **Side effect:** changing `status` to `published` sends notification `program.published` to `$program->user`:
  - in-app title `Program Published`
  - e-mail subject `Program Successfully Published` (`ProgramNotificationService.php:1133-1138`)
- **Success:** 200 `{"success":true,"message":"Program updated successfully","data":<program>}`.
- **No review_method and no lock on the program.**

### E-10 Reads
- **GET /api/v1/programs/programs** (`index` 78-156): `data.items` plus the legacy `programs` key (ProgramContractTest).
- **GET /api/v1/programs/get_program/{id}** (`get_program` 721-780; not wrapped).
  - A non-owner viewing a program not listed for applicants → 404 `{"success":false,"message":"Program not found"}`.
  - Response keys: `data.program`, `data.application_round`, `program_data`, `application_round`.
  - Round 1 questions pass through `RoundCustomQuestion::applicantView()` (model 69-72), which hides `match_answers`, `match_points` and `knockout_fail_value` but **not `use_in_match_score`**.
  - **No `application_fields` key.**
  - Round objects still expose `scoring_criteria` (weights), the `knockout_questions` JSON (with `disqualify_if`) and `ai_review_disclosure`.
- **GET /api/v1/programs/public-programs** (`public_programs` 158-182):
  - query: `Program::listedForApplicants()` = `status IN ('published','open') AND visible=1` (`app/Models/Programs/Program.php:139-142`)
  - response: `ApiContract::listResponse` → `{"success":true,"message":"Programs fetched successfully.","data":{"items":[...],"pagination":{...}},"programs":[...]}`
  - each item has `status` as an object `{value,label,color}`, plus `accepting_applications` (bool) and `applications_closed_reason`
  - reason texts (Program.php:228-253): `Program is not open for applications.`, `Applications are not open because the first round has not been published.`, `The application deadline has passed.`, `Applications have not opened yet.`
- **GET /api/v1/programs/visibility/{program_id}** (`visibility` 782-808) **toggles** `visible` with **no authorization check**. Response 200 `{"message":"Visibility Changed."}`. It is a GET, so it is not wrapped.
- **Hourly job:** `update:program-status` (`app/Console/Commands/UpdateProgramStatus.php`) moves `published` → `open` at `application_opens_at`, and `open` → `closed` after `application_closes_at`.

---------------------------------------------------------------------
## 4. Custom fields and info fields (Q4, S2.2, NEG-5, S2.3)

**They do not exist any more.**
- `database/migrations/2026_11_25_000001_drop_program_custom_fields_tables.php` drops `program_custom_field_values` and `program_custom_fields`. Its comment: "Program "Application fields" were removed: applicant questions live in each round's configuration (Questions step)."
- `documentation/frontend/api/v1/programs/README.md:22`: "There is no program-level custom-field scoring endpoint or `custom_fields` create payload. Round 2 and later use reviewer rubric scores only."
- `custom-fields.md` (same folder) and `instructions-program-custom-field-and-match-score-logic.md` (repo root) are stale.
- **There are no info fields and no info-values endpoint.**

**Replacement: Round 1 questions with match-score settings** (`app/Service/Program/RoundMatchScore.php`).

`prepareQuestionForSave` (62-152). Each failure is 422 on the given key:
| Key | Message / rule |
|---|---|
| `options` | file_upload option `max_files:N` must be 1..10 |
| `use_in_match_score` | `The match score only applies to Round 1.` |
| `use_in_match_score` | `Turn on the match score for this program first.` (program `use_match_score` false) |
| `use_in_match_score` | `Knockout questions cannot be scored.` |
| `is_required` | `Every question used in the match score must be required.` |
| `match_points` | `Match points must be an integer between 1 and 100.` |
| `match_points` | ``Only {remaining} points left. All scored questions together can't pass 100.`` (the sum must be **<= 100, not = 100**) |

`validateMatchAnswers` (532-703), `match_answers` per type:
| Type | match_answers |
|---|---|
| short_answer, long_text, paragraph, address | `{"keywords":[...]}` or null |
| yes_no | `["yes"]` or `["no"]` |
| true_false | `["true"]` or `["false"]` |
| dropdown, multiple_choice, checkbox | `{"<option>": points}`, each 1..match_points; checkbox sums ticked options, capped at match_points |
| ranking | `{"order":[...]}` |
| rating | `{"min":1..5}` |
| number, currency, percentage, linear_scale | `{"min"?,"max"?}` |
| phone | `{"countries":["ke"]}` |
| email, url | `{"domains":[...],"company_only"?}` |
| date, time, datetime | `{"from"?,"to"?}` |
| location | `{"region":[...],"country":[...]}` |
| matrix | `{"row":"col"}` |
| file_upload, signature | null |

`score` (199-271):
- Round 1 only, and only when `use_match_score` is on.
- `score` = **plain sum of earned points** (out of 100 only if the points sum to 100).
- Unanswered scored questions are left out and the result is scaled by `allPoints/answeredPoints`.
- `round(...,1)`, capped at 100.
- Returns `match_tier` and `below_threshold` (against `programs.match_score_limit`).
- Breakdown statuses: `matched`, `partial`, `not matched`, `not answered`.
- (The frontend payload note `tujitume-frontend/backend-payload-match-score.txt` says "do not rescale, unanswered = 0"; the code rescales.)

There is **no limit of 51 fields/questions**, and keys are not generated (questions have numeric ids).

---------------------------------------------------------------------
## 5. Rounds (Q5, S2.4, S2.6, NEG-6, NEG-7)

### E-11 POST /api/v1/programs/{program}/rounds (create)
- **Handler:** `ProgramRoundController@store` (`app/Http/Controllers/Program/Rounds/ProgramRoundController.php:582-724`); `apiResource('/{program}/rounds')->shallow()->except(['show'])`, `programs.php:193`.
- **Auth:** not `owns` → 403 `{"error":"Unauthorized"}`.
- **Format:** JSON.
- **Rules (596-641) + `AiRoundSettings::rules()`:**
  ```
  round_name: required|string|max:100
  open_date: required|date
  close_date: required|date|after:open_date   (after_or_equal when closes_at is sent)
  opens_at, closes_at: nullable|date
  review_period_end: nullable|date|after:close_date
  announcement_date: nullable|date|after:close_date
  rubric_mode: nullable|in:weighted,simple_total,pass_fail
  scoring_criteria: nullable|array
  round_questions: nullable|array
    .*.question_text nullable|string|max:255
    .*.question_type required|in:<type list, see 6>
    .*.options nullable|array
    .*.file_category
    .*.is_required nullable|boolean
    .*.display_order nullable|integer|min:1
    .*.knockout_fail_value nullable|string|max:45
    .*.use_in_match_score
    .*.match_points 1..100
    .*.match_answers array
  knockout_questions: nullable|array
    .*.text required|string|max:500
    .*.disqualify_if required|string|max:100
  required_documents: nullable|array
  assignment_type: nullable|in:owner_only,internal,external          <-- 'both' NOT allowed on create
  assignment_method: nullable|in:manual,round_robin,load_balanced
  match_expertise: sometimes|boolean
  min_reviewers_required: nullable|integer|min:1
  advancement_mode: nullable|in:manual,score_threshold,fixed_quota
  score_threshold: nullable|numeric|min:0|max:100
  max_advancing: nullable|integer|min:1
  tie_breaker_rule: nullable|in:allow_over_cap,secondary_metric,manual
  ```
  AI rules (`app/Service/AiReview/AiRoundSettings.php:16-35`):
  ```
  review_method sometimes|in:manual,ai_assisted,ai_only
  confirm_ai_only sometimes|boolean
  ai_review_config nullable|array
    .dimensions nullable|array, .dimensions.* string Rule::in(ApplicationAiFinding::DIMENSIONS)
        = business_viability, program_alignment, market_opportunity, operational_readiness, traction
    .priority_keywords nullable|array|max:50, .* string|max:60
    .desired_responses nullable|array|max:50, .*.question_id required|integer, .*.expected required|string|max:500
    .instructions nullable|string|max:2000
    .document_rules nullable|array, .required_types max:20 (.* string max:60), .max_documents integer 1..20
  ```
- **Logic:**
  - **`round_number` is computed** as `count + 1`; it cannot be sent.
  - `count >= total_rounds` → 422 `round_number`: `Maximum number of rounds reached for this program`. (This is the only "duplicate round" error; the DB also has unique `(program_id, round_number)`.)
  - `assertOpensAfterPreviousRound` (533-555) → 422 `open_date`: `Round N must open after Round N-1 closes on ..., unless Round N-1 is finalized early.`
  - `withRoundMoments` (564-574) → 422 `closes_at`: `The round must close after it opens.`
  - Defaults: `rubric_mode` weighted, `assignment_type` owner_only, `assignment_method` manual, `advancement_mode` manual, `status` draft.
  - Knockouts → JSON column `knockout_questions`, plus `round_custom_questions` rows (`question_type` knockout, `is_required` true, `knockout_fail_value` = `disqualify_if`).
  - `round_questions` → rows (`is_required` defaults to **true** here).
  - **If `round_number == total_rounds`, the program `status` becomes `published` (703-706)**, even though every round is still draft. With `visible` true (the create default) the program is **listed for applicants immediately**, with reason `Applications are not open because the first round has not been published.`.
  - AI: `AiRoundSettings::apply` (41-96):
    - choosing non-manual consults hook `commercial.ai_choice` (`CreditGate::aiChoiceBlocked`, `app/Modules/Commercial/Credits/CreditGate.php:135-140`) → 422 `review_method`: `AI review needs AI credits, and none are available now. <msg> Choose Manual review, or add credits first.` when commercial is enabled, the contract is enforced and credits are short
    - `ai_only` needs `confirm_ai_only:true`, otherwise 422 `confirm_ai_only`: `Confirm that you want AI-only review (confirm_ai_only must be true).`; it forces `assignment_type` owner_only
    - **on create, `desired_responses.*.question_id` is not checked** (no round exists yet)
- **Success:** **201** `{"success":true,"message":"Round created successfully","data":<round incl. AI private fields>}`.

### E-12 PATCH /api/v1/programs/rounds/{round} (update; also PUT via apiResource)
- **Handler:** `ProgramRoundController@update` (730-874), route `programs.php:195`.
- **Auth:** 403 `{"error":"Unauthorized"}`.
- **Rules:** all `sometimes`/nullable versions of E-11, with these differences:
  - **`assignment_type` allows `both`**
  - `review_period_end` and `announcement_date` have **no `after` rule**
  - `round_questions.*.id` nullable|integer is accepted
  - `close_date` has no `after` rule (the moments check still applies)
- **Logic:**
  - `round_questions.{i}.id` from another round → 422 `round_questions.{i}.id`: `The selected question does not belong to this round.`. Rows with an id are updated; rows without one are created.
  - **`knockout_questions.*.id` is dropped by the validator (0.6).** Every PATCH that contains `knockout_questions` **creates new knockout rows** (duplicates), and the `knockout_questions.{i}.id` error is unreachable. Send knockouts once only, or manage them through the question endpoints (`question_type: knockout`).
  - Knockout `display_order` = `count(round_questions in this request) + i + 1`.
  - `AiRoundSettings::apply`:
    - review_method changed on a non-draft round → 422 **`review_method`**: `The review method cannot be changed after the round is published.`
    - `desired_responses` ids not in this round → 422 `ai_review_config.desired_responses.{i}.question_id`: `The question does not belong to this round.`
    - **`ai_review_config` itself is never locked**; it stays editable after publish
  - The status is never changed here, and there is no other lock on published rounds.
  - Calls `RoundMatchScore::recalculateRound`.
- **Success:** 200 `{"success":true,"message":"Round updated successfully","data":<round>}`.

### E-13 GET /api/v1/programs/rounds/{round} (showRound)
- **Handler:** `ProgramRoundController@showRound` (93-112), `programs.php:194`.
- Not owner and not same org → 403 `{"error":"Unauthorized"}` (GET, not wrapped).
- **Success:** 200 `{"data":{...round incl. AI private fields..., "status":{"value","label","color"}, "reviewers":[...], "configuration_progress":{...}, "readiness":{...}}}`.
- `readiness` (`app/Service/Program/RoundConfiguration.php:142-166`): `configured`, `missing:[{step,label}]`, `steps_done`, `steps_total`, `publish_state` (draft | scheduled | open | deadline_passed | closed | in_review | finalized), `can_publish`, `opens_on`, `closes_on`, `opens_at`, `closes_at`.
- `GET /api/v1/programs/{program}/rounds` (index) exists via apiResource; its shape was not checked.

### E-14 POST /api/v1/programs/rounds/{round}/configuration-steps
- **Handler:** `ProgramRoundController@confirmStep` (167-190), `programs.php:196`.
- **Body:** `{"step": "setup"|"questions"|"reviewers"|"scoring"|"notifications"}`. Rule: `required|string|in:...` (uncaught, Laravel message).
- **Readiness of the data alone** (`RoundConfiguration::progress(..., false)`, 39-71):

  | Step | Ready when |
  |---|---|
  | setup | `setupComplete` (81-94): `round_name`, `open_date`, `close_date`, AND **every `required_documents` item is an object with a non-empty `label`** (string items fail) |
  | questions | at least one non-knockout question |
  | reviewers | `assignment_type` owner_only, or `reviewers()->count() >= max(1, min_reviewers_required)` (any acceptance status) |
  | scoring | `scoringComplete` (97-113): every criterion has `name`; for weighted rubrics `sum((int) weight) === 100` |
  | notifications | always (only needs the visit) |

- **Not ready:** 422 `{"message":"This step is not complete yet.","configuration_progress":{...}}` → wrapped `{"success":false,"message":"This step is not complete yet.","errors":null}`. **`configuration_progress` is lost.**
- **Success:** 200 `{"success":true,"message":"Step confirmed.","data":{"configuration_progress":{"steps":{...},"completed_steps":[...],"active_step":n,"active_step_id":"..."}}}`. Side effect: `program_rounds.confirmed_steps` updated.
- **Publish needs all five steps confirmed.** "scoring" also counts as confirmed if "setup" was confirmed.

### E-15 DELETE /api/v1/programs/rounds/{round}
`destroy` (880-903). A round with applications → 422 `{"error":"Cannot delete round with existing applications"}`.

### 5.1 Round columns and enums
- `database/migrations/2025_04_03_090813_create_program_rounds_table.php`:
  - `assignment_type` enum [owner_only, internal, external, both]
  - **`assignment_method` enum [manual, round_robin, load_balanced], default manual, NOT nullable**
  - `status` enum [draft, published, closed, in_review, finalized]
  - unique `(program_id, round_number)`
  - comment on `scoring_criteria`: `[{name, description, weight, score_range}]`
- `2026_11_11_000001_add_ai_review_to_program_rounds.php`: `review_method` string(20) default `manual`.
- `ProgramRound` (`app/Models/Programs/Rounds/ProgramRound.php`):
  - `AI_PRIVATE_FIELDS` (44) are hidden except where `makeVisible` is called
  - appended `ai_review_disclosure` (51-58):
    - ai_assisted: "This round uses AI-assisted review. Nothing is analysed while you fill in your application. Only after you submit, an AI system helps reviewers assess your submitted answers and uploaded documents, and people make the final decisions. Your submitted content is processed by a third-party AI provider for this purpose."
    - ai_only: "This round uses AI-only review. ..."
    - manual: null
  - `questions()` (139-143) excludes knockouts; `knockoutQuestions()` (145-149)
- **Rubric scale:** `RubricCalculator` keys criteria by `name`; `score_range` (number) or `scoreRange` ("0-100") gives the maximum, default 100.

### 5.2 `required_documents` shape conflict (risk)
- **What callers expect:**

  | Caller | Expected item shape |
  |---|---|
  | Setup step (`RoundConfiguration.php:87-91`) | objects with `label` |
  | Frontend round setup (`tujitume-frontend/.../round-config/tabs/SetupTab.jsx:219`) | sends `[{label, fileType, required}]` |
  | `DeterministicChecker.php:38-47` | `required` and `label` (or `type`) |
  | `RoundDocumentController@store` (`app/Http/Controllers/Program/Rounds/RoundDocumentController.php:59-70`) | **strings**: `in_array($document_type, $round->required_documents)` → with object items every upload gets 422 `<type>: This document type is not required for this round` |
  | `ProgramApplication::hasAllDocuments` (Model 220-238) | strings: `array_diff` |

- **Frontend note** (`tujitume-frontend/backend-payload-match-score.txt:87-91`): the round setup page no longer shows these sections. File-upload and knockout **question types** replace `required_documents` and `knockout_questions`.

---------------------------------------------------------------------
## 6. Questions (Q6, S2.5)

Route `programs.php:247` `apiResource('rounds/{round}/questions')->shallow()`, plus 248-250. All return 403 `{"error":"Unauthorized"}` when not `owns`. JSON.

**Type list (verbatim; also the DB enum in `database/migrations/2026_02_27_064719_create_round_custom_questions_table.php:18-25`):**
`knockout,short_answer,long_text,long_answer,paragraph,multiple_choice,checkbox,checkboxes,dropdown,yes_no,true_false,rating,rating_scale,linear_scale,number,email,phone,phone_number,url,url_website,video_link,date,time,datetime,date_time,file_upload,address,currency,currency_money,percentage,matrix,matrix_grid,ranking,signature,budget_breakdown,knockout_yes_no,location`
- There are no `scale`, `choice` or `text` types.
- DB: `is_required` default false; `display_order` int not null (**no unique**); `options` json; `knockout_fail_value` string(45); `use_in_match_score` bool default false; `match_points` smallint; `match_answers` json; `file_category` (`2026_11_26_000102`).

### E-16 GET /api/v1/programs/rounds/{round}/questions
- Handler: `RoundQuestionController@index` (`app/Http/Controllers/Program/Rounds/RoundQuestionController.php:24-35`).
- Returns `{"data":[...]}` ordered by `display_order`. **Includes knockout rows.**

### E-17 POST /api/v1/programs/rounds/{round}/questions
- Handler: `store` (94-142).
- **Rules (uncaught validator):**
  ```
  question_text: required|string|max:500
  question_type: required|in:<list>
  options: nullable|array
  file_category
  is_required: nullable|boolean                 (default FALSE here)
  display_order: required|integer|min:1         (REQUIRED)
  knockout_fail_value: nullable|string|max:45   ("yes"|"no" for knockouts)
  use_in_match_score, match_points (1..100), match_answers
  ```
  plus the `RoundMatchScore` checks (section 4).
- **Success:** **201** `{"success":true,"message":"Question added successfully","data":<question>}`.

### E-18 PATCH /api/v1/programs/questions/{question} (also PUT)
- Handler: `update` (42-88).
- **Rules:**
  ```
  question_text: sometimes|required|max:500
  question_type: sometimes|required|in:<list>
  options, file_category, file_category.* string
  is_required nullable|boolean
  display_order sometimes|required|min:1
  knockout_fail_value max:45
  use_in_match_score, match_points, match_answers
  ```
- **Success:** 200 `{"success":true,"message":"Question updated successfully","data":<question>}`.
- The question is bound directly (no round in the URI), so "question of another round" cannot happen here.

### E-19 DELETE /api/v1/programs/questions/{question}
`destroy` (148-161) → 200 `{"success":true,"message":"Question deleted successfully","data":null}`.

### E-20 DELETE /api/v1/programs/rounds/{round}/questions
`destroyMany` (168-189). Body `{"ids":[...]}` with rules `required|array|min:1|max:200` of integers → 200 `{"success":true,"message":"Questions deleted successfully","data":{"deleted":N}}`.

### Question notes
- `GET /api/v1/programs/questions/{question}` → **500**: the resource has no `show` method.
- **No lock on published rounds:** questions can be added, edited and deleted after publish.

---------------------------------------------------------------------
## 7. Reviewers (Q7, S2.7, S2.8, NEG-8)

Routes: `programs.php:261` `apiResource('rounds/{round}/reviewers')->shallow()`, 262 and 265-267.

### E-21 POST /api/v1/programs/rounds/{round}/reviewers
- **Handler:** `RoundReviewerController@store` (`app/Http/Controllers/Program/Rounds/RoundReviewerController.php:109-168`).
- **Format:** JSON.
- **Order of checks:**
  1. Not `owns` → 403 `{"error":"Unauthorized"}`.
  2. **owner_only round** → **422** `{"error":"Only the owner reviews this round, so no Business Coaches can be assigned."}` → `{"success":false,"message":"Only the owner reviews this round, so no Business Coaches can be assigned.","errors":"Only the owner reviews ..."}`.
  3. Rules (`validateReviewerAssignment` 926-981):
     ```
     order_type: required|in:round_review
     reviewer_type: required|in:internal,external,third_party
     user_id: required|exists:users,id                  (the account must already exist: E-2 / E-3 first)
     max_apps_assigned: nullable|integer|min:1
     assigned_percentage: nullable|integer|min:1|max:100
     expertise_tags: nullable|array
     reviewer_fee: nullable|numeric|min:0
     fee_type: nullable|in:flat,per_application
     fee_currency: nullable|string|max:10
     reviewer_payment_basis: nullable|in:per_application,flat_round_fee
     minimum_apps_to_get_paid: nullable|integer|min:1
     reviewer_payment_max_applications: nullable|integer|min:1
     (input, not validated) reviewer_payment_enabled
     ```
     - `fee_type` = per_application if basis is per_application; flat if basis is flat_round_fee; else the sent `fee_type` or `flat`.
     - **Paid, flat fee and no minimum** (even for internal reviewers when `reviewer_fee` > 0 is sent) → 422 `minimum_apps_to_get_paid`: `Set the minimum number of applications the reviewer must score to qualify for the flat round fee.`. With `per_application` the minimum defaults to 1.
     - Minimum > `max_apps_assigned` → 422 `minimum_apps_to_get_paid`: `The minimum paid application count cannot exceed the reviewer assignment limit.`
  4. Eligibility (983-1025):
     - `third_party`:
       - fee must be > 0 → `reviewer_fee`: `A third-party provider is paid for their work. Set a fee greater than zero.`
       - user type 3 and `OrganizationProvider::has` → `user_id`: `Add this service provider to your list in Reviewer Management first.`
       - duplicate → `user_id`: `This provider is already assigned to this round`
     - `internal`:
       - `fee_type` forced flat
       - revoked membership → `user_id`: `This reviewer is deactivated. Activate them from Reviewer Management first.`
       - duplicate → `user_id`: `Reviewer already assigned to this round`
       - Membership in the org is NOT checked.
     - **`external`: no duplicate check.** The second insert hits the unique `(round_id,user_id)` index → **500** `{"success":false,"message":"Something went wrong.","errors":null}`.
  5. Percentage (1027-1041): **only when the round's `assignment_method` is `manual`** and `assigned_percentage` is sent. Sum > 100 → 422 `{"error":"Total assigned percentage would exceed 100%. Currently {X}% assigned."}` → wrapped with message and errors = that string.
  6. Validation failures: `{"success":false,"message":"Validation failed.","errors":{...}}`.
- **Side effects:**
  - **`round_reviewers` pivot** (attachReviewerToRound 1043-1059):
    - `reviewer_type` internal|external (third_party is stored as external)
    - `max_apps_assigned`, `assigned_percentage`, `expertise_tags` (JSON)
    - **`reviewer_fee` 0 for internal (and owner self-assignment)**, else the sent fee
    - `fee_type`
    - `fee_currency` = the sent value, else the program currency, else 'KES'
    - `acceptance_status` `pending` (self-assignment: `accepted`)
  - **`reviewer_orders`** (createReviewerOrder 1061-1085):
    - `order_type` round_review
    - `fee_amount` 0 when internal, `per_application` or self-assignment; else `reviewer_fee`
    - `fee_type`, `minimum_apps_to_get_paid`
    - `work_status` **`assigned`**, `acceptance_status` `pending`, `payment_status` **`unpaid`**
    - `deadline` = round `close_date`
    - **`currency` hard-coded `KES`**
  - **Notification** `round.scoring_assigned` to the reviewer (1087-1100), in-app plus e-mail (`ProgramNotificationService.php:688-694`):
    - title `New Applications to Review`
    - e-mail subject `Applications Assigned for Review`
    - view `programs.reviewer_assigned_email`
    - Short text (262-266): `{actor} asked you to review {round} of {program}. Open your requests to accept or decline.`
  - No account e-mail is sent here; account invitations happen in E-2/E-3.
- **`fee_currency` on SQLite:** the column is `enum('fee_currency', ['kes','usd'])->default('kes')` (`database/migrations/2026_02_27_064842_create_round_reviewers_table.php:32`). SQLite's CHECK is case-sensitive, so **'KES' / 'USD' (including the fallback 'KES') fail → 500**. Always send lowercase `kes`/`usd` in tests. MySQL accepts any case.
- **Success:** **201** `{"success":true,"message":"Business Coach assigned successfully","data":{"user_id","name","image","reviewer_type","max_apps_assigned","acceptance_status":"pending"}}`.

### E-22 GET /api/v1/programs/rounds/{round}/reviewers
`index` (31-73) → `{"data":[{user_id,name,email,image,reviewer_type,max_apps_assigned,minimum_apps_to_get_paid,reviewer_fee,fee_type,fee_currency,reviewer_payment_basis,acceptance_status,expertise_tags}]}`.

### E-23 POST /api/v1/programs/rounds/{round}/reviewers/accept (called by the reviewer)
- **Handler:** `accept` (250-348). Role layer: REVIEW_ROUTES. An external reviewer has role null, so it is allowed.
- **Errors:**
  - Not on the pivot → **404** `{"error":"You are not assigned to this round"}` → `{"success":false,"message":"You are not assigned to this round","errors":"You are not assigned to this round"}`
  - Already accepted → 422 `Already accepted`
  - Not pending → 422 `This assignment is no longer awaiting a response.`
- **Effects:**
  - pivot `acceptance_status` accepted, `accepted_at`
  - **`queue_position` = number already accepted + 1**
  - order `acceptance_status` accepted
  - assigns applications (none at setup time)
  - `refreshRoundReviewFee`
- **Notifications to the program owner:**
  - always `reviewer.accepted` (title and subject `Business Coach Accepted Assignment`, `ProgramNotificationService.php:1226-1229`)
  - plus `reviewer.accepted_insufficient_funds` when the wallet balance < fees (subject `Deposit Funds to Start Program Reviews`, 1234-1237)
- **Success:** 200 `{"success":true,"message":"Assignment accepted.","data":{"queue_position":N}}`.

### E-24 POST /api/v1/programs/rounds/{round}/reviewers/decline
- **Handler:** `decline` (352-394).
- **Errors:** 404 `Not assigned to this round`; 422 if not pending.
- **Effects:**
  - pivot `declined`, order `acceptance_status` `declined`
  - notifies the owner `reviewer.declined`: title `Business Coach Declined Assignment`, subject `Business Coach Declined Assignment — Action Required` (1392-1395)
- **Success:** 200 `{"success":true,"message":"Assignment declined.","data":null}`.

### Broken reviewer routes
- `PATCH /api/v1/programs/reviewers/{reviewer}` (`programs.php:262`) → **500**: `RoundReviewerController::update` does not exist.
- `GET /api/v1/programs/reviewers/{reviewer}` → 500 (no `show`).
- `DELETE /api/v1/programs/reviewers/{reviewer}` → `destroy(ProgramRound $round, User $user)` (170-181). The parameter names do not match `{reviewer}`, so empty models are injected → likely always 403 (not run).

---------------------------------------------------------------------
## 8. Wallets (Q8, S2.9)

### E-25 GET /api/v1/programs/{program}/wallets
- `ProgramWalletController@show` (`app/Http/Controllers/Program/ProgramWalletController.php:38-53`), `programs.php:135`.
- `authorizeProgramOwner` → 403 `code` forbidden. An unknown program → 404.
- **Success:** `{"wallet":{id,program_id,total_deposited,total_disbursed,total_reserved,balance,status,currency,lipr_wallet,...,"program":{...}}}` (GET, not wrapped).
- Table (`2026_02_17_145524_create_program_wallets_table.php`): `status` enum [inactive, active, frozen, closed] default inactive; `lipr_wallet` nullable (never set; not fillable); unique `program_id`.

### E-26 POST /api/v1/programs/wallets/{wallet}/deposit (direct STK to the program wallet)
- **Handler:** `deposit` (105-164).
- **Auth:** only the program creator; otherwise 403 `{"message":"Unauthorized."}`.
- **Rules:** `amount` required|numeric|min:10, `acc_number` required (non-digits stripped), `purpose` required. Validation error → 422 `{"message":<laravel summary>}` → `{"success":false,"message":...,"errors":null}`.
- **How the STK push is sent:**
  - `new LiprAuthService()` in the constructor (23), **not from the container**. Its `authorize()` uses the `Http` facade, so `Http::fake` works for `/partners/v1/auth/token`.
  - Then **raw cURL** `PostApiHelper` (320-337) to `config('services.lipr.base_path').'/partners/v1/payments/mobile-money/stk'` with:
    `{requestId:'stk-YmdHis-uniqid', resultUrl:LiprCallback::url('/lipr-callback'), timeoutUrl:LiprCallback::url('/lipr-callback/timeout'), wallet:$wallet->lipr_wallet (always null), narration:purpose, recipients:[{amount, account:acc_number}]}`
- **Response handling:**
  - If the decoded `success == false` → `{"message":errors}` with LIPR's `status_code`.
  - Otherwise 200 `{"success":true,"message":"Request completed.","data":<LIPR response>}`.
  - **The response must contain a top-level `success` key.** Otherwise an "Undefined array key" ErrorException → 500. `OrganizationWalletLipr` reads LIPR replies as `data[0].success`, which suggests the real reply has no top-level `success`.
  - Stubbing needs a container-bound subclass of `ProgramWalletController` that overrides `PostApiHelper`.

### E-27 POST /api/v1/programs/wallets/{wallet}/deposit-status — BROKEN
- **Handler:** `deposit_status` (167-240). Body `{"reference_id": "..."}`. **No ownership check.**
- **Paths:**

  | Payment row | Result |
  |---|---|
  | none | `{status:'pending', updated_at}` |
  | `status === "failed"` (lowercase) | `{status:'failed', updated_at, message:'Customer rejected payment or did not pay'}` |
  | `completed` | Exception code 409 → **500** |
  | any status `!== 'processed'` | Exception 'Payment not ready for crediting.' (422) → **500**. **The callback stores LIPR's `transactionStatus` as sent ('Successful'; `AccountController:484` says so), so every real success ends here.** |
  | `processed` | `total_deposited` += amount and `balance` += amount (full KES amount, no fee), then **line 211 `$wallet->staus = 'active';` (typo)** → unknown column on save → rollback → **500** |

- If it ever succeeded: notification `wallet.deposited` to `program.user` (title `Funds Deposited`, subject `Program Wallet Funded`, 1107-1113; amount shown is `amount_usd`) and 200 `{status:'processed', updated_at}`.
- **The envelope drops the `status` key** (0.2). The client only ever sees `{"success":true,"message":"Request completed.","data":{"updated_at":...}}`; failure shows only through the message `Customer rejected payment or did not pay`.
- A failed LIPR callback stores `Failed` (capital F), which does not equal `"failed"` → 500 too.
- **Conclusion: S2.9 cannot pass through the program-wallet deposit path.**

### E-28 Working path: the organization wallet, then a transfer (DECISION-6)
`app/Http/Controllers/Program/OrganizationWalletController.php`; service `app/Service/Program/OrganizationMainWallet.php`.

**Error shape.** Errors use `RuntimeException` codes → `{"message":...}` with that status, wrapped. Throwables → 500 `Something went wrong, please try again later.`.

**Who can do what:**
- `canManage` (45-52): the org owner, or a member of the org with role owner or super_admin.
- `canView`: same `organization_id`, or the owner.
- Not part of an org → 403 `You are not part of an organization.`
- Cannot manage → 403 `Only a Super Admin can do this with the organization wallet.`

**Endpoints, in order:**
1. **GET /api/v1/programs/organization-wallet** (show 50-63) → `{"data":{organization_id,name,lipr_wallet,currency:'KES',available,set_aside,total,programs:[{wallet_id,program_id,program_title,balance,committed,free}],can_manage,can_withdraw,owner_name,kyc_verified}}`.
2. **POST /api/v1/programs/organization-wallet/setup** (66-82).
   - Already set → 200 `The organization wallet is already set up.`
   - Org KYC missing (1.7) → 422 `Verify your organization's KYC first; the organization wallet needs it.`
   - Otherwise `OrganizationWalletLipr::createAccount`, a **container-injected** "one place to stub" (`app/Service/Program/OrganizationWalletLipr.php:14-26`). It posts `/partners/v1/wallets` `{parentWalletAccount:'tujitume', walletName, walletDescription}` and needs `status 200` + `data.account`.
   - Stores `organizations.lipr_wallet`.
   - Success: 200 `{"success":true,"message":"Organization wallet set up.","data":<summary>}`.
3. **POST /api/v1/programs/organization-wallet/deposit** (85-97).
   - Body `{"amount": >=10, "phone": "254700000001"}` (`amount` required|numeric|min:10; `phone` required|string|max:20; digits kept).
   - No `lipr_wallet` → 422 `Your organization wallet is not set up yet, so program payments cannot be sent. A Super Admin can set it up under Organization wallet.`.
   - Calls `OrganizationWalletLipr::stkDeposit` (29-45): STK body `{requestId, resultUrl, timeoutUrl, wallet:<org lipr_wallet>, narration:'Organization wallet deposit', customerAccountNumber:phone, recipients:[{amount, account:phone}]}`. Success needs `data[0].success`; the reference is `data[0].reference`. A refusal → 422 `The payment provider refused: <reason>.`.
   - Success: 200 `{"success":true,"message":"Check the phone to approve the payment.","data":{"reference":"<ref>"}}`.
4. **LIPR callback** (simulated): **POST /api/lipr-callback?sig=`LiprCallback::signature('/lipr-callback')`**.
   - Signature (`app/Service/LiprMpesa/LiprCallback.php:14-37`): HMAC-SHA256 of the path after `/api`, with `services.lipr.callback_secret` or `app.key`. Checked by `VerifyLiprCallback` (14-27; disabled when `services.lipr.verify_callbacks` is false); a bad signature → 403 `{"message":"Invalid callback signature."}`.
   - Body: `{"transaction":{"reference":"<ref>","id":"TX-1","transactionStatus":"Successful","amount":<KES>},"requestId":"stk-..."}`.
   - `MpesaCallbackController@callback` (`app/Http/Controllers/Mpesa/MpesaCallbackController.php:95-129`) → `recordLiprPayment` (665-687):
     - `LiprPayment::firstOrNew(['reference_id'=>ref])`
     - **a row already `completed` is not overwritten** (duplicate callbacks are idempotent)
     - new rows get `user_id` 0 and `purpose` `transfer`
     - fills `transaction_id`, `status` (as sent), `amount`, `amount_usd` (uses `CurrencyConverter::KesToUsd`)
   - Response: 200 `{"message":"Callback received"}`.
5. **POST /api/v1/programs/organization-wallet/deposit-status** (100-123). Body `{"reference":"<ref>"}` (note: **`reference`**, not `reference_id`).
   - The status is compared case-insensitively:

     | Payment status | Response |
     |---|---|
     | no row | `{success:true,status:'pending'}` |
     | `failed` | `{success:true,status:'failed',message:'The payment was rejected or not made.'}` |
     | `completed` | `{success:true,status:'completed',data:<summary>}` (idempotent, no second credit) |
     | anything but `successful` | pending |
     | `successful` | `OrganizationMainWallet::adjust(+amount)`: **full amount, no fee rules**; payment → `completed`; TransactionRecord `deposit`/`org-wallet`; returns `{success:true,status:'completed',data:<summary>}` |

   - These responses carry `success`, so the envelope passes them through with `status` intact.
6. **POST /api/v1/programs/wallets/{wallet}/transfer** (`ProgramWalletController@transferFromMainWallet` 67-98; `programs.php:139`).
   - Body `{"amount": >=10, "purpose": nullable|string|max:255}`.
   - Not canManage → 403 `Only a Super Admin can move organization money to a program.`
   - Calls `moveToProgram` (`OrganizationMainWallet.php:112-127`):
     - Insufficient funds → 422 `Your organization wallet has KES X free, which does not cover moving KES Y to this program. Deposit to the organization wallet first.`
     - org `wallet_balance` -= amount; program wallet `balance` += amount and `total_deposited` += amount, **`status` = `active`**
   - Also writes TransactionRecord `transfer_to_program_wallet`.
   - **No `wallet.deposited` notification.**
   - Success: 200 `{"success":true,"message":"Transfer successful.","data":{"new_balance":<float>}}`.
7. **POST /api/v1/programs/wallets/{wallet}/move-back** (`OrganizationWalletController@moveBack` 157-168). Body `{amount}`. It can move only the free (uncommitted) balance; otherwise 422 `Only KES X of this program wallet is free; ...`.

**Gateway fee rules:** none on deposits (org or program); the full callback amount is credited. Fees appear only on payouts (`mpesaGC` in `committed()`, line 101).

---------------------------------------------------------------------
## 9. Publishing (Q9, NEG-9, S2.10)

### E-29 POST /api/v1/programs/rounds/{round}/publish
- **Handler:** `ApplicationRoundProgressController@publish` (`app/Http/Controllers/Program/ApplicationRoundProgressController.php:270-425`). Route `programs.php:199`, middleware **`subscribed`**.
- **Access:**
  - Not `owns` → 403 `{"message":"Unauthorized."}`
  - **`auth()->id() !== program.user_id`** → 403 `{"message":"Only the program owner can publish this round."}` (an editor or super_admin who did not create the program cannot publish)
  - `status !== 'draft'` → 422 `This round is already published.` / `This round can no longer be published because it is {status}.`
- **Optional body** `{"mode":"now"}` moves the opening to the current minute.
- **Checklist** → 422 `{"success":false,"message":"Round is not ready to be published.","errors":{<key>:"<string>"}}`. Values are **strings, not arrays**.

  | Key | Message |
  |---|---|
  | `step_setup` / `step_questions` / `step_reviewers` / `step_scoring` / `step_notifications` | `<Label> is not finished yet. Complete it before publishing.` (labels from RoundConfiguration LABELS: `Round setup (dates and rules)`, `Application questions`, `Reviewers`, `Scoring criteria`, `Notification emails`) |
  | `dates` | `Round must have open and close dates.` |
  | `open_date` | `Open date cannot be in the past. Choose today or a later date.` |
  | `close_date` | `Close date must be after open date.` or `The close time has already passed. Choose a later close date or time.` |
  | `scoring_criteria` | `Add at least one scoring criterion before publishing.` |
  | `score_threshold` | `Score threshold must be set for score threshold advancement mode.` |
  | `max_advancing` | `Max advancing must be set for fixed quota advancement mode.` |
  | `ai_enabled` | `AI review is not switched on for this platform yet. Choose manual review or ask your administrator.` (`config('ai_review.enabled')`, true by default) |
  | `ai_provider` | `The AI provider is not configured on the server. Choose manual review or ask your administrator.` (`PrivacyGate::configured`: `base_url`, `model` and `api_key` must be set; set `GROQ_API_KEY` or `AMARI_AI_API_KEY` in tests) |
  | `reviewers` | `At least one reviewer must be assigned before publishing.` (non-owner_only rounds; acceptance is not checked) |
  | `previous_round` | `Previous round must be finalized before publishing this round.` (round_number > 1) |

  - **Commented out:** `ai_privacy` (343-345) and `wallet` (insufficient balance for reviewer fees, 353-364).
- **Success:**
  - round `status` → `published`
  - **if round_number == 1:** program `visible=1`, `status='published'`, and empty program dates are filled from the round
  - if it opens now: `RoundOpenedNotifier`
  - **No `program.published` notification** (that comes only from E-9)
  - 200 `{"success":true,"message":"Round published. It is open now." | "Round published. It opens on <ProgramSchedule::describe>.","data":{"opens_now":bool,"open_date":"Y-m-d","opens_at":"Y-m-d\\TH:i:sP"}}`
- **Results:**
  - The program appears in E-10 public-programs with `accepting_applications:false` and reason `Applications have not opened yet.` until the opening.
  - `ai_review_disclosure` is on round objects (get_program `application_round`).
  - After publish, changing `review_method` → 422 `review_method` (E-12).
  - The hourly `update:program-status` job flips published → open.

---------------------------------------------------------------------
## 10. Design data mapped to the code (A.1, A.3, A.4) with working payloads

**Seeds:** RoleSeeder, UserTypeSeeder and ProgramIndustrySeeder. Agriculture is missing: use id 1 `[legacy]s`, 8 `Development Programs`, 14 `Other`, or insert an `Agriculture` row in the fixture.

**Accounts (A.1):**
- **PO:** E-1 with `invite_token`, `workspace_slug:'hff'`, `password:'Test#Pass123!'`; or E-1b claim + E-5.
- **Plan:** an active commercial `Contract` or a `business_subscriptions` row, or every create-program/publish returns 402.
- **Editor / viewer / internal reviewers A, B:** E-2 (user_type_id 4, role_id 10002 / 10003 / 10004). Then E-4 accept (token taken from the e-mail, `display_name`, `phone`, `password`, `password_confirmation`), then E-5 login.
- **Reviewer C:** E-3 (type 6), then E-4, then E-5.
- **Reviewer D:** either type.
- **Org KYC:** a `kyc_verifications` row (organization, verified) is needed **only** for the org wallet.

**Program (S2.1).** First `POST /api/v1/programs/ai-privacy-ack {"confirm":true}` (only matters at AI run time). Then:
```json
POST /api/v1/programs/create-program
{"program_title":"FLOW | Harvest Forward Fund | AI-assisted","program_industry_id":<id>,
 "total_program_amount":5000000,"funding_per_business":1000000,"currency":"KES","disbursement_type":"supplier",
 "program_type":"multi_round","total_rounds":2,"application_start_date":"<D+7>","application_deadline":"<D+37>",
 "use_match_score":true,"match_score_limit":60,"require_kyc_verification_to_apply":false,"visible":false}
```
- `max_awardees` → 5 (computed).
- Send `visible:false` explicitly, because the default is true and creating R2 publishes the program.

**R1 (already exists: `data.firstRound.id`).** PATCH it:
```json
PATCH /api/v1/programs/rounds/{r1}
{"round_name":"Public Application","open_date":"<D+7>","close_date":"<D+37>","review_period_end":"<D+60>",
 "announcement_date":"<D+66>","rubric_mode":"weighted",
 "scoring_criteria":[{"name":"Eligibility Fit","weight":40,"score_range":100},{"name":"Idea Clarity","weight":30,"score_range":100},{"name":"Impact Potential","weight":30,"score_range":100}],
 "knockout_questions":[{"text":"Is your business registered in Kenya?","disqualify_if":"no"},{"text":"Have you operated for at least 12 months?","disqualify_if":"no"}],
 "required_documents":[{"label":"Pitch deck","fileType":"pdf","required":true}],
 "assignment_type":"owner_only","advancement_mode":"manual","review_method":"manual"}
```
- Send knockouts once only (E-12 duplication).
- `assignment_method` stays `manual`; it cannot be null.

**R2:**
1. `POST /api/v1/programs/{program}/rounds` with `round_name` "Semi-Final Panel Review", D+70 / D+100 / D+130 / D+137, the five criteria (30/20/20/20/10, `score_range` 100), knockout "Can you start using funds within 60 days of an award?" / `no`, `required_documents` Pitch deck + Business plan objects, **`assignment_type:"external"`** (`both` is rejected on create), `assignment_method:"load_balanced"`, `advancement_mode:"score_threshold"`, `score_threshold:65`, `max_advancing:5`, `tie_breaker_rule:"manual"`, `review_method:"ai_assisted"`.
   - `assertOpensAfterPreviousRound` needs D+70 > R1 close (D+37): OK.
   - **This POST sets the program status to `published`.**
2. `PATCH /api/v1/programs/rounds/{r2}` with `{"assignment_type":"both"}`.
3. After the R2 questions exist, `PATCH /api/v1/programs/rounds/{r2}` with:
   `{"ai_review_config":{"dimensions":["business_viability","market_opportunity","operational_readiness","traction","program_alignment"],"priority_keywords":["smallholder","cold chain","women-led","rural"],"desired_responses":[{"question_id":<Q-R2-01 id>,"expected":"Describes a repeatable revenue model"}],"instructions":"Prefer evidence over claims."}}`

**A.3 scoring fields → R1 questions** (`POST /api/v1/programs/rounds/{r1}/questions`; all must be `is_required:true` to be scored; `display_order` is required):

| Design field | question_type | options | match_points | match_answers |
|---|---|---|---|---|
| counties (multi_select, in_set proportional, target 4) | `checkbox` | Nairobi;Kiambu;Nakuru;Kisumu;Uasin Gishu;Meru;Machakos;Other | 20 | `{"Nakuru":5,"Kiambu":5,"Meru":5,"Uasin Gishu":5}` (sum of ticked, cap 20) |
| business age 2..10 | `number` | null | 20 | `{"min":2,"max":10}` |
| registered = true | `yes_no` | null | 10 | `["yes"]` |
| registration certificate provided (optional in design) | `file_upload` | e.g. `["document","type:pdf"]` | 10 | null (must be required) |
| primary value chain in_set | `dropdown` | the 7 options | 20 | `{"Horticulture":20,"Dairy":20,"Grains and cereals":20,"Agritech":20}` |
| employees 3..50 (optional in design) | `number` | null | 10 | `{"min":3,"max":50}` (must be required) |
| serves smallholders = true (optional in design) | `yes_no` | null | 10 | `["yes"]` (must be required) |

- Sum = 100.
- Info fields (eligibility summary, funder, brief URL, impact objectives) have no equivalent. Use `program_description` (max 500) or drop them.

**A.4 types:**

| Design | Code type |
|---|---|
| paragraph | `paragraph` |
| choice | `multiple_choice` (or `dropdown`) with `options` as a string list |
| checkbox | `checkbox` |
| date | `date` |
| text (link) | `url` (or `short_answer`) |
| scale 1-5 | `rating` (stars 1..5) or `linear_scale` |

- POST question defaults `is_required` to **false**, so send it explicitly.
- `GET .../questions` also returns knockout rows.

**Reviewers (R2, after `both`):**
- A: `{"order_type":"round_review","reviewer_type":"internal","user_id":A,"max_apps_assigned":3,"expertise_tags":["agriculture","finance"]}` (no fee: internal fees are forced to 0, and sending a fee requires `minimum_apps_to_get_paid`). B: the same.
- C: `{"order_type":"round_review","reviewer_type":"external","user_id":C,"max_apps_assigned":2,"expertise_tags":["aquaculture","impact"],"reviewer_fee":100,"fee_currency":"usd","reviewer_payment_basis":"flat_round_fee","minimum_apps_to_get_paid":1}`
  - `fee_currency` lowercase for SQLite; the order still says KES.
- Accept order A → B → C gives queue positions 1, 2, 3. D declines.

**Publish R1 (S2.10):**
- Confirm all 5 steps on R1 (`setup`, `questions`, `reviewers` (owner_only), `scoring`, `notifications`), then `POST .../rounds/{r1}/publish` as the PO who created the program.
- To match "publish program", optionally `POST /api/v1/programs/programs/{id} {"status":"published"}` to fire `program.published`.

---------------------------------------------------------------------
## 11. Harness seams and risks (summary)

1. **Container bindings:**
   - `CurrencyConverter` must be bound.
   - `OrganizationWalletLipr`: bind a fake.
   - `ProgramWalletController`: bind a subclass overriding `PostApiHelper` only if E-26 is exercised.
   - `LiprAuthService::authorize` uses `Http` → `Http::fake` (on failure it returns a JsonResponse object instead of a string).
2. **Mail:** use the array transport / `MessageSent` (not `Mail::fake`). Invitation tokens live only in the e-mail.
3. **Tokens:** `SANCTUM_IDLE_MINUTES=0`, or log in again after clock jumps.
4. **AI provider:** set `GROQ_API_KEY` (or `AMARI_AI_API_KEY`) so publish passes `ai_provider`. Keep `AI_REVIEW_EXTERNAL_CALLS_DISABLED` / fake the LLM client for runs. The privacy ack is needed for runs (no_consent).
5. **Commercial gates:** `commercial.ai_choice` can block `ai_assisted` (credits); `commercial.contract_access` satisfies `subscribed`.
6. **Envelope:** it drops `code`, `status` and `configuration_progress`. 422 bodies carry `errors` as a string when the controller used `error`.
7. **Unauthorized visibility toggle:** `GET /api/v1/programs/visibility/{id}` lets anyone with a token toggle any program (ProgramController.php:782-808).
8. **Applicant exposure:** applicants can read `scoring_criteria` weights, `knockout_questions[].disqualify_if` and `use_in_match_score`.
9. **`tests/Pest.php` `assertProgramUnauthenticated()`** has its assertion commented out, so it asserts nothing.
10. **Known 500s:**
    - GET `questions/{id}`, GET/PATCH `reviewers/{id}`
    - a duplicate external reviewer
    - `fee_currency` 'KES' on SQLite
    - program `deposit-status` (all branches except none/failed-lowercase)

---------------------------------------------------------------------
## MISMATCHES vs design

| Step | Design expects | Code does | file:line |
|---|---|---|---|
| S1.10 | Register org (type 4) → user + org + workspace + settings; token returned | Needs a valid `invite_token` (403 without it). If S1 commercial intake already made the account, `/register` is impossible (unique e-mail) and the account is claimed via accept (no token) + login. Intake slug is auto `harvest-forward-foundation`, not `hff`. `user_settings.default_currency` = USD | RegisterService.php:269-281, 287-331; RequestAccounts.php:273-302; UserController.php:632-724 |
| S1.10 / login | (implicit) 401 on bad login | `browserLoginCheck` required, else 401 `{"error":"401! Unauthorized."}`; bad credentials → **200** `auth:false` | AuthController.php:139-161 |
| A.3 | Industry Agriculture | Seeded industries (1-14) have no Agriculture | database/seeders/ProgramIndustrySeeder.php:12-27 |
| S2.1 | 201; status draft; hidden; `review_method=ai_assisted` on program | **200**; draft OK; **`visible` defaults true**; `review_method` not accepted on the program (per round); Round 1 auto-created; wallet inactive OK; max_awardees 5 OK; legacy fields ignored OK | ProgramController.php:197-241, 269-307, 323-328 |
| NEG-4 | ai_assisted before privacy ack → 422 `ai_privacy_ack_required` | No such check or string anywhere; ack only gates AI runs (`no_consent`) | AiRoundSettings.php:41-96; ProviderRouter.php:31-36; ApplicationRoundProgressController.php:343-345 |
| NEG-4 | applicant creates program → 403 | 403 `Organization not found, Forbidden.` only if the payload is valid; an invalid payload gives 422 first. No-token 401 OK | ProgramController.php:245-248 |
| NEG-4 | deadline<start / fpb>total / multi_round w/o total_rounds → 422 | OK (422 `Validation failed.`; keys `application_deadline`, `funding_per_business`, `total_rounds`) | ProgramController.php:250-264 |
| S2.2 | 11 custom fields, keys immutable, weights = 100, info-values endpoint | Custom-field tables dropped; scoring = Round 1 question `match_points` (sum **<= 100**); scored questions must be **required** (3 design fields are optional); no info fields, no keys, no info-values endpoint | 2026_11_25_000001 drop migration; RoundMatchScore.php:62-152 |
| NEG-5 | in_set on number / target not subset / weight 0 / 51st field → 422 | No field types or in_set; bad `match_answers` per type → 422; `match_points` 0 → 422; **no 51 limit** | RoundMatchScore.php:62-152, 532-703 |
| S2.3 | `application_fields` without scoring/weights/targets | No `application_fields`; R1 questions via `applicantView()` hide points/answers but show `use_in_match_score`; rounds expose `scoring_criteria` weights and knockout `disqualify_if`; before R1 publish a non-owner gets 404 unless the program is already listed (see S2.4) | ProgramController.php:721-780; RoundCustomQuestion.php:69-72 |
| S2.4 | Create R1 and R2; R1 `assignment_method` null; R2 `both`; both draft | R1 already exists (PATCH it); `round_number` computed; `assignment_method` NOT nullable (default manual); `both` rejected on create (PATCH only); **creating R2 (last round) sets program `published`**, listed if `visible` | ProgramRoundController.php:630, 645-654, 703-706; create_program_rounds migration |
| NEG-6 | assignment_method on owner_only → 422; duplicate round_number → 422; weights ≠ 100 → 422 | No owner_only/method 422; "duplicate" = `round_number` `Maximum number of rounds reached for this program`; weight sum checked only at scoring step / publish (`step_scoring`) | ProgramRoundController.php:596-641, 646-650; RoundConfiguration.php:97-113 |
| S2.5 | 10 questions with types/options/order | Works, but: `display_order` required on POST; `is_required` defaults false; index includes knockouts (count > 10); no `scale`/`choice`/`text` types; no lock after publish; GET single question 500 | RoundQuestionController.php:24-35, 94-142; programs.php:247 |
| S2.5 / S2.4 | Patch rounds idempotently | PATCH with `knockout_questions` duplicates knockout rows every time (`.*.id` stripped) | ProgramRoundController.php:822-846; vendor/laravel/framework/src/Illuminate/Validation/Factory.php:74 |
| S2.6 | `ai-config` editable only while unpublished | No `ai-config` endpoint (part of round PATCH); `ai_review_config` never locked; only `review_method` locked | AiRoundSettings.php:48-53, 81-93 |
| NEG-7 | invalid dimension / other-round desired response / keyword>60 → 422 | OK on PATCH; the other-round check is **skipped on round create** | AiRoundSettings.php:16-35, 81-88 |
| S2.7 | Fee 100 USD each; internal: login-link e-mail; external: temp password + create-password link | Internal fee forced 0; order currency hard-coded KES; flat fee needs `minimum_apps_to_get_paid`; `fee_currency` enum lowercase (`KES` → 500 on SQLite); assignment sends only `round.scoring_assigned`; external account invite = accept link, **no temp password**; user must exist before assignment | RoundReviewerController.php:926-981, 1043-1085, 1087-1100; RegisterService.php:658-758; round_reviewers migration:32 |
| NEG-8 | reviewer on owner_only / duplicate / percentages > 100 → 422 | owner_only 422 OK (`error` key → `errors` string); duplicate internal 422 OK; **duplicate external → 500**; percentage check only when `assignment_method` = manual (R2 is load_balanced → no check) | RoundReviewerController.php:117-118, 983-1041 |
| S2.8 | queue 1,2,3; D declined; PO notified | Matches (`queue_position` = accepted + 1; `reviewer.declined` to owner); C's accept also sends `reviewer.accepted_insufficient_funds` while the wallet is empty | RoundReviewerController.php:250-394 |
| S2.9 | Deposit via STK → callback → balance + status active; failed → failed; duplicate idempotent | Program-wallet path broken: `$wallet->staus` typo (500), `'processed'` vs stored `Successful` (500), case-sensitive `failed`, envelope drops `status`, `lipr_wallet` null, raw cURL. **Working path:** org wallet setup (KYC) → org deposit → callback → org deposit-status (`reference`) → transfer → program wallet `active`. No deposit fee rules | ProgramWalletController.php:105-240 (202-211); OrganizationWalletController.php:66-123; OrganizationMainWallet.php:112-127 |
| NEG-9 | publish R2 before R1 finalized / past open date / no criteria → checklist key; AI privacy unmet → 422 | `previous_round`, `open_date`, `scoring_criteria` (+ `step_*`) OK; **privacy and wallet checks commented out**; reviewer acceptance not checked | ApplicationRoundProgressController.php:296-375 (343-364) |
| S2.10 | Publish R1, then publish program; listed; disclosure; `review_method_locked` | Publishing R1 publishes the program and sets it visible; no separate publish step (optional E-9 status update); only the program **creator** can publish; `subscribed` required; disclosure on round objects; lock error key is **`review_method`** (`The review method cannot be changed after the round is published.`) | ApplicationRoundProgressController.php:278-279, 392-402; AiRoundSettings.php:50-53; ProgramRound.php:51-58 |
