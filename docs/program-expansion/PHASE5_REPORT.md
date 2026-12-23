# Phase 5 report: trainers and facilitators

Module key `trainers`, catalog module `providers`, code in `app/Modules/Trainers`, migration
`2026_12_23_400001_create_trainers_tables.php`, frontend namespace `trainers`. Design: `PHASE5_DESIGN.md`.
Decisions: D-054 to D-059 in `DECISIONS.md`. API docs: `documentation/frontend/api/v1/programs/trainers/`.

While the module is off for an organization, every trainers route answers 404, the sidebar items are hidden and
nothing else in the app changes.

## What was built, and how it works

### 1. Trainer records (internal and external)
- **Internal**: a team member (active member or the owner). Being a trainer gives no access; what they may do
  still comes from their roles (D-017). The profile shows those roles read only.
- **External**: a service provider account (user type 3) linked through `organization_providers`. They keep
  their account and keep offering services.
- Example: Amina (Admin) opens Team → Trainers → Add trainer, picks "Team member", chooses Baraka and types
  "Bookkeeping, Marketing" as expertise. Baraka is now an active internal trainer; his access is unchanged.

### 2. Inviting an external trainer by email
- `POST trainers/invite` makes an `invited` record with a random token (stored hashed, 14 days). An existing
  provider account also gets an in-app notice. The email links to `/dashboard/service-provider/trainer-work?invite=…`.
- Accepting needs a service provider account with that email; it sets the record active and adds the provider
  link. Declining, resending, expiry and "already a trainer" are all handled. Another account type is refused
  (`not_a_provider`).
- Example: Amina invites chanda@example.org. Chanda clicks the link, signs in, presses Accept, and Green Growth
  Fund appears on her Trainer work page.

### 3. Profile, expertise and topics
Headline, bio, time zone, expertise and topics (lists). Staff with `providers.edit` and the trainer can change
them. Bio changes are audited as "set/changed", never with the text.

### 4. Programs and cohorts assigned
Only an active trainer can be assigned, to a program of the same organization and optionally one cohort of it
(Cohort Management), as lead, co-facilitator or guest, with dates and a note. The trainer is notified.
Example: Chanda is assigned to Green Fund, cohort Nairobi 2027, as lead.

### 5. Session schedule and attendance
Read from the Calendar module (`SessionDirectory::forFacilitator`, `attendanceOf`) through `TrainerSessions`.
Drafts are hidden. A session is delivered when completed, or ended and not cancelled (D-058). Without the
Calendar module the page says so.

### 6. Availability
Weekly slots (weekday 1–7, HH:MM to HH:MM) and dates that differ (unavailable, or available at other times),
in the trainer's time zone. Saving replaces the whole list; overlapping slots are refused.
Example: Monday 09:00–12:00 every week, but 2027-01-15 unavailable ("travel").

