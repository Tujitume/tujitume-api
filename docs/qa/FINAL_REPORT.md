# Program module flow test: final report

Date: 7 Dec 2026. Scope: the whole program lifecycle (commercial onboarding → program setup → applications → reviews →
awards → funding → payments → completion → monitoring → analytics → credits), as in
`tujitume_program_full_test_builder.md`.

## 1. Result

- **The whole lifecycle runs green.** `flow:reset` + `flow:run --snapshot` gives **866 PASS · 0 FAIL · 96 KNOWN ·
  0 BLOCKED · 14 N/A** (976 steps) in **162 s**.
- **KNOWN** means the step fails exactly as a logged finding describes. It is a product bug to fix, not a test problem.
- **Pest flow suite** (`php artisan test -c phpunit.flow.xml`): **106 tests, 0 failures, 123 s**.
- **The normal suite** (`php artisan test`) does not load the flow suite.
- **87 findings:** 6 Critical, 8 High, 30 Medium, 43 Low. **All 6 Critical findings are now fixed in the working tree**
  (8 Dec 2026, with Test Mode; section 5). The others are still open.
- `flow:verify`: every integrity check is OK.
  - Money adds up: wallets, escrow, disbursements, credits and the ledger.
  - No mail went to a real address and no outside HTTP call was made.
  - All test data is namespaced.
- **Emails:** no real mailbox is needed and none was used. Every email is recorded in the sandbox and checked by the
  steps (`flow:mail` shows them). The real addresses from the screenshot were not used anywhere.

How to run it: `docs/qa/QA_QUICKSTART.md` (ten lines, accounts, what to click per stage).

## 2. Files created

All new files. Nothing here changes product behaviour.

| Group | Files |
|---|---|
| **Harness (dev only)** | **`tests/Flow/`:**<br>• `FlowTestServiceProvider.php` and `routes.php`<br>• `Console/`: 16 `flow:*` commands (reset, run, snapshot, clock, tick, sandbox, sim-lipr, mail, files, status, verify, plan, checklist, postman, findings, coverage)<br>• `Runner/`: the spec runner, HTTP client, matcher, placeholders, report<br>• `Support/`: sandbox guard, FlowClock, FakeLlm, LIPR stub and simulator, mail recorder, fixtures, integrity checks<br>• `Hooks/`: setup steps without an API<br>• `Http/`: sandbox-only simulator routes, protected by a key<br>**Config and env:** `config/flow_test.php`, `.env.flow.example`, `phpunit.flow.xml` |
| **Flow spec (source of truth)** | **`tests/Flow/spec/`:**<br>• `flow.yaml`, `dataset.yaml` (Appendix A data)<br>• `S00`–`S14` stage files<br>• `README.md` (the spec language) |
| **Fixtures** | **`tests/Fixtures/ProgramFlow/files/`:** pitch decks, business plans, MPRV, M&E and bad files. `flow:reset` (S0.1) generates them, so they are git-ignored.<br>**Payloads:** in the spec. |
| **Pest suites** | **`tests/Feature/ProgramFlow/`:**<br>• `GoldenPathTest`, `VariantsTest`, `NegativeCasesTest`, `PermissionMatrixTest`, `TenantIsolationTest`, `IntegrityTest`<br>• helpers: `FlowSuite`, `RouteMatrix`, `TenantSweep` |
| **Docs** | **`docs/qa/` (written by hand):**<br>• `FLOW_TEST_STRATEGY.md`, `QA_QUICKSTART.md`, `DISCOVERY.md` + `discovery/`<br>• `DECISIONS.md`, `QUESTIONS.md`, `findings/S01`–`S14`, `newman.md`, this report<br>**`docs/qa/` (generated):** `FINDINGS.md`, `FLOW_TEST_PLAN.md`, `UI_MANUAL_CHECKLIST.md` (135 screens), `COVERAGE.md`, `postman/` (collection with 1140 requests + environment) |
| **Frontend skeleton** | **`tujitume-frontend/e2e/`:** `playwright.config.js`, `flow.js` (sign-in through the API, console/HTTP error watch), `flow.spec.js`, `README.md`. Nothing is installed (section 8). |

## 3. Product-code seams (the only edits to existing files)

| File | Change |
|---|---|
| `app/Providers/AppServiceProvider.php` | 4 lines: register `Tests\Flow\FlowTestServiceProvider` only when `config('flow_test.enabled')` is true and the class exists. `FLOW_TEST_MODE` is off by default. `tests/` is autoload-dev, so the class is absent in a production build. |
| `phpunit.xml` | Excludes `tests/Feature/ProgramFlow`. The flow suite has its own config with its own sandbox database. |
| `.gitignore` | Sandbox state, reports, snapshots and generated fixtures. |

The provider refuses to start in these cases:
- in production;
- in an environment that is not allowed;
- on a database name that is not in the allowlist.

