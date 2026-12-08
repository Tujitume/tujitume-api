# Program lifecycle: flow test strategy

How the team tests the whole program module (commercial onboarding → program setup → applications → reviews → awards →
funding → payments → completion → monitoring → analytics → credits) quickly and the same way every time, before
customers use it.

## 1. One spec drives everything

`tests/Flow/spec/*.yaml` is the single source of truth: every step has an actor, a real API request, the expected
status, response fields, database rows, emails and the screen a tester would use. `dataset.yaml` holds the Appendix A
data (accounts, ten applicants, scores, milestones, checkpoints). Everything else is generated from or driven by it:

| Tool | Command | What it is for |
|---|---|---|
| Flow runner | `php artisan flow:run --env=flow` | runs the whole lifecycle through the real HTTP stack; PASS / FAIL / KNOWN / BLOCKED / N/A per step; report in `storage/flow-reports/` |
| Stage snapshots | `flow:snapshot save/restore Sx` | jump to any stage in under a second (database, files, refs, clock, mail, cache) |
| Pest suites | `php artisan test -c phpunit.flow.xml` | the same spec as CI-style tests: golden path, applicant journeys, negative and edge cases, permission matrix, tenant isolation, integrity, time budgets |
| Test plan | `flow:plan` → `docs/qa/FLOW_TEST_PLAN.md` | every step in plain words with the expected result |
| Manual UI checklist | `flow:checklist` → `docs/qa/UI_MANUAL_CHECKLIST.md` | what to click per stage, from the `ui:` hints |
| Postman / Newman | `flow:postman` → `docs/qa/postman/` | the API steps as a collection; see `docs/qa/newman.md` |
| Findings | `flow:findings` → `docs/qa/FINDINGS.md` | every mismatch between design and code, merged from `docs/qa/findings/` |
| Integrity | `flow:verify` | money adds up, nothing left the machine, test data is namespaced, no orphans |
| Route coverage | `flow:coverage` → `docs/qa/COVERAGE.md` | every program and commercial route with the steps that call it, or NOT-COVERED with the reason |

## 2. The sandbox (safe by construction)

- **Off by default.** `FLOW_TEST_MODE=true` is needed; the provider refuses to start in production, in an environment
  not in `allowed_envs`, or on a database not in `allowed_databases` (`config/flow_test.php`). The harness lives in
  `tests/Flow` (autoload-dev), so a production build does not contain it.
- **Own data.** SQLite `database/flow.sqlite` for QA; `database/flow_pest.sqlite` and separate folders for Pest, so the
  two never collide. Test data only uses `@flow.test`, `@hff.test`, `@othercorp.test`, titles starting `FLOW |`.
- **Nothing real is called.**
  - LIPR / M-Pesa: a local stub records every request and answers "accepted"; callbacks are sent by the simulator
    (`do: lipr.callback`, `flow:sim-lipr`) to the real, signed callback URLs. Magic phones: `…001` success, `…002` failure.
  - AI: every provider is `FakeLlm` (A.7 scores by business name, verbatim quotes, one fabricated quote for APP-003,
    invalid JSON once for APP-004, errors on demand). Token counts are reported, so credits are metered as in production.
  - Mail: written to a log and recorded (`flow:mail`); only the test domains are allowed, anything else is dropped and
    reported by `flow:verify`.
  - Storage: "s3" is a local folder with signed, expiring links. FX is fixed at 130 KES per USD. Captcha off.
- **Clock.** `FlowClock` sets "now" for the API, commands and jobs. D0 = 2027-03-01 09:00; steps move it with
  `at: "D+131 10:00"`. QA moves it with `flow:clock` and runs due jobs with `flow:tick`.
- **Queue.** Jobs run inside the request on the `flow` sync connection, so AI reviews and payments finish within the
  step that starts them. Results are deterministic.

## 3. How a step is judged

| Result | Meaning | Action |
|---|---|---|
| PASS | the product does what the design says | none |
| KNOWN | the step fails exactly as a logged finding says (`finding: F-NNN`) | fix the product later; the step turns PASS by itself (the report then says "did not reproduce") |
| FAIL | unexpected difference | investigate: product bug → new finding; wrong expectation (dataset assumption) → fix the spec and say why |
| BLOCKED | a value it needs was never captured (an earlier step failed) | fix the earlier step |
| N/A | the feature does not exist; the reason is in the spec | none |

