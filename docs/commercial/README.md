# Commercial module

Pilot pricing, proposals, approvals, contracts, AI credits, usage metering, invoices and M-Pesa payments.
It implements the approved "Tujitume Pilot Pricing and Proposal Flow": one calculator and one process for every customer. There are no public tiers.

How it runs: the short form on the website opens an account (user, organization, workspace) and emails one link → the customer chooses a password and completes the private form, already filled in → the scope and the price are filled in from the answers → one admin checks and sends the proposal → the customer accepts → the contract is prepared → launch → invoice → payment.

Related docs:
- [DISCOVERY.md](DISCOVERY.md)
- [QUESTIONS.md](QUESTIONS.md)
- [DECISIONS.md](DECISIONS.md)
- [ADMIN_PRICING_SOP.md](ADMIN_PRICING_SOP.md)
- [RUNBOOK.md](RUNBOOK.md)
- API docs: `documentation/frontend/api/v1/Commercial/`

## Switches (`config/commercial.php`)

| Flag | Env | Default | Effect |
|---|---|---|---|
| `commercial.enabled` | `COMMERCIAL_ENABLED` | `false` | Off: every module route returns 404, every core hook returns its neutral value, every scheduled task exits immediately. |
| `commercial.metering` | `COMMERCIAL_METERING` | `false` | Records a usage event (cost, class, credits) for every AI or OCR action. Never blocks anything. |
| `commercial.enforcement` | `COMMERCIAL_ENFORCEMENT` | `off` | Global mode: `off`, `warn` or `enforce`. Each organization can override it in `commercial_org_flags.enforcement`. |
| `commercial.single_admin` | `COMMERCIAL_SINGLE_ADMIN` | `true` | One admin prepares, approves and sends everything. `false`: permissions per person and a second approver (four-eyes). |

Other settings in the same file:

| Key | Holds |
|---|---|
| `estimates` | Hours, credits and dates behind the filled-in scope and calculator. Never prices. |
| `requests` | Account links: valid for 14 days, not emailed again within 10 minutes, unopened accounts removed after 60 days. |
| `contracts.auto_create` | Prepare the contract when the customer accepts (`true`). |

## Layout

```
app/Modules/Commercial/
  CommercialServiceProvider.php    routes, middleware aliases, core hooks, schedule, commands
  Intake/       RequestForm (the two forms, one definition), CustomerRequests (draft, send, states), RequestAccounts (account and link
                behind a website request), RequestPrefill, RequestBrief (the answers as numbers), AutoScope, CalculatorDefaults
  Money/        Dec and Bc (exact decimals), Money (minor units), Micros (1e6 = 1.00), Credits (decimal 18,4), Fx (USD→KES snapshots)
  Policy/       PricingPolicy (versioned values; missing() blocks approval), PricingSettings (the one form over policy, rates and rate card),
                Guardrails (markup ≠ margin), RecordApprovals (four-eyes, or decided at once with one admin)
  Costing/      AiCostRates (effective-dated), LoadedCostCalculator (4 components), CostCatalog (platform cost by driver, staff hours)
  Pricing/      PricingCalculator, ViolationChecker, ProposalBuilder (7 sections), ProposalService, ContractService,
                LeadService, NextStep (who acts next), CustomerAccount, RateCards, Reporting (+ evidence pack), RenewalAdvisor (+ pilot review)
  Credits/      CreditLedger (append-only, row-locked, idempotent), AllotmentService (periods, expiry, rollover),
                CreditGate (pre-flight + controls), ContinuationService, ThresholdAlerts (70/85/100 once), PausedWork
  Metering/     UsageMeter (single entry point), UsageClassifier, ActionCatalog, AiReviewMetering (AI pipeline adapter)
  Billing/      InvoiceBuilder, InvoiceNumbering (gap-free), PaymentRecorder, PeriodCloser, CommercialMpesaService
  Documents/    Pdf (dompdf, private storage, signed temporary URLs), ProposalPdf, InvoicePdf
  Http/         Controllers/{Public,Org,Admin}, Middleware, Resources/Customer (explicit whitelists)
  Notifications/CommercialNotifier (EmailService + branded partials, recipient guards)
  Console/      commercial:task {name}, commercial:staff {email} {permission}
  Support/      Audit (append-only log), MoneyView, OrgAccess (tenant scope), StaffAccess, Hooks
routes/api/pricing.php                     all module routes (requirement 14), loaded only by the provider
config/commercial.php
database/migrations/2026_12_01_00000{1..4}_*.php   commercial_* tables + reference data (no business numbers)
database/migrations/2026_12_03_000001_*.php        commercial_leads: account, draft, form sent, link sent
resources/views/commercial/                console.blade.php and console/* (staff console), notice.blade.php (emails), pdf/*
tests/Unit/Commercial, tests/Feature/Commercial
```

