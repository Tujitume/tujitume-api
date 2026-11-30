# Commercial module — runbook

## Turning it on (Gate 4 — each step is a human decision)

1. **Deploy, module off.** Run `php artisan migrate`. This creates the tables and reference data: action types, a draft policy with no numbers, inactive tier templates, free-tier cost rates, and `manage` for every existing admin. Nothing user-visible changes.
2. **Assign roles.**
   ```
   php artisan commercial:staff <email> approve
   php artisan commercial:staff <email> finance
   ```
   You need at least two approvers.
3. **Enable the console.** Set `COMMERCIAL_ENABLED=true`, leaving metering off. Staff enter the policy values, reference costs, staff rates and cost items, then approve the policy and the rate card ([ADMIN_PRICING_SOP.md](ADMIN_PRICING_SOP.md) §1).
4. **Enable metering (shadow).** Set `COMMERCIAL_METERING=true` with `COMMERCIAL_ENFORCEMENT=off`.
   - Every AI review, OCR/extraction, import AI, Google Form guess and provider probe writes a usage event.
   - Nothing is blocked.
   - Watch **Health & audit** for metering failures and ledger drift for a week.
5. **Enforce per organization.**
   - Leave the global setting at `off`.
   - For a pilot organization, insert `commercial_org_flags (organization_id, enforcement='warn')` first, then switch it to `enforce` once the customer has agreed controls.
   - Organizations without a contract are never blocked (Q-UNCONTRACTED).

Other environment settings:
- **Captcha:** `COMMERCIAL_CAPTCHA=turnstile|recaptcha`, `COMMERCIAL_CAPTCHA_SITE_KEY`, `COMMERCIAL_CAPTCHA_SECRET`.
- **New-lead alerts:** `COMMERCIAL_STAFF_EMAILS=a@x,b@y` (in addition to staff with `manage`).
- **PDF storage:** `COMMERCIAL_DISK` (default `s3`). Files are private and links are signed for 10 minutes.

## Scheduler

The provider registers the schedule; nothing goes in `Kernel.php`. Every task is idempotent and can be run by hand with `php artisan commercial:task <name>`.

| Task | When | Does |
|---|---|---|
| `release-reservations` | every 5 min | Releases credit reservations older than `reservation_ttl_minutes`. |
| `metering-retry` | every 10 min | Retries failed usage events; alerts staff when some are stuck. |
| `resume-paused` | every 10 min | Re-queues `paused_credits` reviews where the gate now allows (rate-governed dispatch). |
| `expire-allotments` | hourly | Expires credits (`expire` ledger entries); applies rollover once when the contract allows it. |
| `included-credits` | hourly | Allots each usage period's included credits (once per period). |
| `invoices` | hourly | Issues period invoices due (subscription at the date-effective price, plus PAYG since the last invoice). |
| `expire-continuations` | hourly | Expires unanswered continuation requests. |
| `overdue` | daily 01:00 | Marks unpaid invoices past due as `overdue`. |
| `reconcile` | daily 02:30 | Compares balance rows with ledger sums and open reservations; emails finance on drift. |
| `fx-refresh` | daily 05:00 | Stores a fresh USD→KES rate. If the source fails, the last rate keeps being used. |
| `thresholds` | daily 06:00 | Daily 70/85/100% check (also event-driven after each charge). |
| `discount-reminders` | daily 07:00 | 30 / 14 / 7 days before a pilot price ends (never extends it). |
| `pilot-reviews` | daily 07:30 | Opens the pilot review report a week before it is due and emails staff. |
| `expire-proposals` | daily 00:30 | Sent proposals past `valid_until` become `expired`. |
| `period-close` | 1st of month 03:00 | Per-period allocations, platform cost by driver, support hours, and the internal margin snapshot for the previous month (`--period=YYYY-MM` to re-run). |

## M-Pesa (LIPR) invoice payments

- **Initiate:** `POST /api/v1/commercial/org/payments/mpesa/initiate` (`CommercialMpesaController@initiate_payment`).
  - STK push to `services.lipr.base_path/partners/v1/payments/mobile-money/stk` into the platform wallet (`settings.platform_lipr_wallet`).
  - Result URL: `/api/lipr-callback/commercial?sig=…`, verified by the existing `lipr.callback` middleware.
- **Amount:** balance due × the invoice's FX snapshot, rounded up to whole KES. Fees are absorbed by Tujitume (Q-MPESA).
- **Callback:** matched by `reference` (else `requestId`).
  - Successful with enough KES: the payment succeeds, the invoice is paid, bundle credits are allotted, and paused work resumes.
  - Less money than due: the payment fails and the invoice stays open.
  - Repeated callbacks change nothing.

## Troubleshooting

| Symptom | Check |
|---|---|
| "AI paused: credits exhausted" for a customer | **Contracts → contract**: balance, allotments, ledger, and any open continuation request. Add goodwill credits (needs a second approver) or ask the customer's administrator to approve. |
| Reviews stuck in `paused_credits` | `php artisan commercial:task resume-paused`. If the gate still says paused, credits really are missing. |
| Ledger drift | **Health & audit → Reconcile**. Drift means a balance row was edited outside the ledger. Never edit `commercial_credit_ledger`. Correct with an approved adjustment instead. |
| Metering failures | **Health & audit** lists the error. Failures are retried automatically (5 attempts); the customer's AI work is never affected. |
| Proposal cannot be approved: `policy_values_missing` | The active policy is missing a number. Finance creates a new policy version and it gets approved. |
