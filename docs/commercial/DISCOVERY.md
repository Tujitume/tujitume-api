# Commercial Module — Discovery (Gate 1)

Date: 2026-11-30. Read-only discovery of `tujitume-api` (HEAD `573b2de`) and `tujitume-frontend` (HEAD `583dce91`, clean tree).
Nothing outside `docs/commercial/` has been changed.

---

## 0. Blocking finding (not part of this module)

`app/Http/Controllers/Program/ProgramApplicationController.php:543-547` was committed in `573b2de "ai-updates"` with
unresolved stash-conflict markers (`<<<<<<< Updated upstream` / `=======` / `>>>>>>> Stashed changes`).
The file does not parse, so application submission is broken and the full test suite cannot pass. The two sides are:

```php
if (! $knockedOut) \App\Service\AiReview\AiReviewDispatcher::safely($application);           // upstream
\App\Service\AiReview\AiReviewDispatcher::safely($application, false, Auth::id());           // stash
```

Probable intended merge: `if (! $knockedOut) AiReviewDispatcher::safely($application, false, Auth::id());` → see Q-CONFLICT.

---

## 1. What already exists that overlaps this module

| Concept | Where | State | Proposal |
|---|---|---|---|
| Public intake ("Start a Pilot" / "Request a Proposal" / demo / info) | `POST /api/v1/contact/request-demo` → `Misc\DemoRequestController@store` (`routes/api/v1/public.php:108`, throttle 10/min); model `App\Models\DemoRequest`; service `App\Service\DemoRequests\DemoRequestService`; emails `DemoRequestMailer` | Live. Fields: name, org, email, request_type (demo/proposal/pilot/info), type (program type), notes, timezone, program_industry_id. Duplicate detection exists (`openDuplicate`). No qualification areas, no consent, no honeypot/captcha. | **Extend** (Q-INTAKE): keep the endpoint for demo/info; pilot/proposal requests also create a `commercial_leads` row with the seven qualification areas. |
| Pilot pricing calculator | `App\Service\DemoRequests\ProposalQuote` + `demo_request_quotes` (decimal(12,2), float math) + `config/proposals.php`; admin route `POST admin/demo-requests/{id}/quote` | Live in the Blade admin. Implementation fee, monthly subscription, billing period, % discount for N months (≤6), custom-dev fee, review days, concession reason. **No AI credits, no cost basis, no margins, no approval, floats.** | **Replace for pilot/proposal leads** (Q-QUOTE). The new calculator is the single method (Principle 1). Existing quotes stay readable; new quoting goes through the module. |
| Subscriptions (Silver/Gold/Platinum) | `config/subscriptions.php` (9.99/29.99/69.99 USD per 30 days + "tokens"), `business_subscriptions` (amount is **unsignedInteger**, dates are strings), `SubscriptionHolder` (plan held on org owner), `SubscriptionAccess` + `subscribed` middleware (402 `subscription_required` on create-program, publish round, imports) | Live. Program orgs (type 4) **cannot create/publish/import without an active row**. | **Core seam** (Q-SUBGATE): an active commercial contract must satisfy `SubscriptionAccess::active()`. Leave the legacy plans for entrepreneur/investor accounts. |
| Subscription M-Pesa STK | `AccountController::lipr_subscription_initiate` / `lipr_subscription` (poll-activated) | Live, with gaps: no pending intent row, poll does not check payer/amount, `method`/`lipr_payment_id` never set. | Not reused for commercial invoices; new controller per requirement 13. |
| AI usage logging | `ai_usage_logs` (+ `AiUsageTrackingService`, `AiPricingService`, `config/ai_review.php` pricing) | Live: tokens, cost decimal(20,12) USD, pricing_snapshot, request_id idempotency, context ids. | **Reference, don't duplicate** (D-005). |

Nothing named plan/credit/invoice/contract exists otherwise. `commercial_*` tables are all new.

---

## 2. AI infrastructure and metering-point inventory