Staff console: `/admin/commercial`. It is a page in the existing Blade admin panel, shown in the admin nav while the module is enabled.
The customer UI lives in `tujitume-frontend`: the short form on the home page, the private forms `/request/pilot` and `/request/proposal`, `/proposal/:token`, and the program-org "Billing & AI usage" page.

## Core seams (approved at Gate 1 "approve defaults")

Core files call the module only through container closures, by checking `app()->bound('<hook>')`. No core file references a module class.

| Seam | File | Change |
|---|---|---|
| S0 | `config/app.php` | Registers `App\Modules\Commercial\CommercialServiceProvider` (one line). |
| S1 | `app/Service/AiReview/AiUsageTrackingService.php` | After a new `ai_usage_logs` row, calls `commercial.ai_log_meter` (non-review calls such as provider probes become system usage). |
| S2 | `app/Service/AiReview/AiReviewRunner.php` | `run()` wraps the old body (`process()`). Gate `commercial.ai_review_gate` runs after the attempt starts. On pause the status becomes `paused_credits` and the attempt is given back. After the run, `commercial.ai_review_meter` records one usage event. |
| S2 | `app/Models/Programs/Ai/ApplicationAiReview.php` | Adds the constant `STATUS_PAUSED_CREDITS = 'paused_credits'`. The column is a string, so no migration is needed. |
| S5 | `app/Service/Program/ProgramImportAiFixer.php`, `GoogleFormTypeGuesser.php` | Report tokens to `commercial.ai_task_meter`. These AI calls were previously not logged anywhere. |
| S6 | `app/Console/Commands/AiReviewsSweep.php` | Re-queues `paused_credits` reviews when `commercial.ai_review_resume` allows. |
| S7 | `app/Service/Subscription/SubscriptionAccess.php` | An active commercial contract satisfies `active()`, so pilots are not blocked by the plan check. |
| S9 | `app/Http/Controllers/Misc/DemoRequestController.php` | Honeypot and captcha fields. Pilot and proposal requests ask `commercial.request_gate` first, which may answer instead (address in use, already open, …). The answer says `link_sent`. |
| S9 | `app/Service/DemoRequests/DemoRequestService.php`, `DemoRequestMailer.php` | Pilot and proposal requests open a lead and the customer's account via `commercial.lead_from_demo`. The email with the link replaces the plain confirmation, and the team notice links to the console. |
| S9 | `app/Http/Controllers/Admin/DemoRequestAdminController.php`, `resources/views/admin/demo_requests/*` | Pilot and proposal requests show their next step and "Open in Commercial" (`commercial.request_status`). |
| S10 | `resources/views/admin/layout/partials/nav_admin.blade.php` | Adds the "Commercial" nav item with the number of requests to do (`commercial.todo_count`), shown only while enabled. |
| — | `app/Http/Controllers/Account/UserController.php`, `routes/api/v1/auth.php` | Invitation page: who the link is for (`commercial.invitation_info`) and a new link for an expired one (`commercial.invitation_resend`). The owner of an organization only chooses a password. |
| — | `app/Http/Controllers/Program/ProgramApplicationController.php` | Not a seam. Resolved the committed merge-conflict markers (approved Q-CONFLICT). |
| — | `composer.json` | Adds `dompdf/dompdf ^3.0` (approved Q-PDF). |

`git diff` on these files shows each exact change.

## Disable / remove

- **Disable:** set `COMMERCIAL_ENABLED=false`. Nothing else changes. Data stays, routes return 404 and hooks are no-ops.
- **Remove:**
  1. Disable the module.
  2. Delete `app/Modules/Commercial`, `routes/api/pricing.php`, `config/commercial.php`, `resources/views/commercial` and `tests/*/Commercial`.
  3. Delete the provider line in `config/app.php`.
  4. Optionally roll back migrations `2026_12_03_000001` and `2026_12_01_000001…000004`.

  Core seams stay harmless, because every one is guarded by `app()->bound()`.

## Money rules

- **Units:** money is integer minor units (`*_minor`); costs are integer micros (`*_micros`); credits are `decimal(18,4)` strings.
- **Arithmetic:** exact decimals only (bcmath, or brick/math on a server without it). `Dec::input()` throws on floats. SQLite returns decimals as floats, so every decimal column has a `decimal:N` cast.
- **Rounding:** half-up, and only where a value becomes an invoice line, a displayed price, or a whole-shilling M-Pesa amount (`ceil`).
- **Snapshots:**
  - Usage events store `rate_card_version`, `cost_rate_version`, `allocation_version` and `policy_version`.
  - Proposals store the calculator input and output, the policy and rate card ids, and the FX rate at send.
  - Contracts pin the policy and rate card versions.
  - Invoices store their FX snapshot.
