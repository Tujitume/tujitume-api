# Phase 4 report: Round activities, calendar, scheduling and attendance

Module key `calendar`, catalog module `calendar` (plus the round's type under `rounds.*`), code in
`app/Modules/Calendar`, migrations `2026_12_23_300001_add_activity_type_to_program_rounds.php` and
`2026_12_23_300002_create_calendar_tables.php`, frontend namespace `calendar`. Design: `PHASE4_DESIGN.md`.
Decisions: D-100 to D-107 in `DECISIONS.md`. API docs: `documentation/frontend/api/v1/programs/calendar/`.

While the module is off for an organization, every calendar route answers 404, the sidebar items (Calendar, My
sessions) and the round's "Activity" button are hidden, no reminder is sent, and rounds answer exactly as before
(the new `activity_type` column defaults to `application_form`, today's behaviour).

## What was built, and how it works

### 1. Round activities
- A round has an activity type: one of 14 (`application_form`, `document_submission`, `interview`, `training`,
  `workshop`, `pitch_session`, `site_visit` and the others in `GET calendar/options`). `application_form` keeps
  today's flow; every type but the two form types can have sessions.
- `GET/PUT calendar/rounds/{round}/activity` reads and changes it (needs `rounds.edit`; audited
  `round_activity_changed` with the old and new type). The round's sessions are listed with it.
- Publish and finalize checks of a round are not changed (they still need a question). See G3-4.1.
- Example: Amina opens round 2 of "Youth Agri Fund", clicks Activity, picks Interview and saves. The round now
  shows "Interview" and its interview sessions.

### 2. Sessions and the calendar
- A session: title, type, optional program and round, date, start time, duration (5 minutes to 24 hours), time
  zone, format (physical needs a venue, virtual an https link, hybrid both), facilitator (a team member or a linked
  service provider), capacity, check-in method (QR, by hand, or both), completion rule, reminders, instructions and
  material links. Status `draft` → `scheduled` (published) → `completed`, or `cancelled`. Soft delete.
- Invitees are chosen as cohorts, a round's applicants, applications, people or guests (name and email). They
  resolve to one attendee row per person; capacity is a hard limit (`over_capacity`).
- The page `/dashboard/:org/calendar` shows Month, Week, List and Attendance report tabs, four stat cards (today,
  next 7 days, drafts, waiting for attendance) and filters (program, status, type, search), kept in the URL.
- Example: Amina clicks "+" on 11 January, types "Cash flow clinic", 09:00, 2 hours, iHub Nairobi, picks the
  "Nakuru intake" cohort and Otieno as facilitator, and clicks Save and publish. 25 people get an invitation email
  with a calendar file.

### 3. Clashes (warn, allow override)
- The same facilitator, the same venue or a shared cohort at an overlapping time is a clash. The editor checks
  while typing (`GET calendar/conflicts`). Saving answers `409 conflicts`; ticking "Save anyway" and giving a
  reason sends `override_conflicts` and `override_reason`, which is audited (`conflict_overridden`).
- Example: iHub Nairobi is already booked for "Mentor clinic" at 09:00. The editor warns at once; Amina ticks
  "Save anyway", writes "Two rooms at iHub" and saves.

### 4. Publish, reschedule, cancel, complete
- Publish sends invitations (in-app and email with `.ics`, `METHOD:REQUEST`). A time change on a scheduled session
  must go through Reschedule (`use_reschedule`), which emails an update with the next `.ics` sequence and reminds
  again. Cancel needs a reason and emails `METHOD:CANCEL`. Invitations can be sent again.
- Complete (after the start): people not marked become absent, then `SessionCompleted` is dispatched for other
  modules. A completed session takes only materials and completion notes.
- Reminders: `calendar:send-reminders` every 5 minutes (default 1 day and 1 hour before), once per offset.
- Example: the clinic moves to 14:00. Amina clicks Reschedule, picks 14:00 and saves; everyone's calendar updates.

### 5. Check-in and attendance
- The session's QR (Show QR on the session page, or in the facilitator's My sessions) opens
  `/calendar/check-in/:token`. A signed-in invitee is checked in; others are asked to sign in and come back. The
  window opens 60 minutes before the start and closes 30 minutes after the end; more than 10 minutes after the
  start, a QR check-in is `late`. The code can be rotated (the old QR stops working). The QR is drawn in the
  browser (D-106).
- A guest gets a personal link in their own email and checks in without an account (D-100).
- The register lets staff or the facilitator mark present, late, absent or excused, one by one or "All present",
  from the window's opening, also after completion to correct a mark (audited `attendance_marked` with the old and
  new statuses).
- Example: Wanjiru (guest) opens the personal link at 08:50 and taps Check in; Wanjiru shows as Present. At 09:30 Otieno marks
  Juma as Late and saves.

### 6. Attendance report and completion
- Report tab: per session (invited, present, late, absent, rate) and per person, filtered by dates and cohort;
  CSV export (audited `attendance_exported`).
- Completion: for each cohort member, the percent of required, completed sessions attended, against the cohort's
  requirement, else the program's, else 80 % (changes audited `attendance_requirement_changed`).
- Example: the "Nakuru intake" requires 75 %. Juma attended 6 of 8 sessions (75 %) and shows as meeting it.

