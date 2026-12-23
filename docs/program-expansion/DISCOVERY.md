# Program expansion: Discovery (Gate 1)

Status: discovery done. Nothing is built. Questions are in [QUESTIONS.md](QUESTIONS.md). The permission matrix is in
[PERMISSION_MATRIX.md](PERMISSION_MATRIX.md), with every route in [ROUTE_PERMISSIONS.md](ROUTE_PERMISSIONS.md).
Assumptions are in [DECISIONS.md](DECISIONS.md).

How this was done: I read the guide in full; dumped all 894 API routes and read the access checks of the 400 that the
program organization uses; read the program, team, audit, notification, wallet and file code. Three read-only helpers
mapped the program workflows, the messaging/events/files side and the frontend. I confirmed their key findings in the
source myself.

## 0. Urgent findings (not part of this work)

The program module already has security problems. The worst:

- **S-01, critical:** `POST /api/v1/programs/program-milestone-release-bulk` releases money with no permission check.
  Any signed-in user reaches it.
- **S-15:** `GET /api/clear` is public and clears the caches (which also resets rate limits).
- **S-02, S-07, S-08:** anyone signed in can overwrite platform program metadata, read any application through
  bookmarks, and change any event.
- **S-25:** every Business Coach, external ones included, can open all of the organization's applications and
  funding data, not only their assigned work. Confirmed with a test.
- **S-04:** removing one Business Coach from a round removes all of them.

The full list (25 items) is in PERMISSION_MATRIX.md section 8. After your approval (Q-22), the eight above were fixed
in a separate batch before Phase 1 ([SECURITY_FIXES.md](SECURITY_FIXES.md)). The rest go in with the phase that
touches them.

## 1. What exists, against the guide

| Guide section | What exists today | What is missing | Plan: reuse and extend |
|---|---|---|---|
| 1. Access management | 4 fixed roles (Super Admin, Editor, Viewer, Business Coach). Invite with a 7-day link, resend, deactivate (signs the person out), reactivate, remove. Membership changes are audited. Sign-ins are in the audit log; devices have `last_seen_at`. | Custom roles, action permissions, scopes, more than one role per person (`UNIQUE(organization_id, user_id)`), departments, job titles, staff numbers, reporting manager, offboarding without deleting the account, work transfer, last login on the team page, "last Super Admin" guard | One engine on top of the existing tables. The membership row keeps the base role; extra roles and scopes go in new tables. System roles copy today's access (PERMISSION_MATRIX.md section 4). |
| 2. Delegation | Nothing | All of it | New module on the engine (scopes, approval steps, pending tasks). Phase 9. |
| 3. Approval templates | About 15 hard-coded approval flows: funding plan, agreements, milestone checks, completions, releases, coach work, site visits, monitoring submissions, round documents, round decisions. No amount thresholds, no second approver. The wallet withdrawal has an emailed code. A pending-task inbox exists (`PendingTasks`, auto-discovered scenarios). | A reusable engine: steps, approver roles, quorum, deadlines, escalation, versions | Engine first, then one adapter per flow. First adapter: funding release with an amount threshold (Q-04). Decisions show in the existing pending-task inbox. |
| 4. Round activities | A round is a question form plus required documents plus scoring. 27 question types. Monitoring checkpoints have a "meeting" type. Meetings are one-to-one and virtual. Events are public listings with no program link. | Round activity type, sessions with venue/link/capacity, trainer, materials, attendance, reminders, Google Calendar | Add `activity_type` to rounds (default "application form", so existing rounds are unchanged). Sessions and attendance live in the calendar module. The question engine powers scorecards and feedback forms. |
| 5. Trainers and providers | Service providers (user type 3) linked to an organization (`organization_providers`); external reviewers (type 6); coach work orders with fees; a provider work list | Trainer profile, topics, availability, sessions, materials, ratings, contracts | Extend `providers`. A trainer is a role on an existing account; no new user type (Q-03, Q-05). Phase 5. |
| 6. Cohort Management | The "Program Dealroom" is one workspace per awarded application (funding setup, checks, final approval, monitoring). There is no cohort entity anywhere. | A cohort (a group of participants), membership, cohort staff, cohort scope | Rename the deal room to Cohort Management (labels only; routes keep working) and add a small cohort entity (Q-01, Q-02). Phase 3. |
| 7. Library | Files live in each workflow: deal room documents, round documents, monitoring submission files, application files. Application files are streamed with checks; S3 links last 45 minutes. | A central library, audiences, versions, required reading, analytics, virus scanning | New module. Downloads go through a checked controller and short-lived signed links. Virus scanning needs a scanner (none exists; Q-17). Phase 6. |
| 8. Group messaging | One-to-one messages only (`messages` table), typing signals on private channels, read = `is_new`. No attachments or threads. | Groups, channels, attachments, threads, mentions, pins, moderation, retention | New module beside one-to-one messages, built like the milestone agreement comments (which already have read tracking). Channel access follows the engine: leaving a cohort removes the channel. Phase 7. |
| 9. Surveys | None. The question engine is reusable. | Templates, triggers, anonymity, reminders, analytics | New module on the question engine. Phase 8. |
| 10. Calendar and attendance | Events (venue or virtual), meetings with RSVP, office hours | Calendars per organization, program and cohort; conflicts; reminders; attendance; check-in | New module. Calendar files (.ics) and email invites first; Google Calendar sync later behind its own flag (Q-18). Phase 4. |
| 11. Mentorship | Not built, and out of scope | | Only the label "Funding Setup" changes to "Funding and Mentorship Setup" (D-005). |
| 12. Audit and governance | `OrganizationAudit`: a global model listener records old and new values, actor, role, IP, device and the program/application story. Owner and Super Admins read it, with filters and export. | Approval verbs (approve/reject with reason), acting-for, session id, jobs and pivot writes, the record's own organization, retention, protection against change | Reuse it. Add named entries for the new actions (role changed, approval decided, file downloaded, delegation...), session id, and a retention setting (Q-06). |