### 2.1 Architecture
- `App\Service\AiReview\LlmClient` (interface) → `OpenAiCompatibleClient` (only adapter; `POST {base}/chat/completions`, returns `tokensIn`, `tokensOut`, `rawUsage`, `requestId`, `durationMs`).
- `ProviderRouter::pick()` (default + fallbacks, `PrivacyGate`, cooldowns) → `RateGovernor` (rpm/tpm/rpd cache counters; `reconcile()` also writes the older `ai_provider_usage` table).
- Providers in `config/ai_review.php`: groq/amari (active default `groq`, `openai/gpt-oss-120b`), cerebras, cloudflare, mistral, gemini, openrouter (`:free`), ollama, custom. **Most are free tier.** Only groq/amari have price entries.
- `DocumentExtractor` (singleton): pdftotext → Smalot → OCR (pdftoppm + tesseract) for scanned PDFs/images; docx/xlsx/pptx via zip. **Local, no provider cost.** Cached per file hash in `application_document_extractions`.
- `app/Service/AI/*` and `app/Service/AiScore/*` are heuristic (no LLM calls).

### 2.2 Metering points

| # | Action | Call site | Kind | Logged today | Org context | Execution | Proposed action type | Seam |
|---|---|---|---|---|---|---|---|---|
| M1 | Application review — single pass / reduce | `AiReviewAnalyzer.php:93` → `call()` → `complete` `:288` | LLM | `ai_usage_logs` op=review | program→org, application, round, review | Queued `RunApplicationAiReviewJob` (also `ai-reviews:work`, smoke) | `application_review` (per_application) | Meter at `AiUsageTrackingService::recordUsage` (S1); gate at `AiReviewRunner` start (S2) |
| M2 | Review — schema/rubric repair | `AiReviewAnalyzer.php:100` | LLM | yes, indistinguishable from M1 | same | same | part of `application_review` (cost only) | S1 (needs `stage` in context) |
| M3 | Review — map step per document chunk | `AiReviewAnalyzer.php:246` | LLM | yes, same op | same | same | `document_analysis` (per_call) or cost-only inside review (Q-UNITS) | S1 |
| M4 | Review — failed provider attempts (failover ≤6) | `AiReviewAnalyzer.php:304` | LLM error | yes, status=failed, **no workspace_id** | program, application | same | usage_class=failure | S1 |
| M5 | Document text extraction | `DocumentExtractor.php:21` via `ReviewInputBuilder.php:109` | local parse | no (method/status in extractions table) | via review | inside review job | `document_analysis` (per_page) — cost 0 local | S3 (extractor hook) |
| M6 | OCR scanned PDF / image | `DocumentExtractor.php:131,163` | local OCR | no | via review | inside review job | `ocr_page` (per_page) — cost 0 local | S3 |
| M7 | Provider health probe | `AiReviewPing.php:32` | LLM | yes, op=provider_probe | none | artisan | usage_class=system | S1 |
| M8 | Amari chat | `AmariController.php:112` | LLM (direct Http) | `amari_usage_logs` (explicitly "not billed") | user→org or guest | sync | `knowledge_task`? (Q-AMARI) | S4 |
| M9 | Amari prompt-guard | `AmariController.php:231` | LLM | only when blocking | guest | sync | system | S4 |
| M10 | Google Form question-type guessing | `GoogleFormTypeGuesser.php:54` | LLM (direct Http) | **not logged anywhere** | user in controller | sync | `import_mapping` | S5 |
| M11 | Program import "Ask AI to fix" | `ProgramImportAiFixer.php:174` (OpenRouter gpt-4o-mini, bypasses router) | LLM | **not logged**; tokens returned then dropped | import → program, user | sync | `import_mapping` | S5 |
| M12 | Amari connection check | `AmariPing.php:34` | LLM | no | none | artisan | system | S4 |

No knowledge-layer manifests, Textract or cloud OCR exist in `app/`. Vision fallback is declared but unused.

### 2.3 Review status machine (for `paused_credits`)
`ApplicationAiReview` statuses: queued, extracting, analyzing, ready, failed, needs_attention, stale. Rate/quota limits already re-queue with `release()`
(attempt refunded). Pausing exists **per round** (`program_rounds.ai_review_paused_at`); the job exits early, the sweep/worker skip paused rounds.
Job: `tries=0`, `retryUntil=+2 days`, unique per review. → A `paused_credits` status fits the existing "re-queue without consuming an attempt"
path (`AiReviewRunner.php:63-67`) and the hourly sweep can resume it (S2, S6).

---

## 3. Organizations, roles, staff

