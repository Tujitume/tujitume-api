# QA quick start: test the whole program lifecycle

Everything runs on your machine in a sandbox: its own SQLite database, a fake AI, a local M-Pesa (LIPR) stub, mail
written to a log, a controllable clock. Nothing real is called and no real money moves. All commands are run from
`tujitume-api` and take `--env=flow`.

## Start in ten lines

```bash
cp .env.flow.example .env.flow && php artisan key:generate --env=flow   # once
php artisan flow:reset --env=flow                     # fresh sandbox database, clock at D-8
php artisan flow:run --env=flow --snapshot            # whole lifecycle S0 → S14 through the real API (about 3 min), saves a snapshot per stage
php artisan flow:status --env=flow                    # clock, snapshots, last report
php artisan flow:snapshot restore S6 --env=flow       # jump to any stage (< 1 s) to test its screens
php artisan flow:sandbox --stub --env=flow            # keep the LIPR stub running while you click (second terminal)
php artisan serve --env=flow --port=8000              # the sandbox API on the port the frontend expects (stop the normal dev API first)
cd ../tujitume-frontend && npm run dev                # the frontend (http://localhost:5173)
php artisan flow:mail --env=flow --links              # read the emails the sandbox "sent"
php artisan flow:sim-lipr success --env=flow          # answer the last M-Pesa request (payments never complete on their own)
```

- Run one stage only: `php artisan flow:run --env=flow --from=S9 --to=S9` (it restores S8 first).
- Re-run one step and see why it failed: `--from=S9 --to=S9 --only=S9.4 --verbose`.
- Move the clock for the UI: `php artisan flow:clock set "D+131 10:00" --env=flow`; run due jobs with `php artisan flow:tick --env=flow`.
- Reports land in `storage/flow-reports/` (markdown + JSON). A KNOWN step is a logged bug (docs/qa/FINDINGS.md), not a test failure.
- Frontend: the API address is set in `tujitume-frontend/src/config/env.js` (`http://127.0.0.1:8000/api/v1`). If you serve the sandbox on another port, change it there locally (do not commit). Set `APP_URL=http://127.0.0.1:8000` in `.env.flow` so links in emails open the same server.

## Accounts

Password for every account: `Test#Pass123!` (dataset `tests/Flow/spec/dataset.yaml`). All addresses are fake test domains.

| Who | Email | Notes |
|---|---|---|
| Platform staff (preparer) | admin1@flow.test | admin console `/admin/login`, commercial console `/admin/commercial` |
| Platform staff (approver) | admin2@flow.test | four-eyes steps |
| Program owner (PO), org owner | po@hff.test | Harvest Forward Foundation; creates the program |
| Team editor / viewer | po.editor@hff.test / po.viewer@hff.test | permission checks |
| Internal coaches (reviewers) | rev.a@hff.test, rev.b@hff.test | Round 2 reviewers |
| External coach C | rev.c@flow.test | paid reviewer, site visit officer |
| External coach D | rev.d@flow.test | declines |
| Other organization's PO | po@othercorp.test | tenant isolation |
| Applicants APP-001 … APP-010 | applicant01@flow.test … applicant10@flow.test | APP-001 (GreenLeaf Agritech) is the hero who goes all the way |
| Suppliers | supplier1@flow.test, supplier2@flow.test | M-Pesa paybill / till |

Magic phone numbers for M-Pesa prompts: `254700000001` succeeds, `254700000002` fails.

## What to open per stage

Restore the snapshot of the stage **before** the one you test (`restore S5` to test S6), sign in as the actor and follow
the steps in `docs/qa/UI_MANUAL_CHECKLIST.md` (screen names come from the `ui:` hints in the spec). Expected results
for every step are in `docs/qa/FLOW_TEST_PLAN.md`.

| Stage | Date (flow clock) | Actor | Screens |
|---|---|---|---|
| S1 Commercial onboarding | D-8 … D-1 | visitor, admin1/admin2, po | public "request a proposal" form, commercial console (leads, calculator, proposal, approvals, contract), public proposal link, Billing & AI usage |
| S2 Program setup | D0 | po | Programs › New program (wizard), rounds, questions, reviewers, wallets, publish |
| S3 Applicants apply | D+7 … D+8 | applicants | Programs › Discover › Apply, match score preview, My applications |
| S4 Round 1 decisions, Round 2 submissions | D+38 … D+71 | po, applicants | Applications list, accept/reject, Round 2 form |
| S5 Round 2 review | D+71 … D+101 | coaches, po | Coach dashboard › Applications, AI report panel (findings), scoring |
| S6 Finalize and coach payments | D+131 | po, coach C | Round › Finalize, Orders › Pay |
| S7 Funding setup | D+140 | po, applicants | Deal room › Funding setup (milestones, suppliers, pre-agreements, submit, activate) |
| S8 Escrow and MPRV | D+140 | po, applicant01 | Deal room › Fund escrow, Milestone › MPRV |
| S9 Fund release | D+140 … | po, supplier | Milestone › Release funds, supplier confirm link |
| S10 Completion | D+160 | applicant01, po | Milestone › Report completion, Approve / Reject |
| S11 Monitoring | D+165 … D+210 | po, applicant01, coach C | Deal room › Monitoring (checkpoints, submissions, site visit) |
| S12 Analytics | D+262 | po | Monitoring › Analytics, Program analytics, Close monitoring |
| S13 AI-only program and credits | D+263 … D+270 | po, applicants, admin1 | AI review panel, Billing & AI usage (continuation request, bundle) |
| S13M Commercial reports and controls | D+271 | admin1, po | staff console reports, Billing & AI usage › Controls, renewal draft |
| S13V Assignment variants | D+272 … D+276 | po, coaches | Round › Reviewers (manual, round-robin) |
| S14 Cross-cutting | after S13V | po, po_other | Supplier directory (script and formula text shows as text), Billing & AI usage for OtherCorp |

## When something fails

1. Read the step in the report: expected vs actual and the response body.
2. If it is a known bug the step shows KNOWN and links a finding id; nothing to do.
3. A new FAIL: check the code and `docs/qa/DECISIONS.md`; if the product is wrong, add a finding in
   `docs/qa/findings/<stage>.md`, set `finding: F-NNN` on the step, run `php artisan flow:findings --env=flow`.
   Never change the expected value to make it pass.
