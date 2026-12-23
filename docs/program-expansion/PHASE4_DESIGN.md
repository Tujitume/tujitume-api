# Phase 4 design: round activities, calendar, scheduling and attendance

Module key `calendar` (catalog module `calendar`, plus `rounds.view` / `rounds.edit` for a round's activity type).
Folder `app/Modules/Calendar`, routes `routes/api/calendar.php`, migrations `2026_12_23_3000xx`, frontend namespace
`calendar`. Guide sections 4 and 10; Q-03 (trainers, guest link only for check-in), Q-16, Q-18 (.ics and email first).

## 1. Switch

- `CALENDAR_MODULE_ENABLED` (platform) + the access engine on for the organization + the module switched on for it.
- Off: every new route answers 404, rounds look exactly as today (the new `activity_type` field is hidden from every
  existing round response), no listener, command or email does anything.
- Google Calendar sync (Q-18): only a flag `CALENDAR_GOOGLE_SYNC` (default off) in `config/calendar_module.php` and an
  interface (`Contracts\CalendarSync`) with a no-op implementation. No OAuth, no credentials.

## 2. Data (additive)

| Table / column | What it holds |
|---|---|
| `program_rounds.activity_type` | New nullable column, default `application_form` (every existing round reads as a form). |
| `calendar_sessions` | One meeting, training, workshop...: organization, optional program and round, type, title, instructions, `starts_at` / `ends_at` (UTC), duration, time zone, format (`physical`, `virtual`, `hybrid`), venue name, address, map link, latitude, longitude, virtual link and notes, facilitator (a team member or a linked service provider), capacity, attendance requirement, check-in method (`qr`, `manual`, `both`), completion rule (`attended` or `present_only`) and notes, reminder offsets (minutes before), optional feedback survey id, status (`draft`, `scheduled`, `cancelled`, `completed`), ics `uid` and `sequence`, check-in nonce, created/updated by. Soft deleted. |
| `calendar_session_participants` | Who is invited, one row per choice: a cohort, a round (its current applicants), an application, a person (account), or a guest (name and email). |
| `calendar_session_attendees` | The people those choices resolve to, one row each (user, application or guest email), with the attendance status (`expected`, `present`, `late`, `absent`, `excused`), check-in time and method (`qr`, `manual`, `guest_link`), who marked it and a short note. |
| `calendar_session_materials` | Pre-reading (`before`) and recordings or post-session material (`after`): a link, or a reference to a Library item (`library_item`, id). |
| `calendar_session_reminders` | One row per reminder sent (session, offset, sequence): the reminder command never sends twice. |
| `calendar_attendance_requirements` | The minimum attendance (percent) for completion, per program or per cohort (default 80). |

## 3. Routes and permissions

Staff, `api/v1/calendar/...` (`program.module:calendar`, `access.gate`; writes also `throttle:calendar-changes`):

| Route | Needs |
|---|---|
| `GET options`, `GET facilitators` | `calendar.view` |
| `GET sessions` (organization / program / cohort calendar: `from`, `to`, `program_id`, `cohort_id`, `round_id`, `status`, `type`, `facilitator_id`, `search`), `GET upcoming` | `calendar.view` |
| `POST sessions/conflicts` (preview) | `calendar.view` (the controller asks for `calendar.create` or `calendar.edit`) |
| `POST sessions` | `calendar.create` (participants or facilitator also need `calendar.assign`) |
| `GET sessions/{id}`, `GET sessions/{id}/ics`, `GET sessions/{id}/attendance` | `calendar.view` |
| `PATCH sessions/{id}`, `POST .../reschedule`, `POST .../cancel`, `POST .../complete`, `PATCH .../attendance`, `GET .../checkin-code`, `POST .../checkin-code/rotate` | `calendar.edit` |
| `POST sessions/{id}/publish` | `calendar.publish` |
| `PUT sessions/{id}/participants` | `calendar.assign` |
| `POST sessions/{id}/invitations` (send again) | `calendar.invite` |
| `DELETE sessions/{id}` (draft or cancelled only) | `calendar.delete` |
| `GET reports/attendance`, `GET cohorts/{cohort}/completion`, `GET requirements` | `calendar.view` |
| `GET reports/attendance/export` (CSV, audited) | `calendar.export` |
| `PUT requirements` | `calendar.edit` |
| `GET rounds/{round}/activity` / `PUT rounds/{round}/activity` | `rounds.view` / `rounds.edit` |

Every record check: `AccessEngine::can` (organization, the role's programs, own) plus the calendar's own reach:
`assigned` = the session's facilitator, `cohorts` = a session that invites one of the role's cohorts.

Audience, `api/v1/my/calendar/...` (`program.module:calendar,audience`): participants and facilitators.

| Route | Map | Who |
|---|---|---|
| `GET sessions` (`role=participant|facilitator`), `GET sessions/{id}`, `GET sessions/{id}/ics`, `POST check-in` | `@personal` | an attendee or the facilitator, in an organization with the module on |
| `GET sessions/{id}/attendance`, `PATCH sessions/{id}/attendance`, `GET sessions/{id}/checkin-code`, `POST sessions/{id}/complete` | `@assignee` | the session's facilitator only |

Public guest link (Q-03), `api/v1/calendar/guest-check-in/{token}` (`GET`, `POST`, `@public`, 10 a minute): a guest
invitee (no account) checks in during the check-in window. It shows the session's title, time and venue only, never
files, participants or messages.

## 4. Rules and safeguards

- Tenant: every session, cohort, round, application, person and library reference is looked up inside the person's
  organization; anything else is "not found" (404).
- A round's activity type can be any of the 14 types. `application_form` keeps today's behaviour. The round's publish
  and finalize checks are not changed (they still want at least one question): an interview round attaches its
  scorecard as questions. Letting other types publish without questions is a Gate 3 item (section 9).
- Sessions: start in the future when created or rescheduled; duration 5 minutes to 24 hours; a physical session needs
  a venue, a virtual one a link (https only), a hybrid one both; capacity is a hard limit on the invited people.
- Facilitator: an active team member (or the owner), or a service provider linked to the organization
  (`organization_providers`). External trainers see only their sessions and the attendance register.
- Conflicts (warn, allow override): the same facilitator, the same venue (physical or hybrid) or a shared cohort at an
  overlapping time. Saving answers `409 conflicts` with the list; sending `override_conflicts: true` and an
  `override_reason` saves it and audits the reason.
- Check-in: QR (a signed per-session token, rotatable, never logged), manual, or both, as the session says. Opens
  60 minutes before the start, closes 30 minutes after the end; after 10 minutes from the start a QR check-in is `late`.
  Only invited people check in. Marking attendance by hand works any time after the check-in window opens.
- Completing a session (after its start): unmarked attendees become `absent`; then `SessionCompleted` is dispatched.
- Attendance for completion: for each cohort member, attended (per each session's completion rule) of the completed
  sessions that require attendance and invited them, as a percent, against the cohort's (else program's, else 80 %)
  requirement.
- Reminders: `calendar:send-reminders` every five minutes; one row per (session, offset, sequence), so it is idempotent
  and a rescheduled session reminds again.
- Exports of attendance (personal data) are audited (Q-06).

## 5. Notifications and email

| When | Who | In-app | Email |
|---|---|---|---|
| Published, or invited later | attendees, facilitator | yes | invitation with `.ics` (`METHOD:REQUEST`) |
| Updated (time, venue, link) / rescheduled | attendees, facilitator | yes | update with `.ics` (`REQUEST`, `SEQUENCE` + 1) |
| Cancelled, or removed from a session | attendees, facilitator | yes | cancellation with `.ics` (`METHOD:CANCEL`, `SEQUENCE` + 1) |
| Reminder | attendees, facilitator | yes | reminder with `.ics` |
| Full: a new cohort member could not be added | the session's creator | yes | no |

Links: staff `dashboard.programOrg.calendarSession::{id}`, participants `dashboard.entrepreneur.mySessions`,
service providers `dashboard.serviceProvider.mySessions`, team members `dashboard.programOrg.mySessions`.

## 6. Audit actions

`session_created`, `session_updated`, `session_published`, `session_rescheduled`, `session_cancelled`,
`session_completed`, `session_deleted`, `participants_changed`, `attendance_marked`, `checkin_recorded`,
`checkin_code_rotated`, `invitations_sent`, `conflict_overridden`, `round_activity_changed`, `attendance_exported`,
`attendance_requirement_changed`. Subject types: `calendar_session`, `program_round`, `attendance_requirement`.
Values are statuses, times, ids and counts; never tokens, links' secrets or personal notes.

## 7. For other modules

- `App\Modules\Calendar\Events\SessionCompleted(int $organizationId, ?int $programId, int $sessionId, array $cohortIds, array $attendeeUserIds)`.
- `App\Modules\Calendar\Support\SessionDirectory::forFacilitator(int $userId, ?int $organizationId = null): Collection`,
  `::attendanceOf(int $sessionId): array` (user_id => status), `::attendancePercent(int $userId, int $cohortId): ?float`.
- Uses `App\Modules\Cohorts\Support\CohortDirectory` (members, a cohort inside the organization) and listens to
  `CohortMembershipChanged` (a member who joins is added to the cohort's upcoming sessions, one who leaves removed).
- Library references are checked through `Contracts\LibraryLookup`, surveys through `Contracts\SurveyLookup`; until
  those modules bind a real lookup, a reference to a library item or a survey is refused (422 `not_available`).

## 8. What stays the same

Existing events, meetings and office hours; every round endpoint and its response (with the module off); round
publish, finalize and the question engine; user types and registration (Q-05).

## 9. Gate 3 (not done, needs a decision)

- G3-4.1: let a round whose activity type is not `application_form` publish without questions, and advance applicants
  by attendance (for example an interview or training round). Today's publish check needs a question.
- G3-4.2: Business Coaches hold `calendar.view` and `calendar.export` for the whole organization (copied from today's
  events access in Phase 1), so they would read the organization's session calendar. Q-16 says coaches get nothing in
  the new modules. Changing `SystemRoles` is Phase 1's file.
  Settled (D-108): `SystemRoles` stays; the calendar's `Support\CoachLimit` treats a coach without another calendar
  role like an invitee on the staff routes (own sessions, own register, no reports or exports).
