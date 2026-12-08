# Questions

The task's pre-seeded questions (Appendix B) and the ones that came up while building the flow. For each: what the code
answered, the default the harness took, and whether the business still has to decide. Open business decisions are
also findings (docs/qa/FINDINGS.md).

| Id | Question | What the code does | Default taken | Still open? |
|---|---|---|---|---|
| Q-ROUND1FIN | How does Round 1 become `finalized`, and is finalize blocked for Round 1? | Round 1 decisions are accept / reject per application; finalizing Round 1 is allowed once and a second finalize answers 422 (NEG-15, S4.6). | follow the code | no |
| Q-KNOCKOUT | How are knockout answers sent and what happens on failure? | knockouts are Round 1 questions answered with the application; a "No" sets `knockout_status` failed and the application is not reviewed. A knocked-out applicant can change the answer and continue (F-406). | follow the code | yes: F-406 |
| Q-AWARDEDAMT | What is `awarded_amount` at finalize when milestones do not exist yet? | 0 and no award date at finalize; set to the plan total at activation (F-600, E-4 in S7.8f). | design value kept as KNOWN | yes: F-600 |
| Q-PLANNING / Q-FUNDSTATUS | Planning-mode and funding-setup values | planning mode `locked` (default) or `hybrid`; funding setup not_started → in_progress → awaiting_applicant_revision → awaiting_owner_review → completed; `revision_requested` is never written (S7 notes). | follow the code | no (F-700 for the 500) |
| Q-RELEASE | Per-milestone release route; does escrow count all milestones? | `POST /api/v1/programs/milestones/{milestone}/release-funds` with `type` pay_from_escrow or pay_from_wallet; escrow is funded once for the whole application (`total_amount_requested`) and releases draw from it per milestone. | follow the code | yes: F-900, F-904 |
| Q-CURRENCY | KES program, USD reviewer fees: which currency is each amount? | program amounts are KES; round-review orders are labelled KES and internal coaches are always unpaid (F-210); site-visit fees have no currency input and are paid as KES (F-1100). | follow the code | yes: F-1100, F-210 |
| Q-REVSCORE | May a coach score an application not assigned to them? | no (403, NEG-14g); the program creator may score any application of the round until finalize. | follow the code | no |
| Q-ALERTS | Credit alert semantics after a bundle purchase | each threshold (70/85/100) fires once per contract and quarter; at 96% the 70% and 85% alerts fire together. Buying a bundle sends no new alert; usage counts every allotment of the quarter, so the AI status then shows "74.2% used" (S13 notes). | follow the code | confirm with the business |
| Q-UNCONTRACTED | Organizations without a contract | AI is allowed and metered in shadow (event recorded with no contract, 0 credits) (NEG-3, S14). | allowed + shadow metering | no |
| Q-AIR1 | Does AI run on Round 1? | only if Round 1's review method is AI; the dataset keeps Round 1 manual. | no AI on Round 1 | no |
| Q-PROGDONE | What marks a program `completed`? | nothing sets it; applications become `completed` after monitoring (F-1000, F-1001). | N/A step S10.4 | yes: F-1001 |
| Q-E2E-TOOL | Existing end-to-end tool, or add Playwright? | the frontend has none (no Playwright or Cypress; no `data-testid`, but the screens carry `data-qa` attributes tests can use). | Playwright skeleton in `tujitume-frontend/e2e/`, not installed | yes: approve installing Playwright |
| Q-SNAPSHOT | mysqldump available, database size acceptable? | SQLite file snapshots are used (D-01); MySQL snapshots use mysqldump when configured. | SQLite | no |
| Q-STAGING | Is there a safe shared environment? | not used. | local only (D-02) | no |
| Q-FRONTEND-LOC | Frontend location | `d:\Projects\Tujitume Split\tujitume-frontend` (React 19, Vite); API address in `src/config/env.js`; token in `localStorage.ACCESS_TOKEN` (URL-encoded). | — | no |
| Q-MODULES | Which modules exist? | commercial: present (leads, proposals, contracts, invoices, credits, metering, reports); AI review: present (ai_assisted, ai_only, sweep, credit gate); custom fields: removed (match score from scored questions); reviewer assignment methods: present; reviewer orders and payments: present; escrow, pre-agreements, M&E, analytics: present; import module: present but switched off (`PROGRAM_IMPORTS_ENABLED=false`, not tested); knowledge layer: not found. | test what exists | no |

## Raised while building the flow

| Id | Question | Default taken |
|---|---|---|
| Q-EMAILS | Do the tests need real mailboxes? | no: every email is recorded in the sandbox and checked by the steps (D-05). |
| Q-SCHEDULER | Should the golden path run the scheduler on every simulated day? | no: time jumps move the clock only; S13 runs the commercial tasks that would have run (D-35). |
| Q-LEGACY | The old module name still appears in email link routes and an industry seed row (F-1400). | log it; renaming routes is a frontend + backend change. |