- One organization per user (`users.organization_id`); membership in `organization_user_roles` (status pending/active/declined/revoked).
- Org roles confirmed: 10001 super_admin, 10002 editor, 10003 viewer, 10004 internal_reviewer (`RoleSeeder`).
- **Account administrator** = `organizations.owner_user_id` or an active 10001 super_admin → `OrganizationPermission::isAdmin()`. Same rule `SubscriptionHolder::canManage` uses.
- User types confirmed: 4 organization, 7 admin. **Platform staff are not type-7 users**: they are rows in the separate `admins` table, session guard `admin`, Blade panel under `/admin` (`routes/api/v1/admin.php`, loaded from `routes/web.php`). `admins` has **no role column; no Gates, no policies**.
- No internal/test organization flag (only `is_trial`, plus generated-test-email patterns in `AutomatedAccounts`).

## 4. Payments

- Every customer STK goes into the Tujitume platform wallet (`settings.platform_lipr_wallet`), STK URL `config('services.lipr.base_path').'/partners/v1/payments/mobile-money/stk'`, auth `LiprAuthService::authorize()` (uncached; returns a JsonResponse on failure).
- Callbacks: `routes/api.php` `lipr.callback` group (HMAC `?sig=` from `LiprCallback::url()`, `VerifyLiprCallback` middleware). `MpesaCallbackController::recordLiprPayment` writes `lipr_payments` (reference_id/transaction_id unique, amount KES, amount_usd).
- Pattern: intent row before STK (`CheckoutMpesaController::rememberPaymentIntent`), callback marks status, **crediting happens on poll or callback under `lockForUpdate`, then status `completed`** (idempotency guard).
- `CurrencyConverter::UsdToKes()` = live call to frankfurter.dev on **every controller construction**, float, no cache, may return false/null. Tests stub 130.
- `CheckoutAmountCalculator::mpesa()` grosses up for platform fee + gateway %.
- No stored payment methods for M-Pesa (card "payment-methods" exist for Stripe only) → auto-recharge cannot be offered (hidden).
- **No invoice model, no PDF library** (only `smalot/pdfparser` for reading). PDFs today are generated client-side (jspdf).

## 5. Notifications, email, scheduler, storage, errors

- `ProgramNotificationService::send($event, $recipients, $data)` with a `match` in `getEventConfig()` (throws on unknown event); `EmailService::send()` is synchronous; blade in `resources/views/<area>/`, partials `programs/partials/brand_*`. `tests/Unit/EmailViewsExistTest.php` checks views exist.
- Guards: `MessageSending` listener drops generated-test addresses; `@trial.invalid` skips; imported "quiet" users = password NULL (not guarded inside `ProgramNotificationService`).
- Scheduler `app/Console/Kernel.php` (hourly/daily/5-min entries). Queue `database` in .env, `sync` in tests; Redis connection configured but not installed (no predis/Horizon).
- Storage: `s3` disk (local fallback), `HasS3Files` temporary URLs (45 min). `ErrorLogService::report($e, $context)` never throws.

## 6. Conventions

- Routes: `routes/api.php` → `prefix('v1')` → `require api/v1/<file>.php` inside `auth:sanctum, extend-token, throttle:api, format.dates`. No module loads its own routes today.
- Responses: `ApiResponseResource::success/error`; `ApiContract::statusMeta()` → `{value,label,color}` from `config/status.php` (test `StatusColoursTest` enforces every value has a color). Error codes are top-level `code` in practice (e.g. `subscription_required`, `forbidden`).
- Tests: Pest 2.36 on **SQLite :memory:**; `ProgramTestCase`, `AiReviewTestCase` (fake LLM), admin tests use `Admin::create` + `actingAs($admin,'admin')`. No Admin factory.
- Money: decimal(…,2) columns with float math; **no bcmath use anywhere** (ext-bcmath availability must be confirmed on the server).
- Docs: `documentation/` is a **nested git repo** (`tujitume-api-docs`); `documentation/frontend/api/v1/<Area>/README.md` + per-endpoint sections; Postman collections live per area.

## 7. Frontend (`tujitume-frontend`)