### 7. My sessions (participants, service providers, team members)
- `/dashboard/entrepreneur/my-sessions`, `/dashboard/service-provider/my-sessions`, `/dashboard/:org/my-sessions`:
  upcoming and past sessions I am invited to or lead, my attendance, the calendar file, materials. A facilitator
  also shows the QR, takes attendance and completes the session (only their own sessions: `@assignee`).
- A participant who came (present or late) to a completed session can rate its trainer there: the Trainers
  module's `RateSessionTrainers`, shown only while `moduleAnywhere('trainers')`.
- Example: Juma opens My sessions, sees "Cash flow clinic, Mon 11 Jan 14:00, iHub Nairobi" and adds it to the
  phone's calendar. A week later Juma opens it from Past and gives Otieno 5 stars.

### 8. Business Coaches (Q-16)
- A Business Coach with no other calendar role sees only the published sessions they lead or are invited to; the
  register only for sessions they lead; no attendance report, export, completion or facilitator list. The page hides
  the Attendance report tab (`own_sessions_only`) and the register tab (`register_visible: false`).
- Example: Baraka reviews applications as a Business Coach. Baraka opens Calendar and sees only "Coach clinic"
  (leading it) and "Kick-off" (invited). Exporting attendance is refused. With a custom "Calendar reader" role
  added, Baraka sees the whole calendar.

### 9. Cohort sync and other modules
- A member who joins a cohort is added to its upcoming sessions; one who leaves is removed (listener on
  `CohortMembershipChanged`). If a session is full, its creator is told.
- `SessionDirectory` (a facilitator's sessions, a session's attendance, attendance percent) for Trainers and others.
- Library items and surveys are checked through `LibraryLookup` / `SurveyLookup` (D-104).

## Frontend
- `src/api/calendar`, `src/store/calendar`; components `src/components/calendar/` (QR encoder and QrCode,
  CheckinPanel, AttendanceRegister, RoundActivityControl, calendarFormat); pages
  `src/pages/dashboard/program-org/calendar/` (calendar, editor, report, session page and modals),
  `src/pages/dashboard/shared/my-sessions/`, `src/pages/calendar-check-in/` (public).
- Guards: `RequireModule module="calendar"` (`calendar.view` for staff, `audience` for My sessions); actions follow
  `calendar.create`, `.edit`, `.assign`, `.publish`, `.delete`, `.export`.
- i18n `modules/calendar.json` in English and Swahili; 16 audit actions and 2 subject types in `app.json`.
  Amari sections `calendar.organization`, `calendar.session`, `calendar.mySessions`.

## Tests
- API (Pest, in-memory SQLite), `tests/Feature/Calendar/`: SessionApiTest 13, AttendanceTest 6,
  RoundActivityTest 3, AudienceTest 3, RemindersAndFilesTest 3, CoachLimitTest 3 = 31 tests, 585 assertions. RouteRegressionTest,
  StatusColoursTest and ModulesTest green. PHP 8.1 run of the calendar tests: 31 passed.
- Full API suite (one process per file, 321 files): 1,748 passed, 5 skipped, 0 failed (18,539 assertions).
- Frontend (vitest): `tests/flows/calendar.test.jsx` 8 (sidebar items, module off, month grid and list
  view-only, a coach without the report tab, editor with a live clash and saving over it with a reason, not found,
  a coach without the register, register marking) and
  `tests/flows/calendarAudience.test.jsx` 9 (QR matrix equal to a reference encoder, auto mask, guest check-in,
  sign-in prompt and return, signed-in check-in and a closed window, My sessions off, list and drawer, rating the
  trainer, no rating when absent or Trainers off) = 17 tests. The whole flow suite: 25 files, 173 tests passed.
- Checks on my files: eslint, hard-coded text, currency, locale parity, i18n, architecture, links, url-state,
  navigation-state, pure, design-system, imports, behavior, notification links: clean.
- The flow test found one bug, fixed: after a refused clash, a missing override reason hid the "Save anyway" box.

## Open items
- `php artisan migrate` on the server for the two `2026_12_23_3000xx` migrations.
- The integrator runs `npm run amari:index` and `npm run amari:review -- calendar.organization calendar.session
  calendar.mySessions`.
- Emails and reminders need the queue worker and the scheduler (`schedule:run`) on the server.
- Google Calendar sync is not connected (Q-18): `.ics` files and email only; `CALENDAR_GOOGLE_SYNC` stays false.
- The editor adds materials as links; pickers for library items and feedback surveys come later (D-107).
- `scripts/i18n-check.js --file` does not work on Windows (it compares a forward-slash path); the full run works.
- API notices and emails are in English, like the API's other notices.

## Needs a decision
- **G3-4.1**: let a round whose activity type is not `application_form` (interview, training...) publish without
  questions, and advance applicants by attendance. Today's publish and finalize checks still want a question, so
  an interview round attaches its scorecard as questions.
- G3-4.2 is settled (integrator, Q-16, D-108): `SystemRoles` is unchanged (Business Coach keeps `calendar.view` and
  `calendar.export` for today's events routes). Inside the calendar, `Support\CoachLimit` treats a coach without
  another calendar role like an invitee: their own published sessions only, the register only of sessions they lead,
  no report, export, completion or facilitator list (403). A second role with any `calendar.*` permission keeps
  full staff access. Tests: `CoachLimitTest` (3).