The guide's To-do list maps onto the same table: the Funding Setup label (D-005), round meetings (section 4), the library
(section 7), group messages with files (section 8), the participant survey (section 9), the Cohort Management rename
(section 6), customizable access (section 1), approval templates (section 3), and roles such as Finance Manager
(PERMISSION_MATRIX.md section 5).

## 2. Infrastructure and conventions (what new modules must follow)

- **Versions.** Laravel 10.50, Pest 2. PHP is 8.5 locally, 8.2 in CI and **8.1 on the server**, without bcmath, so new
  code must run on 8.1 (D-003).
- **Infrastructure.**
  - Cache store: file. Redis is recommended in the ops doc but not guaranteed, so the permission cache keeps its
    version number in the database.
  - Queue: sync by default. Scheduler: cron entries exist.
  - Websockets: laravel-websockets with Pusher. Sign-in: Sanctum with an idle timeout. Files: S3.
- **Module pattern** (copy of Commercial):
  - a service provider in `config/app.php` and a config file with an env flag;
  - middleware that answers 404 when the module is off;
  - its own routes file, and per-organization flags in a table.
  - Migrations always run; they are additive.
- **Shared services to reuse:**
  - `ApiResponseResource` for responses; the list contract (`ApiContract`, `ListQuery`) for lists, filters, facets,
    stats and export.
  - `config/status.php` for status colours (a test requires every status there).
  - `PendingTasks` scenarios for the task inbox.
  - `NotificationService` (in-app, broadcast) and `ProgramNotificationService` (emails, deep links).
  - `OrganizationAudit` (add new models to `AUDITED`).
- **New controllers do not extend the base `Controller`:** its constructor makes an outbound currency call.
- **Tests.** SQLite in memory; fixture `Tests\Feature\Programs\ProgramTestCase`. A separate flow suite
  (`phpunit.flow.xml`) builds the end-to-end dataset the browser tests use. It already checks access: a route matrix
  (401 for guests, a reviewed list of public routes), role steps (viewer, editor, applicant, coach) and a sweep that
  calls every route with another organization's ids. Phase 1 extends these instead of starting new ones; they do not
  yet test a coach reading work that is not theirs (S-25).
- **Uploads.** Content checks exist (byte sniffing, image and word spam checks). There is no antivirus.

## 3. The program module (summary)

- **Data.**
  - Programs → rounds → applications; answers, documents and scores belong to an application per round.
  - Awarded applications get milestones, budget items, suppliers, checks, completion reports and disbursements.
  - Monitoring checkpoints and site visits come after.
- **Round life.** Create → set-up steps → publish (checks dates, criteria, coaches) → open/close by time → review →
  decide (by hand, or by rule at finalize) → finalize (moves applicants to the next round, or awards on the last round
  and starts coach payments).
- **Business Coaches.**
  - Three kinds: internal (team members), external (type 6, linked by `organization_id` only), third-party (service
    providers).
  - One coach per application per round.
  - Coach work orders carry fees, paid at finalize.
- **Money.**
  - The organization wallet: Super Admin, emailed code for withdrawals.
  - Program wallets, and releases to SMEs or suppliers through LIPR or Stripe.
- **Program team access.** There is no per-program assignment: every team member sees every program of the
  organization. "Team" means three different things in the code (`owns`, `ownsProgram`, `isReviewer`); see
  PERMISSION_MATRIX.md section 2.
- **Dead code.** 27 routes answer 500 or do nothing, and `KnockoutQuestionController` is not routed. They are listed in
  ROUTE_PERMISSIONS.md.

## 4. Frontend (`tujitume-frontend`)

- **Stack.** React 19, Vite 8, react-router 7, zustand, axios, i18next (en and sw), Tailwind 4, vitest, Playwright.
- **Program organization pages.**
  - All under `/dashboard/:programIndustryUrl/`, using `GrantLayout` and the program sidebar.
  - Sidebar items can be limited to Super Admin (`superAdminOnly`) or hidden when a module answers 404 (the only
    "module off" precedent, from Commercial).