### 7. Training materials
Links, Library items by reference `{type: 'library_item', id}` (checked against the organization's Library),
and files through Secure Files (scanned; 422 `uploads_off` while uploads are off).

### 8. Deliverables
Staff add what the trainer owes (title, due date). The trainer submits a link, a note or a file. Staff accept
it, or send it back with a required comment; the trainer is told either way. A daily job
(`trainers:deliverable-reminders`, 07:00) reminds trainers two days before the due date, once.
Example: "Session report, due 10 Jan" → Chanda sends a link → Amina sends it back "add attendance numbers" →
Chanda submits again → Amina accepts.

### 9. Contracts and fees
Fee and currency (default: program currency, else the owner's currency setting, else `app.currency`; never
hard-coded), basis per session / per day / fixed, period, status draft / active / completed / cancelled, and a
document (link or file). Only `providers.edit` sees or changes them; only drafts can be deleted. Amounts are in
the audit log (old and new) and never in error logs or notices. The trainer sees non-draft contracts without
internal notes.

### 10. Participant ratings
A participant who attended a session (present or late) rates its facilitator 1–5 with a comment, once per
session (changing it updates the same rating). Staff see averages, a 1–5 distribution and comments without
names, and only from 3 ratings up. The frontend component `RateSessionTrainers` is ready for the Calendar's
session page.

### 11. Performance history
Sessions delivered and upcoming, attendance rate, ratings, deliverables (accepted, on time, late, overdue,
waiting) and the same per program.

### 12. External trainer's own pages (`my/trainer`)
Their records and invitations, assigned programs and cohorts, sessions, materials (download), deliverables to
submit, contracts, their profile and availability. Nothing else of the organization. A team member who trains
uses the same page at `/dashboard/:org/my-trainer-work`.

### 13. Who is staff (Q-16)
Viewers, Editors, Admins, Super Admins, the owner and custom roles use the staff pages by their `providers.*`
permissions. A person whose only role is Business Coach gets 403 there (they still see a trainer's name where
the trainer appears on their own sessions elsewhere).

### 14. Audit, notifications, directory
22 audit actions (`trainer_added` … `trainers_exported`) with old and new values. Notifications: assigned,
deliverable accepted / returned / submitted, contract added, invitation accepted. `TrainerDirectory::isTrainer`
and `::trainersOf` for other modules. CSV export (no amounts, spreadsheet-formula safe).

## Frontend
- Staff: `src/pages/dashboard/program-org/trainers` (list with All / Team members / External tabs, search, status
  and topic filters, add and invite modals, export, profile drawer with Profile, Programs, Availability,
  Sessions, Materials, Deliverables, Contracts, Performance).
- Trainer: `src/pages/dashboard/service-provider/trainer-work` (sidebar item "Trainer work").
- Shared: `src/components/trainers` (availability editor, work parts, rating component, helpers),
  `src/store/trainers`, `src/api/trainers`, `en`/`sw` `modules/trainers.json` (296 keys each), Amari sections
  `program-org/trainers.js` and `service-provider/trainer-work.js`.

## Tests
| Suite | File | Tests |
|---|---|---|
| API | tests/Feature/Trainers/TrainerApiTest.php | 12 |
| API | tests/Feature/Trainers/ExternalTrainerTest.php | 8 |
| API | tests/Feature/Trainers/TrainerWorkTest.php | 6 |
| API | tests/Feature/Trainers/RatingsPerformanceTest.php | 5 (includes the real Calendar adapter) |
| Frontend | tests/flows/trainers.test.jsx | 8 |
| Frontend | tests/flows/trainerWork.test.jsx | 7 |

API Trainers: 31 passed, 458 assertions, also on PHP 8.1. RouteRegressionTest, ModulesTest and
StatusColoursTest pass. Full API suite (318 files, one process per file): 1,735 passed, 5 skipped, 0 failed,
18,285 assertions (the 20 "risky" are older Programs tests, not Trainers). Full frontend vitest: 95 passed. Frontend checks on the new files: eslint, architecture, i18n, locale parity,
currency, notification links, URL and navigation state all pass.

## Open items
- Participant rating UI: `RateSessionTrainers` must be mounted on the Calendar session page (Calendar's folder).
- A team member who trains has no sidebar entry yet (they reach `my-trainer-work` from notices).
- Library items are chosen by number until the Library page has a picker.
- PendingTasks scenario for "deliverable waiting for review" is not added.
- Rating checks read the Calendar's `CalendarSession` model read only (no single-session lookup in `SessionDirectory`).

## Decided
- D-054 (Q-16): a person whose only role is the Business Coach system role gets 403 on every trainers staff route
  (`app/Modules/Trainers/Support/TrainerStaff.php`, middleware `TrainerStaffOnly`). SystemRoles are unchanged.
  Viewers and Editors keep read access; contracts need `providers.edit`. A coach with another role is judged by
  that role. The Trainers page shows "no access" and the sidebar item is hidden for internal Business Coaches.
- D-055: accepted as built (staff only, rate limited).