Design versus code: the design expectation stays in the spec with its finding; a "today" step next to it asserts what
the code does now, and a short workaround step (`…w`) is added only when the flow cannot continue otherwise. Assertions
are never weakened to make a step pass. Every workaround is listed in `docs/qa/DECISIONS.md`.

## 4. Coverage

- **Lifecycle:** stages S0–S14, one golden path (AI-assisted review) for ten applicants; the AI-only program with the
  credit limits (S13); commercial reports and controls (S13M); assignment variants (S13V); cross-cutting checks (S14:
  uncontracted AI, tenant holes, unsafe text). Spec section 5 steps, NEG-1 … NEG-24, E-1 … E-7.
- **Permissions and isolation:** `PERM-*` and `ISO-*` steps in every stage (team viewer, editor, applicant, another
  organization); `PermissionMatrixTest` calls every program and commercial route as a guest; `TenantIsolationTest` calls
  every route that takes an id as the other organization's PO with HFF's ids (holes already logged are listed in
  `TenantSweep::KNOWN` and reported, like KNOWN steps). `docs/qa/COVERAGE.md` maps every route to its steps.
- **Money:** escrow, supplier payouts, wallet payouts with fees, reversals, coach payments, credit reservations, bundles
  and invoices, checked against the database after every payment and by `flow:verify`.
- **Not covered automatically:** the frontend (manual checklist + Playwright skeleton, see section 6), real M-Pesa, real
  AI providers, real email delivery, OCR on scanned PDFs (no Tesseract in the sandbox), the import module (switched off).

## 5. Time budgets

| What | Budget | How it is measured |
|---|---|---|
| Backend golden path S0–S12 | ≤ 5 min | `flow:run` total; `GoldenPathTest` "Time budget" |
| Each variant / extra stage (S13, S13M, S13V) | ≤ 3 min | per-stage time in the report |
| Restore any snapshot | ≤ 60 s | `flow:snapshot restore` prints the time (SQLite: under 1 s) |
| Manual UI checklist | ≤ 90 min | the checklist is sized for it |

Measured on 7 Dec 2026 (Windows laptop, PHP 8.5, SQLite), `flow:reset` + `flow:run --snapshot`: reset 4 s; golden path
S0–S12 111 s; S13 30 s, S13M 4 s, S13V 13 s, S14 2 s; whole run 162 s (866 PASS, 96 KNOWN, 14 N/A, 0 FAIL, 0 BLOCKED);
snapshot restore 0.2 s (0.9 s including the command start). Pest flow suite (`phpunit.flow.xml`): 106 tests, 0 failures,
123 s. Each run's values are in its report
(`storage/flow-reports/*.md`, "Stage times").

## 6. Frontend

The frontend (`tujitume-frontend`, React 19 + Vite) has no end-to-end tool. It has no `data-testid` attributes, but its
screens already carry `data-qa` attributes (about 3,400), and form fields add `data-qa-state` and `data-qa-valid`, so
tests can select them without product changes (Playwright: `testIdAttribute: 'data-qa'`). The approach, agreed before
adding any dependency:

1. Manual checklist per stage (`docs/qa/UI_MANUAL_CHECKLIST.md`), starting from the stage snapshot.
2. A Playwright skeleton in `tujitume-frontend/e2e/` (not installed): signs in through the API, stores the token where
   the app keeps it (`localStorage.ACCESS_TOKEN`, URL-encoded), starts each spec from a snapshot, fails on console
   errors and unexpected 4xx/5xx. Installing Playwright is a dependency change and needs the team's approval; the
   `data-qa` attributes are already there.

## 7. Daily use

- Before a release: `php artisan flow:run --env=flow --snapshot` (about 3 minutes) and `php artisan flow:verify --env=flow`.
- After changing one area: run its stages only (`--from=S7 --to=S9`); in Pest `FLOW_FROM=S7 FLOW_TO=S9`, and
  `FLOW_ONLY=S14,NEG-3` to run only some steps.
- A developer fixing a finding: run the stage, see the KNOWN step turn PASS ("did not reproduce"), remove `finding:`
  from the step, delete or close the finding, regenerate `flow:findings`.
- CI (optional): `php artisan test -c phpunit.flow.xml` on a runner with PHP 8.2+ and SQLite; the normal
  `php artisan test` never runs this suite.
