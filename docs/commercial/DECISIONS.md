# Commercial Module — Decisions Log

Status values:
- `approved`: confirmed by the requester. On 2026-11-30 they answered **"approve defaults"** to every Gate 1 question.
- `assumed`: a low-risk, reversible default taken during the build.

## Approved at Gate 1 (recommended defaults)

| ID | Decision |
|---|---|
| Q-CONFLICT | The committed merge-conflict markers in `ProgramApplicationController.php:543-547` were resolved as `if (! $knockedOut) AiReviewDispatcher::safely($application, false, Auth::id());`. |
| Q-STAFF | The staff console is a Blade page in the existing admin panel (`/admin/commercial`). Permissions live in `commercial_staff_permissions` (manage / approve / finance). Every existing admin got `manage` in a migration. `approve` and `finance` are assigned with `php artisan commercial:staff`. |
| Q-ROLES | Four-eyes: the approver must differ from the preparer. This applies to proposals, policies, rate cards, cost rates, allocation rules and credit adjustments. |
| Q-INTAKE / Q-QUOTE | The existing `/contact/request-demo` endpoint stays. Pilot and proposal requests sent through it also create a lead (seam S9). The new intake is `POST /api/v1/public/commercial/leads`. The old `ProposalQuote` calculator and its table are left untouched for existing quotes; all new quoting goes through the module. |
| Q-SUBGATE | An active commercial contract satisfies `SubscriptionAccess::active()` (seam S7). |
| Q-PDF | Added `dompdf/dompdf ^3.0`. PDFs are kept in private storage and opened through signed temporary routes (10 minutes). |
| Q-MPESA | New `CommercialMpesaController@initiate_payment`. It sends an STK push to the LIPR `…/payments/mobile-money/stk` endpoint into Tujitume's platform wallet, with the dedicated signed callback `/api/lipr-callback/commercial`. Tujitume absorbs the M-Pesa fees. KES amount = balance due × the invoice's FX snapshot, rounded up to whole shillings. |
| Q-AMARI | Amari chat is **not metered in v1**. `amari_usage_logs` remains its log, and the `knowledge_task` action type exists for later. |
| Q-UNITS | One `application_review` charge per review run. Map, repair and failed calls are cost components of that run. Document extraction and OCR are metered as their own events, idempotent per file hash, and are non-billable. |
| Q-CREDIT | 1 credit = 1.00 USD of prepaid-rate value. |
| Q-MARGIN / Q-MINSUB / Q-EXPIRY | **No numbers invented.** The seeded draft policy has these values NULL. Proposal approval returns `policy_values_missing` until they are set and approved. Credit validity is a required contract field (it is on the launch checklist). |
| Q-ALLOC | Allocation rules are percentage of direct cost by default, versioned and approved. `per_period` rules are applied at period close. No percentages are seeded. |
| Q-REFCOST | The rate card is derived from a reference (paid-equivalent) loaded cost per action. Each value must be entered per action type. |
| Q-PAYRAILS | Invoice-based billing. Payments are recorded manually by finance or through M-Pesa STK. A bundle purchase creates an issued invoice, and the credits are allotted when it is paid. Auto-recharge is hidden because no stored M-Pesa payment method exists. |
| Q-TAX / Q-FX | USD is the base currency; KES is display-only, using the stored `commercial_fx_rates` snapshot. The rate is refreshed daily from frankfurter, or entered manually. Tax lines are 0 until finance configures a rule; tax is never hard-coded. |
| Q-RETRY | Retries, failures, internal tests and system usage are charged 0 credits. The cost is still recorded. This is configurable in `policy.charge_policy`. |
| Q-UNCONTRACTED | Organizations without a contract are allowed, and their usage is metered in shadow. |
| Q-IMPORTAI | Import AI is metered and non-billable. |
| Q-ACCEPT | Both acceptance routes work: a click-to-accept link (records name, email, time, IP and user agent), and staff recording an acceptance received elsewhere. |
| Q-WEBSITE | The marketing site is `tujitume-frontend`. The forms are built there. |
| Q-REFUND | No refunds of unused prepaid credits by default. Any correction is an approved credit adjustment. |
| Q-CONTROLDEFAULT | `admin_approval` is the default control. The account administrator is the organization owner or an active super_admin (role 10001). |
| Q-PAUSEBEHAVIOR | When an AI-only round pauses, the program owner and the account admins are notified at once (once per round per day). |
| Q-INTERNALORG | Organizations are flagged internal in `commercial_org_flags.is_internal`. Demo trial organizations (`is_trial`) also count as internal test usage. |

