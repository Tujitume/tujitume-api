# Phase 3 report: Cohort Management

Module key `cohorts`, catalog module `cohorts`, code in `app/Modules/Cohorts`, migration
`2026_12_23_200001_create_cohorts_tables.php` (tables `cohorts`, `cohort_members`), frontend namespace `cohorts`.
Design: `PHASE3_DESIGN.md`. Decisions: D-047 to D-053 in `DECISIONS.md`. API docs:
`documentation/frontend/api/v1/programs/cohorts/`.

While the module is off for an organization, every cohorts route answers 404, cohort-scoped roles reach nothing,
the sidebar items and the Awardees | Cohorts tabs are hidden, and the deal room looks as before (only the renamed
labels differ).

## What was built, and how it works

### 1. Cohorts per program
- A cohort belongs to one program: name (unique in the program), description, status (`draft`, `active`,
  `completed`, `archived`), start and end dates, capacity (empty means no limit).
- `GET cohorts/programs` feeds the program picker (each program says `can_create`). `GET cohorts?program_id=`
  lists cohorts with totals (by status, current participants, approved businesses in no cohort yet).
- Archive is final: every participant leaves ("Cohort archived") and is told; the cohort stays read only.
  Delete is a soft delete: participants leave, and the roles given for that cohort are taken away.
- Errors are codes: `duplicate_name`, `invalid_dates`, `capacity_too_low`, `cohort_archived`.
- Example: Amina picks "Youth Agri Fund 2027", clicks New cohort, types "Nakuru intake", 1 Feb to 30 Jun 2027,
  capacity 30. The cohort opens on its own page as a draft.

### 2. Participants
- Who can join: applications of the cohort's program that are approved, awarded, in monitoring or completed, and
  in no other cohort of that program (D-047). `GET …/candidates` lists them.
- Add one or many (`POST …/members`, up to 200 at once). Each one the server cannot add comes back in `skipped`
  with a reason (`not_eligible`, `already_member`, `in_another_cohort`, `not_found`). Capacity is checked under a
  lock (`cohort_full` with `seats_left`). Only draft and active cohorts take people (`cohort_closed`).
- Remove needs a reason (3 to 500 characters). The reason stays for the team and is never shown to the
  participant (D-053).
- Move goes to an open cohort of the same program with a free seat; the old row stays as history.
- The members list shows the business, the participant, application and funding setup status, joined or left
  dates, and the deal room workspace link data (`workspace.available`, `application_id`).
- Export (`GET …/export`, up to 5000 rows, no emails) is audited as `cohort_exported`.
- Example: Amina ticks Maji Safi and Kilimo Bora and clicks "Add 2 participants". Maji Safi joins; Kilimo Bora
  is already in another cohort of the program, so the screen says so and adds only one.

### 3. Cohort staff (engine cohort scope, Q-02)
- A team member gets one of the organization's custom roles with `scope_type: cohorts` (system roles stay
  organization-wide, `system_role`). The Staff tab gives and takes it; the Team page lists it as "For 1 cohort:
  Nakuru intake" (changed from the cohort's Staff tab only).