No product bug was fixed; each one is logged as a finding.

## 4. Step results

| Stage | What | Time (s) |
|---|---|---|
| S0 | sandbox, staff accounts, fixtures | 1.4 |
| S1 | commercial: request, proposal, four-eyes approval, contract, invoice | 12.1 |
| S2 | program setup: team, rounds, questions, coaches, wallet | 21.3 |
| S3 | ten applicants apply | 14.7 |
| S4 | Round 1 decisions | 16.9 |
| S5 | Round 2: AI-assisted review, coaches score | 10.7 |
| S6 | finalize, coach payments | 4.1 |
| S7 | funding setup: plans, suppliers, pre-agreement | 7.2 |
| S8 | escrow, MPRV | 2.4 |
| S9 | releases: supplier, wallet, paybill, till, reversal | 4.1 |
| S10 | completion | 3.3 |
| S11 | monitoring, checkpoints, site visit | 8.8 |
| S12 | analytics | 3.8 |
| S13 | AI-only program, credit limits, bundles, alerts | 30.2 |
| S13M | commercial reports and controls, renewal | 4.4 |
| S13V | manual and round-robin assignment variants | 13.1 |
| S14 | cross-cutting: uncontracted AI, tenant holes, unsafe text | 2.3 |

**N/A steps (14).** Each one has its reason in the spec:

| Step | Reason |
|---|---|
| NEG-5d | Custom fields were removed, so there is no field limit. |
| NEG-9d | The privacy publish check is commented out (F-215). |
| NEG-11c | Round 2 exists in this flow. |
| S8.4c | No project-manager account is in the dataset. |
| S10.4 | Nothing ever sets a program to completed (F-1001). |
| E-6a2, E-6c, E-6d | The fake provider reports zero cost, and these classes cannot be reached over HTTP. |
| S13.8j | No percentage-split call exists (F-1304). |
| S13.8m | Finalize does not read the assignment method. |
| S14.3 | CSV exports are built in the browser. |
| S14.4 | The runner sends one request at a time, so parallel requests are not tested. |
| S14.5 | A 200-application load needs an approved generator. |
| S14.6 | Imports are switched off and there is no knowledge layer. |

**Negative and edge cases.** NEG-1 … NEG-28 and E-1 … E-7 are all in the spec, and `NegativeCasesTest` checks that
each one exists and behaves as designed or as its finding says. Permission (`PERM-*`) and isolation (`ISO-*`) steps
run in every stage.

## 5. Findings

The full list with steps to reproduce, expected, actual and evidence is in `docs/qa/FINDINGS.md`. Severity mapping:

| Spec severity | Used here |
|---|---|
| S1 | Critical |
| S2 | High |
| S3 | Medium |
| S4 | Low |

| Severity | Count |
|---|---|
| Critical | 6 |
| High | 8 |
| Medium | 30 |
| Low | 43 |

By category: 41 BUG, 36 SPEC-GAP, 6 SECURITY, 3 DOC-MISMATCH, 1 TEST-ISSUE.

**Critical (all fixed in the working tree, 8 Dec 2026; tests in `tests/Feature/Programs/CriticalFixesTest.php` and `TestDataGeneratorTest.php`, and the flow steps now pass):**

| Id | Problem | Status |
|---|---|---|
| F-001 | Any signed-in user can hide or show any program. | fixed |
| F-1402 | Any signed-in user can read every application of any round: contact details, revenue, scores and review notes. | fixed |
| F-1404 | Anyone signed in can read the supplier bank and M-Pesa details of any milestone. | fixed |
| F-1407 | Any signed-in user can add generated applications to any program, in production too. The generated PDFs are written to `public/`. | fixed (Test Mode only, program team only) |
| F-214 | Paying into the program wallet directly never credits it. | fixed |
| F-900 | Paybill and till payouts never release the milestone. | fixed |

**High:**

| Id | Problem |
|---|---|
| F-211 | Assigning the same external coach twice gives a 500. |
| F-212 | A coach cannot decline an assignment (500), and the data is left half-changed. |
| F-302 | An applicant's round history shows other applicants' answers and documents. |
| F-303 | An applicant can apply twice to the same program. This comes from the uncommitted change in `ProgramApplicationController.php:441-445`, where the 409 check is commented out; the committed code returns 409. |
| F-500 | Round 2 applications are never given to coaches who accepted before they arrived. |
| F-800 | An MPRV can be submitted before the plan is activated. |
| F-801 | An agreed MPRV counts as approved, so later milestones skip their MPRV. |
| F-902 | A reversal does not give the money back to the program wallet. |

## 6. Time budgets (measured 7 Dec 2026, Windows laptop, PHP 8.5, SQLite)