## Assumed during the build

| ID | Decision | Why |
|---|---|---|
| D-001 | The module lives in `app/Modules/Commercial`. Routes are in **`routes/api/pricing.php`** (requirement 14: a separate pricing/subscriptions file), loaded only by the provider. Tables are prefixed `commercial_`. | Spec §3 + requirement 14. |
| D-002 | `commercial.enabled` is checked at runtime: routes are always registered behind the `commercial.enabled` middleware, which returns 404 when off. Hooks and tasks check the flag on every call. | Tests and operators can switch the module without a redeploy; the platform is unchanged while it is off. |
| D-003 | Every decimal column has a `decimal:N` model cast. `Dec::input()` throws on floats. | SQLite (tests) returns decimals as floats. |
| D-004 | Ledger entries record the signed change of **available** credits. PAYG beyond the balance is tracked as `balances.payg_credits` and `usage_events.payg_credits`, and becomes money only on the invoice line (rounded once). | Rounding happens only at the invoice line. |
| D-005 | `ai_usage_logs` stays the raw provider log. The usage event of a review run references the run's log ids in `meta.ai_usage_log_ids`, and costs are recomputed from `commercial_ai_cost_rates`, so nothing is counted twice. | Principle 9. |
| D-006 | The reservation key is `ai_review:{id}:{input_hash}:{started_at}`, one per run. An attempt handed back by a quota wait keeps the same key. | A collision would make the gate think credits are exhausted. |
| D-007 | Retry classification: a run whose result was already delivered (a customer event exists for the same review and input hash) counts as `retry`. A review that fails and later succeeds is charged once. | Fair to the customer; "attempt > 1 = retry" refined to "re-delivery". |
| D-008 | Customer emails go through a module mailer (`CommercialNotifier`) that uses `EmailService` and the branded partials. It applies the existing recipient guards (generated test addresses, `@trial.invalid`, users without a password). | Avoids editing `ProgramNotificationService::getEventConfig`. |
| D-009 | The schedule is registered from the provider (`callAfterResolving(Schedule)`), so `Kernel.php` is not changed. | Fewer core seams. |
| D-010 | The subscription price is stored **per month**. A quarterly or annual invoice sums the date-effective monthly price month by month, so a pilot discount ending mid-period is billed exactly. | |
| D-011 | Invoice numbers are `INV-YYYY-NNNNNN`, proposal numbers `PRP-YYYY-NNNN`, lead numbers `LEAD-YYYY-NNNNNN`. Each series is gap-free, assigned under a row lock when issued; drafts have no number. | |
| D-012 | Concurrency is tested on SQLite through logic: unique keys, conditional `UPDATE … WHERE available >= x`, and `lockForUpdate`. | A true parallel MySQL run is a human action (see the final report). |
| D-013 | Errors are `ApiResponseResource::error($message, ['code' => …])`, so the machine reason is `errors.code`. | Spec. |
| D-014 | The renewal advisor creates a draft proposal with suggestions in `content.renewal_suggestions`. It never carries a pilot discount over. | Spec §8. |
| D-015 | The disposable-email list is a small built-in list in config. Captcha is configurable (none / recaptcha / turnstile) and defaults to none. | Keys are a human action. |
