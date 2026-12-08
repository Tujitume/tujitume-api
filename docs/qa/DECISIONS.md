# Decisions and assumed defaults

Choices made while building the flow harness, so a reviewer can see what was assumed and change it. "Assumed" means a
low-risk default taken without a separate answer (task spec, section 7). Workarounds are steps that let the flow go on
past a logged bug; each one is named in the spec (`…w` steps) and points to its finding.

## Environment and sandbox

| Id | Decision | Why |
|---|---|---|
| D-01 | The sandbox database is a SQLite file (`database/flow.sqlite`; Pest: `database/flow_pest.sqlite`). MySQL works too (`DB_CONNECTION=mysql`, `DB_DATABASE=tujitume_flow`, snapshots with mysqldump). | assumed (Q-SNAPSHOT): no MySQL tools needed, snapshots are file copies (< 1 s, budget 60 s). |
| D-02 | Local machine only; nothing runs against a shared or staging server. | assumed (Q-STAGING). |
| D-03 | Jobs run on the sandbox's own sync connection named `flow`. Under the name `sync` the app starts AI reviews as a background process that sleeps in real time. | determinism. |
| D-04 | Flow clock: D0 = 2027-03-01 09:00 UTC (`FLOW_TEST_D0`); commercial onboarding runs D-8 … D-1. | Appendix A.11 (contract start D-2). |
| D-05 | No real email. Mail goes to a log and is recorded; only `flow.test`, `hff.test`, `othercorp.test` are allowed, anything else is dropped and reported. The real addresses shown at the start of the task were not used anywhere. | rule 1; real mailboxes are not needed to test the flow. |
| D-06 | M-Pesa (LIPR): a local stub (127.0.0.1:8787; Pest 8788) records every request; callbacks are sent by the simulator to the real routes with a real signature. Magic phones `…001` success, `…002` failure. | rule 1. |
| D-07 | AI: every provider is `FakeLlm`; the organization's AI privacy acknowledgment is given through the API (S2.1e). The sandbox has no OCR engine: APP-005's image-only business plan is checked for "read by OCR, or reported as unreadable" (S5.2d). | rule 1; a real OCR read is not covered. |
| D-08 | FX is fixed at 130 KES per USD (container binding and HTTP fake). | determinism. |
| D-09 | The sandbox cache (throttles, AI notifier counters, locks) lives in the state folder and is saved in snapshots; restoring a stage restores it. | a restored stage must behave like the original run. |
| D-10 | Each request runs in a fresh application (like a real server); `--shared-app` is a faster, less realistic option. | realism. |
| D-11 | Users sign in through `POST /api/v1/login`; staff through the real admin login form (with its CSRF token). | real auth. |
| D-12 | Program custom fields no longer exist (F-204): the seven A.3 scoring factors are scored, required Round 1 questions with match points; "registration certificate provided" is a yes/no question plus an optional, unscored upload. These reproduce every A.5 match score. | the code's current model. |
| D-13 | Industry: the seed has no Agriculture (F-200); the flow uses "Development Programs". | data. |
| D-14 | `matcher exists: true` means present and not null; `exists: false` means absent. | a null value must not pass as "set". |
| D-15 | Four-eyes steps in S1 switch `commercial.single_admin` off for their duration and back on after. | production default is single admin. |

## Setup without an API (PHP hooks)

| Id | Hook | Step | Why |
|---|---|---|---|
| D-20 | `Setup::files` | S0 | generates the fixture documents (A.10) when missing. |
| D-21 | `Setup::staff` | S0 | platform staff accounts (admins table) have no sign-up API. |
| D-22 | `ProgramSetup::approveOrganizationKyc` | S2.9e | KYC approval of the organization is a platform-staff action outside the module. |
| D-23 | `ReviewSetup::split / assignee / credits` | S5 | read-only helpers that summarise assignments and credits for the assertions. |
| D-24 | `Payments::signedCallback / supplierConfirmToken` | S6, S9 | build a correctly signed callback URL and the supplier's emailed token, as the app does. |
| D-25 | `CrossCutting::gateDecision` | NEG-3b | an organization reaches AI only through a whole AI round; NEG-3 asks the credit gate directly, as the review pipeline does (read-only). |