- React 19 + Vite 8, react-router 7 (JSX routes in `src/routes/index.jsx`, names in `paths.js`/`r.js`), zustand, Tailwind 4 tokens, custom kit `src/components/ui` (Table, Modal, Drawer, Badge consuming `{value,color,label}`, Banner, StateDisplay, Skeleton…), i18next en/sw, recharts, jspdf. No test runner; quality via `scripts/check-*` (i18n keys, **no hard-coded currency strings outside `utils/currency.js`/`env.js`**, design system, architecture) and **Amari knowledge must be updated for any route/nav change** (`AGENTS.md`).
- Public: `src/pages/landing-page/shared/DemoCTASection.jsx` (shared demo/proposal/pilot form → `contactAPI.sendRequest`). `/pricing` page is static and dev-only (`DevOnlyRoute`).
- Org workspace: program-org layout `src/components/layout/dashboard/program/{Layout,Sidebar}.jsx`; `DashboardLayout` has a `banner` slot (fits the 70/85/100 and "AI paused" banners). AI review UI: application-detail `RightSidebar.jsx` (MatchScoreCard, ScoringPanel).
- Payments UI: `src/pages/checkout/lipr/LiprForm.jsx` (STK + poll) reusable for bundle/invoice payment.
- Currency: `env.CURRENCY='KES'`; `store/exchange` exposes `usdRate` (KES per USD) from `GET /get-conversion-rate/:currency`.
- **No staff/admin console exists in the React app.** The staff console is the Blade admin panel in this API repo (`resources/views/admin/*`), where Demo Requests and the current quote calculator already live.

---

## 8. Proposed integration seams (each needs Gate 3 approval with exact diff)

| Seam | Core file | Change | Why it can't live in the module |
|---|---|---|---|
| S0 | `config/app.php` | register `App\Modules\Commercial\CommercialServiceProvider` | provider registration |
| S1 | `app/Service/AiReview/AiUsageTrackingService.php` | after a successful insert, call `UsageMeter::recordFromAiUsageLog($log)` inside its existing try/catch (also pass `stage`/`attempt` via context) | single choke point for all router LLM calls (M1–M4, M7) |
| S2 | `app/Service/AiReview/AiReviewRunner.php` (+ `ApplicationAiReview` status list, `config/status.php`) | pre-flight `CreditGate::authorize()`; on `pause` set status `paused_credits` and release without consuming an attempt | pause instead of fail |
| S3 | `app/Service/AiReview/DocumentExtractor.php` | report pages + method (text/ocr) to `UsageMeter` on fresh (uncached) extraction | M5/M6 |
| S4 | `AmariController` / `AmariUsage::record` | meter as non-billable (only if Q-AMARI says so) | M8/M9 |
| S5 | `ProgramImportAiFixer`, `GoogleFormTypeGuesser` | meter tokens (currently discarded) | M10/M11 |
| S6 | `app/Console/Commands/AiReviewsSweep.php` | resume `paused_credits` reviews when the gate allows | auto-resume |
| S7 | `app/Service/Subscription/SubscriptionAccess.php::active()` | `|| ContractAccess::active($org)` | active contract counts as a plan |
| S8 | `app/Service/Notification/ProgramNotificationService.php::getEventConfig` | new `commercial.*` events (or module-owned mailer, see D-010) | event config is a closed `match` |
| S9 | `app/Http/Controllers/Misc/DemoRequestController@store` / `DemoRequestService::submit` | create a lead for pilot/proposal requests | intake extension |
| S10 | `resources/views/admin/layout/*` | sidebar entry "Commercial" | Blade nav |
| S11 | `config/status.php` | `commercial_*` status groups | single status registry + `StatusColoursTest` |
| S12 | `app/Console/Kernel.php` | none if the provider registers its schedule via `callAfterResolving(Schedule::class)` | — |

## 9. Risks

1. Broken parse in `ProgramApplicationController` (Section 0) blocks the regression suite.
2. Free-tier providers: actual cost is ~0, so margin reports will look extreme; the rate card must use a reference cost (Q-REFCOST).
3. FX: the existing converter is live, uncached and float. The module needs its own cached, snapshotted FX (`commercial_fx_rates`) for USD→KES display and STK amounts.
4. SQLite tests can't prove `lockForUpdate` concurrency; race-safety tests will be logical (lock + unique key + idempotency) unless a MySQL test run is allowed.
5. No server-side PDF library: adding `dompdf/dompdf` is a new dependency (Q-PDF).
6. Platform staff have no roles: `commercial.manage/approve/finance` need a new mechanism (Q-STAFF).
7. Size: the spec is several thousand lines of code across two repos plus the nested docs repo; it will be delivered in the gated order, not in one pass.
8. `SubscriptionAccess` gating: launching a contract without S7 would leave a paying pilot customer blocked from creating programs.
