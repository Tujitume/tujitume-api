# Discovery

What the code was found to do before the flow was written. The detailed notes (every endpoint with its request,
validation, response and side effects, with file:line) are in `docs/qa/discovery/`; this page is the index and the
short version. Where a note and the code later disagreed, the spec step and its finding win (docs/qa/FINDINGS.md).

## Detailed notes

| File | Covers | Stages |
|---|---|---|
| [A_commercial.md](discovery/A_commercial.md) | leads, pricing setup, calculator, proposals, acceptance, contracts, invoices, payments, credits, metering, alerts, scheduled tasks, staff console login | S1, S13 |
| [B_program_setup.md](discovery/B_program_setup.md) | accounts and invitations, program create / fields / rounds / questions, AI settings, reviewers, wallet, publish; route groups, response envelope, who owns a program | S1.10, S2 |
| [C_applicant_round1.md](discovery/C_applicant_round1.md) | discovery pages, apply, answers, uploads, match score, knockouts, Round 1 decisions, Round 1 → Round 2, `update:program-status` | S3, S4 |
| [D_review_finalize.md](discovery/D_review_finalize.md) | reviewer assignment (all methods), AI pipeline and credit gate, findings, scoring, delivery, finalize, reviewer orders and payments, `ai-reviews:sweep` | S5, S6, S13 |
| [E_funding_release.md](discovery/E_funding_release.md) | planning mode, milestone templates, suppliers, pre-agreements, escrow, MPRV, release, disbursement, completion | S7 – S10 |
| [F_me_analytics.md](discovery/F_me_analytics.md) | checkpoints, submissions, site visits, monitoring analytics, program analytics, dashboards, enums and colours | S11, S12 |
| [G_lipr_payments.md](discovery/G_lipr_payments.md) | every outbound M-Pesa (LIPR) call, every callback route, signature, polling, fees and currency, risks | S2.9, S6, S8, S9, S11 |

## Modules

| Module | State | Tested by |
|---|---|---|
| Commercial (leads, proposals, contracts, invoices, credits, metering, reports) | present, behind `COMMERCIAL_ENABLED` | S1, S13 |
| Program setup (programs, rounds, questions, AI settings, reviewers, wallet) | present | S2 |
| Applications (apply, answers, uploads, match score, knockouts) | present | S3, S4 |
| Program custom fields | removed; the match score comes from scored Round 1 questions (D-12, F-204) | S2, S3 |
| Review (assignment methods, AI review, findings, scoring, finalize) | present | S5, S6, S13 |
| Reviewer orders and payments | present | S2.7, S6, S11 |
| Funding setup, escrow, MPRV, release, disbursement | present | S7 – S9 |
| Completion, monitoring (checkpoints, submissions, site visits) | present | S10, S11 |
| Analytics and dashboards | present | S12 |
| Program imports | present, switched off (`PROGRAM_IMPORTS_ENABLED=false`) | not covered (NOT-APPLICABLE) |
| Knowledge layer | not found | NOT-APPLICABLE |
| Frontend end-to-end tests (Playwright / Cypress) | none (no `data-testid`, but about 3,400 `data-qa` attributes) | skeleton only (Q-E2E-TOOL) |

## Environment facts the harness depends on

- Laravel 10, PHP 8.1+ (run here on 8.5), Pest 2, Sanctum tokens (idle timeout 60 min, `SANCTUM_IDLE_MINUTES`).
- Program routes answer through `program.response` (mutations: `{success, message, data}`; errors keep `message` and
  `errors`) and `format.dates` (dates as DD/MM/YYYY).
- Staff (platform admins) use the web console: session + CSRF through `/admin/login`.
- Outside services: LIPR (M-Pesa), the AI providers, mail, FX (frankfurter), storage (s3), captcha, broadcasting. In the
  sandbox all of them are replaced (D-05 – D-08); `flow:verify` fails if a real host was called.
- Frontend: React 19 + Vite in `tujitume-frontend`; API address in `src/config/env.js`; token in
  `localStorage.ACCESS_TOKEN`.

## Code that depends on the clock

The flow moves a fixed clock (D0 = 2027-03-01, `flow:clock`). Code that reads it:

| What | Where | Note |
|---|---|---|
| Round and program opening / closing, day bounds (23:59:59 EAT) | `app/Support/ProgramSchedule.php` | NEG-10 dates |
| `update:program-status` (hourly) | `app/Console/Commands/UpdateProgramStatus.php:32-89` | sets `closed` only (F-1001) |
| Review period end, finalize allowed from the day after | `D_review_finalize.md` §AI sweep | S6, S13 |
| `ai-reviews:sweep` (hourly) | `app/Console/Commands/AiReviewsSweep.php` | S13 |
| Commercial scheduled tasks (invoices, allotments, alerts, discount reminders, expiries) | `CommercialServiceProvider.php:107-126` | not run by time jumps (D-35); S13 runs them |
| Signed file links (45 min) | `Storage::temporaryUrl(..., now()->addMinutes(45))` | S3 |
| Sanctum idle timeout | `config/sanctum.php:58` | the runner signs in again after each jump |
| `notifications.date` | `NotificationService.php:26` uses PHP `date()` (real clock) | in-app notification dates show today's real date |

## Callbacks

All M-Pesa callbacks are `POST /api/lipr-callback/...` behind `lipr.callback` (HMAC signature; a bad signature gets
403). The sandbox's LIPR stub records every outbound request; `flow:sim-lipr` (or the step `do: lipr.callback`) answers
it with a correctly signed callback to the real route. Catalogue: [G_lipr_payments.md](discovery/G_lipr_payments.md) §(b).