## Workarounds (the flow continues past a logged bug)

| Id | Step | Finding | What the workaround does |
|---|---|---|---|
| W-01 | — | F-214 | **Retired (F-214 fixed, 8 Dec 2026).** The direct deposit now credits (S2.9c); the flow still adds the rest (999,000) through the organization wallet, which is the main design path. |
| W-02 | S5.1w | F-500 | coaches' acceptances are reopened (`ReviewSetup::reopenAcceptance`) and they accept again after the Round 2 applications arrive, because distribution only runs on accept. |
| W-03 | NEG-13, NEG-20d | — | the program wallet balance is set low and restored (`ReviewSetup::setProgramWalletBalance`) to test "not enough funds"; there is no withdraw endpoint. |
| W-04 | S7.3b2 | F-701 | the till supplier S2 is given an account reference, which the code requires. |
| W-05 | — | F-900 | **Retired (F-900 fixed, 8 Dec 2026).** Paybill and till payouts now carry the milestone callback; S9.2w was removed. |
| W-06 | S9.1w | F-903 | SQLite only: the escrow payment status is stored in the case MySQL would match. No effect on MySQL. |
| W-07 | S6.2c, S10.3a | F-603 | coach C and applicant APP-001 set up their M-Pesa payout wallet with `POST /api/v1/lipr-onboard` before being paid. |
| W-08 | S12.3 | F-1000 | the PO closes APP-001's monitoring so the application reaches "completed". |
| W-09 | S3.6w, ISO-14dw | F-303, F-304, F-305 | applications NEG-10d, NEG-10e and NEG-10g should not have created are deleted again (F-1407 is fixed: ISO-14d creates none) (`ProgramSetup::removeExtraApplications`); there is no withdraw API, and the program must keep the ten A.5 applicants. |

## Expected values

| Id | Decision |
|---|---|
| D-30 | Where the design and the code differ, the design value stays in the step with `finding:`; a "today" step asserts the code's value. Code-derived numbers are used only where the dataset assumption itself was wrong (recorded in the finding's notes). |
| D-31 | Round 1 has no AI review (Q-AIR1); Round 2 is AI-assisted in the golden path. |
| D-32 | The PO is the program creator; several M&E and completion actions accept only the creator (S10, S11, S12 notes). |
| D-33 | E-5: escrow is funded with the application's `total_amount_requested` (950,000), which equals the plan total by the data. |
| D-34 | S8.4c is NOT-APPLICABLE: request-audit needs a project-manager account (user type 3); Appendix A.1 has none. |
| D-35 | Scheduled tasks are not run by the golden path unless a step runs them; time jumps move the clock only. Exception: the pilot price reminders run on their exact days (S4.5r at D+60, S5.4r at D+76, D+80, D+83). S13.0 catches the other commercial daily tasks up once, at D+263 (expired allotments, three pilot invoices). |
| D-36 | Throttle tests use their own client IP per step (`ip:`) so they never slow other steps; limiters are cleared on snapshot restore unless a step says `keep_rate_limits`. |
| D-37 | Staff extend the contract end to 2028-05-27 through the real API (S13.0h) so the flow can continue past the pilot. This opens the current quarter's 300 credits and invoices at the normal 1,500. |
| D-38 | A staff credit adjustment of −268 (S13) leaves 32 credits, so the AI-only round runs out of credits on its second review as the design's numbers expect; −142 and +142 goodwill set up and undo the later credit checks. |
| D-39 | E-6 uses one scripted provider error on APP-001 (`Commercial::armAiError`; there is no API for a provider failure). E-6c (`retry`) and E-6d (`internal_test`) are NOT-APPLICABLE: the API cannot reach them. |
| D-40 | Variant timeline: the AI-only program runs D+263 to D+270, the commercial checks D+271, the assignment variants D+272 to D+276. |
| D-41 | The assignment variants (S13V) use Round 1 only: new-application routing happens only when someone applies. |
| D-42 | Variants are separate programs inside the same run (FLOW-AIO, FLOW-MAN, FLOW-RR), not separate runs: each starts from the golden path's accounts and organization. |