- Engine changes: `AccessEngine::can` reaches a record through its cohorts (the cohort, its member rows, the
  members' applications and their records); the cohort's program for `*.view` only; `scopeOf`, `holds` and the
  browser copy know cohorts. `programIds`, `teamProgramIds` and `onTeamOf` are unchanged, so program-wide lists
  never open to a cohort role (D-050). `BrowserAccess` now sends a `cohorts` map.
- Safeguards: no self-escalation (a role is given only with permissions the giver holds for that cohort), no
  change to your own access, owner and Super Admin protection, cohorts of another organization → `not_found`.
- While the module is off, cohort assignments stay stored but reach nothing, and new ones are refused (D-051).
- Example: Amina gives Otieno the custom role "Facilitator" (`cohorts.view` and `funding.view`, scope "Where the
  role is given") for Nakuru intake. Otieno sees that cohort, its participants and their deal rooms read only,
  and no other cohort or program list.

### 4. Participant view: My cohorts
- `GET my/cohorts`: the person's own cohorts, current first, with dates, organization, staff by name and role
  only (no emails) and `workspace.available` (their own deal room once awarded).
- Example: Grace opens My cohorts: Nakuru intake, 01/02/2027 to 30/06/2027, team "Otieno Kamau, Facilitator", and
  "Open my deal room".

### 5. Audit and notifications
- Audit (old and new values): `cohort_created`, `cohort_updated`, `cohort_archived`, `cohort_deleted`,
  `cohort_member_added`, `cohort_member_removed`, `cohort_member_moved`, plus `cohort_exported`. Labels are in
  the audit log screen (en, sw).
- Participants who are added, moved or removed, and staff given a cohort role, get an in-app notice and an email
  (queued job `SendCohortNotices`, links `dashboard.entrepreneur.cohorts` and `dashboard.programOrg.cohorts`).
  A business without an account is not told.
- `CohortMembershipChanged` (joined or left) is dispatched after commit for other modules (groups, library,
  surveys, calendar).

### 6. Label renames (visible text only)
- "Program Dealroom" → "Cohort Management" (Swahili "Usimamizi wa Makundi"): sidebar, page title, search
  catalog, Amari sections and guides, API notices and emails.
- "Funding Setup" → "Funding and Mentorship Setup" ("Mipangilio ya Ufadhili na Ushauri").
- Routes, route names, i18n keys, tables and API fields keep their names. The participant's own "Programs Deal
  Room" keeps its name (D-052). No e2e test pointed at the dealroom sidebar `data-qa`.

## Frontend
- `src/api/cohorts`, `src/store/cohorts`; pages `src/pages/dashboard/program-org/cohorts/` (list, form, detail
  with Participants and Staff tabs, add, remove, move, export) and `src/pages/dashboard/entrepreneur/cohorts/`.
- Routes `/dashboard/:org/cohorts`, `/dashboard/:org/cohorts/:cohortId`, `/dashboard/entrepreneur/cohorts`
  (`dashboard.programOrg.cohorts`, `dashboard.programOrg.cohortDetail`, `dashboard.entrepreneur.cohorts`).
- Guards: `RequireModule module="cohorts"`; sidebar items `nav-cohorts` (Programs) and My cohorts
  (`audience: true`); the Awardees | Cohorts tabs on Cohort Management.
- i18n `modules/cohorts.json` in English and Swahili; Amari sections `cohorts.list`, `cohorts.detail`,
  `cohorts.mine`, and the Cohorts tab in `dealroom.overview`.

## Tests
- API (Pest, in-memory SQLite): `tests/Feature/Cohorts/` CohortApiTest 9, CohortMembershipTest 7,
  CohortScopeTest 6 = 22 tests, 349 assertions. Phase 1 Access tests (including RouteRegressionTest) and the
  Programs tests stay green. Full API suite (one pest process per file): 1743 tests passed, 0 failed; only the
  ProgramFlow files fail, as they always do outside their own config (`phpunit.flow.xml`). PHP 8.1 run of the
  Cohorts and Access assignment tests: 34 passed.
- Frontend (vitest): `tests/flows/cohorts.test.jsx`, 12 tests (list, create, view-only, add with skipped, remove
  with reason, give staff with a role the giver lacks greyed out, not found, tabs, sidebar, Team page cohort role,
  My cohorts, empty). The whole flow suite: 19 files, 117 tests passed.
- Checks on my files: eslint, hard-coded text, currency, locale parity, architecture, links, url-state,
  imports, behavior, notification links: clean. Remaining failures in `check:navigation`,
  `check:design-system` and `check:pure` are in other modules' files (library, surveys, calendar, my-sessions).
  `tests/flows/calendar.test.jsx` (another module, in progress) has 2 failing tests in its own date range.

## Open items
- The integrator must run `npm run amari:index` and `npm run amari:review -- cohorts.list cohorts.detail
  cohorts.mine dealroom.overview` plus the renamed sections. Until `amari:index` runs, `amari:guides:check`
  reports "Programs → Cohort Management is not a sidebar path" (the generated menus still say Program Dealroom).
- `scripts/notification-link-routes.json` got my two names by hand; it is out of date for other modules too and
  should be regenerated (`php artisan notifications:link-routes --json`).
- Notices are sent by a queued job: the server needs its queue worker running (`QUEUE_CONNECTION=database`).
- Notices and API messages are in English, like the API's other notices.
- `php artisan migrate` on the server for `2026_12_23_200001_create_cohorts_tables.php`.

## Needs a decision
- **Gate 3, `ProgramAccess::canViewApplication`**: it now also lets a cohort-scoped role open a member's deal
  room, checked with the current route's permission (approved in Q-02; active only with the engine on, the module
  on and a cohort role). Please confirm this reach before switching the module on for a customer.
- The participant's "Programs Deal Room" was not renamed (D-052). Say if it should be.
- API error texts that say "Funding setup is completed…" and the admin video guide topic "Funding setup" were left
  as they are (not page labels). Say if they should follow the rename.