| Budget | Limit | Measured |
|---|---|---|
| Backend golden path S0–S12 | ≤ 5 min | **111 s** (whole run including variants: 162 s) |
| Each variant / extra stage | ≤ 3 min | **S13 30 s, S13M 4 s, S13V 13 s, S14 2 s** |
| Restore any stage snapshot | ≤ 60 s | **0.2 s** (0.9 s with command start) |
| Sandbox reset | — | 4 s |
| Pest flow suite | — | 123 s |
| UI smoke per stage | ≤ 3 min | not measured: Playwright is not installed (section 8) |
| Full UI suite | ≤ 25 min | not measured: same reason |
| Manual UI checklist | ≤ 90 min | sized for it (135 screens, grouped by stage snapshot) |

## 7. Coverage

`docs/qa/COVERAGE.md` lists every route of the program, milestone-verification and commercial route files (370 routes),
with the steps that call it or NOT-COVERED and the reason.

- **153 of 370 routes (41%) are called by a flow step.**
- **Every route is also called by a sweep:**
  - as a guest (`PermissionMatrixTest`: 401; 401/419 for the staff console; 403 for unsigned callbacks);
  - for signed-in routes with an id, as another organization using the first organization's ids (`TenantIsolationTest`). The sweep found F-1402, F-1404, F-1405, F-1406 and F-1407.
- **The 217 routes without a flow step, by reason:**

| Reason | Routes |
|---|---|
| Not in the designed flow; covered by the sweeps only | 121 |
| Staff console screens outside the designed flow | 44 |
| Broken or unsafe routes, logged (mostly F-1405: resource routes with no method or an empty method) | 24 |
| Imports are switched off | 19 |
| Custom email templates | 6 |
| Deal-room documents | 3 |

Appendix A values: each one is checked by a step, or its step is KNOWN with a finding.

## 8. Questions and decisions

- **Questions:** `docs/qa/QUESTIONS.md` has every question with the answer found in the code and the choice made.
  The business should confirm these three:

| Question | Answer found in the code |
|---|---|
| Q-ALERTS: credit alert rules after a bundle | Each threshold fires once per quarter, and a bundle sends no new alert. |
| Q-CURRENCY | Coach fees are labelled KES even when the design says USD. |
| Q-E2E-TOOL | Approve installing Playwright. |

- **Decisions:** `docs/qa/DECISIONS.md` has 34 entries:
  - sandbox choices (SQLite snapshots, local only, recorded mail, fixed FX, fake AI);
  - setup hooks;
  - expected values.

- **Workarounds (W-01 … W-09):** each one lets the flow continue past a logged bug, for example:

| Workaround | What it does | For |
|---|---|---|
| W-01 | Funds the wallet through the organization transfer (retired: F-214 fixed) | F-214 |
| W-02 | Re-accepts the coaches | F-500 |
| W-09 | Deletes the extra applications that should have been refused | F-303, F-304, F-305 |

## 9. Human actions

1. **Commit the new files.** I did not commit, push or run migrations.
   - New: `tests/Flow/`, `tests/Feature/ProgramFlow/`, `docs/qa/`, `config/flow_test.php`, `.env.flow.example`, `phpunit.flow.xml`.
   - Edited: `app/Providers/AppServiceProvider.php`, `phpunit.xml`, `.gitignore`.
   - Frontend: `tujitume-frontend/e2e/`.
2. **Do not commit the commented-out duplicate check.** It is in `ProgramApplicationController.php:441-445` (F-303), part of an earlier uncommitted change in the working tree.
3. **The Critical findings are fixed** (F-001, F-1402, F-1404, F-1407, F-214, F-900). Next: the High findings.
   - After a fix, run the stage. The KNOWN step turns PASS and the report says "did not reproduce".
   - Then remove `finding:` from the step and run `flow:findings`.
4. **Frontend end-to-end (needs approval):**
   - Install Playwright: `npm i -D @playwright/test` and `npx playwright install chromium`, in `tujitume-frontend`.
   - No new attributes are needed: the screens already carry `data-qa` attributes (about 3,400 in `src`), and form
     fields add `data-qa-state` / `data-qa-valid`. Point Playwright at them (`use: { testIdAttribute: 'data-qa' }`).
   - Until then, use `UI_MANUAL_CHECKLIST.md` with the stage snapshots.
5. **Newman:** not a dependency. `npx newman` downloads it on first use; run it only if the team agrees.
6. **What you need installed and enabled:**
   - Docker/Mailpit: not needed, because mail is recorded in the sandbox.
   - Node: needed only for the frontend and Newman.
   - PHP 8.2+ with SQLite.
   - `FLOW_TEST_MODE=true` only in `.env.flow`; never set it in production.
   - For Postman: set `FLOW_TEST_KEY` in `.env.flow`.
7. **Optional CI:** run `php artisan test -c phpunit.flow.xml` on a runner with PHP 8.2+ and SQLite.
