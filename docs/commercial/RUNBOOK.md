# Commercial module — runbook

## Turning it on (Gate 4 — each step is a human decision)

1. **Deploy, module off.** Run `php artisan migrate`. This creates the tables and reference data: action types, a draft policy with no numbers, inactive tier templates, free-tier cost rates, and `manage` for every existing admin. `2026_12_03_000001` adds the account and form columns to `commercial_leads`; requests sent through the old public form count as submitted. Nothing user-visible changes.
2. **Choose who approves.** By default (`COMMERCIAL_SINGLE_ADMIN=true`) every platform admin can do everything and there is nothing to set up. For a second approver set `COMMERCIAL_SINGLE_ADMIN=false` and give permissions:
   ```
   php artisan commercial:staff <email> approve
   php artisan commercial:staff <email> finance
   ```
   You then need at least two approvers.
3. **Enable the console.** Set `COMMERCIAL_ENABLED=true`, leaving metering off. This also turns on the accounts behind the website form. An admin fills in **Pricing settings** and presses *Save and use* ([ADMIN_PRICING_SOP.md](ADMIN_PRICING_SOP.md) step 1).
4. **Enable metering (shadow).** Set `COMMERCIAL_METERING=true` with `COMMERCIAL_ENFORCEMENT=off`.
   - Every AI review, OCR/extraction, import AI, Google Form guess and provider probe writes a usage event.
   - Nothing is blocked.
   - Watch **Health** for uncounted AI actions and credit balances for a week.
5. **Enforce per organization.**
   - Leave the global setting at `off`.
   - For a pilot organization, insert `commercial_org_flags (organization_id, enforcement='warn')` first, then switch it to `enforce` once the customer has agreed controls.
   - Organizations without a contract are never blocked (Q-UNCONTRACTED).

Other environment settings:
- **Captcha:** `COMMERCIAL_CAPTCHA=turnstile|recaptcha`, `COMMERCIAL_CAPTCHA_SITE_KEY`, `COMMERCIAL_CAPTCHA_SECRET`.
- **Staff notices:** go to the admins who have a commercial permission (with a second approver: the permission the notice is for) and to `COMMERCIAL_STAFF_EMAILS=a@x,b@y`. With one admin and nobody to tell, they go to the team contact address. An admin added later gets them after `php artisan commercial:staff <email> manage`.
- **Account links:** open on the customer's workspace address (`WORKSPACE_URL_PATTERN`, for the statuses in `WORKSPACE_LINK_STATUSES`), otherwise on the main site. How long they work is in `config/commercial.php` (`requests`).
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
| `invoices` | hourly | Issues period invoices due (subscription at the date-effective price, monthly add-ons, and PAYG since the last invoice). Contracts that are over get the PAYG that is left, at most once a month. |
| `expire-continuations` | hourly | Expires unanswered continuation requests. |
| `overdue` | daily 01:00 | Marks unpaid invoices past due as `overdue`. |
| `reconcile` | daily 02:30 | Compares balance rows with ledger sums and open reservations; emails finance on drift. |
| `clean-unclaimed` | daily 02:00 | Removes accounts opened by a website request that nobody opened for 60 days and that hold nothing. The request stays. |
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
- **Live payments (real prompt on the phone, PIN to accept, cancel to reject):** set the live `LIPR_BASE_PATH` (`https://api.prod.lipr.io`), `LIPR_API_KEY`, `LIPR_API_SECRET` and `LIPR_SUBSCRIPTION_KEY` in the server `.env`, put the live wallet in `settings.platform_lipr_wallet`, then `php artisan config:clear`. Without them the sandbox is used: no prompt, approved by itself. With `APP_ENV=production` the sandbox is refused (`COMMERCIAL_MPESA_ALLOW_SANDBOX`). LIPR must reach `/api/lipr-callback/commercial`, so a local machine never receives the result.
- **Result:** success marks the invoice paid; cancelled, wrong PIN or unanswered (timeout, also sent to the same URL) fails the payment so the customer can try again; in-between statuses keep it waiting.
- **Callback:** matched by `reference` (else `requestId`).
  - Successful with enough KES: the payment succeeds, the invoice is paid, bundle credits are allotted, and paused work resumes.
  - Less money than due: the payment fails and the invoice stays open.
  - Repeated callbacks change nothing.

## Troubleshooting

| Symptom | Check |
|---|---|
| A customer did not get their link, or it expired | Open the request → **Send the link again** (it replaces the earlier link). On an expired link the customer can also ask for a new one themselves. |
| "already has another kind of Tujitume account" (`email_in_use`) | The address belongs to an entrepreneur, investor or other account. Change the contact email on the request, save, send the link again. |
| "Fill in Pricing settings first" or empty prices | **Pricing settings**: fill in what is listed and press *Save and use*. |
| A contract cannot be launched | The contract page lists what is missing. Usually the customer has no account yet, or an earlier contract is still running. |
| "AI paused: credits exhausted" for a customer | **Contracts → contract**: credits left, history, and any open continuation request. Add goodwill credits (with a second approver they wait for approval) or ask the customer's administrator to approve. |
| Reviews stuck in `paused_credits` | `php artisan commercial:task resume-paused`. If the gate still says paused, credits really are missing. |
| Ledger drift | **Health → Credit balances**. Drift means a balance row was edited outside the ledger. Never edit `commercial_credit_ledger`. Correct it on the contract (**Credits: give, correct, history**) instead. |
| Metering failures | **Health** lists the error. Failures are retried automatically (5 attempts); the customer's AI work is never affected. |