- **Permissions today.**
  - `useAuth()` and `useCan()` mirror the API's role table.
  - Route guards: `ProtectedRoute`, `RequireProgramAccess`, and `AccessGate` (shows "no access" on a 403).
  - There is no permission catalog in the browser. `/users/me` will need to send permissions; `useCan` and the guards
    will read them.
- **UI kit.**
  - Lists use `useServerList`, `Table`, `ListToolbar` and `ExportButton`.
  - Overlays keep their state in the URL (`useUrlOverlay`).
  - Empty states use `StateDisplay.Empty`; forbidden pages use `NoAccess`.
- **Every deploy check must pass:**
  - lint, foundation, i18n (no hard-coded text, en/sw key parity), currency, links, notification links, URL state,
    navigation, purity, behavior, imports;
  - Amari knowledge (every new page needs a knowledge section and owned `data-qa` ids), Amari tests, answer eval;
  - the deploy build.
  - CI does not run vitest or Playwright. I will run them anyway.
- **"grant" in existing names.** The i18n namespace `grant`, route names `dashboard.grantOrg.*`, `GrantLayout`, the Amari
  role id `grantOrg`, and Swahili labels "Ruzuku". New code uses the existing aliases (`program` namespace,
  `programOrg` route names) and adds no new "grant" names (D-004, Q-20).
- **Labels to rename.** "Program Dealroom" (sidebar, titles, search catalog, Amari guides, generated menus) and
  "Funding Setup". The sidebar `data-qa` changes with the label, so the Amari knowledge and e2e tests must follow.

## 5. Proposed integration seams (each needs Gate 3 approval with the exact diff)

| Seam | Change | Flag off |
|---|---|---|
| A1 | `OrganizationPermission::check` asks the engine when the access flag is on | old table, unchanged |
| A2 | `ProgramAccess::owns()` asks the engine | unchanged |
| A3 | The owner/Super Admin checks (`isAdmin`, `canManage`, `isOrganizationSuperAdmin`, `canRead`, `isAccountAdmin`, the invite checks) ask the engine | unchanged |
| A4 | `/users/me` gains `permissions` and `permission_version` (a new field only) | field absent |
| A5 | Deactivate, remove and offboard call one "revoke access" step (tokens, broadcast, channels) | today's token deletion |
| A6 | `OrganizationAudit` gains named actions and the new models | unchanged |
| A7 | New pending-task scenarios for approvals, delegations, library acknowledgements, surveys | none |
| A8 | Frontend: `useCan`, guards and sidebar read permissions when present | today's role logic |

The "program creator only" checks are not part of Phase 1. They move one at a time with the approval adapters (Q-08).

## 6. Risks

- **Two layers of access checks**, with 94 `owns()` calls, 30 "creator only" checks and 21 spellings of `super-admin`.
  A missed call site would keep the old rule; the route-coverage test and the role-by-route regression test are there
  to catch it.
- **One role per membership today.** Several roles need a new table; the old column stays as the base role.
- **"Remove" deletes the account today.** Offboarding must not, and the two must be clearly different in the UI (Q-12).
- **Business Coaches see more than their work today** (oddities L5, L6, finding S-25). Copying that exactly keeps a
  privacy gap; fixing it changes behavior (Q-14).
- **Audit gaps.** Jobs, pivot writes and query-builder writes are not logged, and the organization recorded is the
  actor's. New modules must write their own named entries.
- **No virus scanner** on the server. Library and message attachments cannot be safely enabled until one exists (Q-17).
- **Frontend gates.** Each new page needs i18n keys in both languages, Amari knowledge and owned `data-qa` ids, or the
  deploy fails.
- **Test baseline.** Before any change: API suite 1,328 passed, 5 skipped, 0 failed; flow suite 111 passed, 0 failed
  (DECISIONS.md, D-010).

## 7. Things the guide did not ask for (proposals only, none built)

- Two-step sign-in for Super Admins and money roles.
- Access review: a report of who can do what, for a quarterly check.
- "Preview as role": read-only, audited, never impersonation.
- Bulk invite from a CSV file.
- A calendar (.ics) feed per person.
- SMS reminders for sessions (M-Pesa phone numbers already exist).
- Completion certificates.
- Session waitlists when capacity is full.
- Tamper-evident audit: each entry carries a hash of the one before.
- Consent and retention settings that follow Kenya's Data Protection Act 2019, and a participant data export.
- Daily or weekly digest emails instead of one email per event.
- A break-glass recovery path if every Super Admin is locked out (platform staff, fully audited).
- An offboarding checklist: open work, money in progress, channels, library items they own.
- Surveys: file upload and signature questions once a virus scanner exists (Q-17), through Secure Files.
- Surveys: a "mentorship completed" event, so the after-mentorship survey opens by itself (today it is manual or dated, D-075).
