# Calendar API v1 (round activities, sessions, attendance)

**Base URLs:** `/api/v1/calendar` (staff), `/api/v1/my/calendar` (participants and facilitators),
`/api/v1/calendar/guest-check-in` (a guest's check-in link)

The calendar module turns a round into more than a question form (an interview, a training, a pitch session...) and
schedules **sessions**: meetings, trainings, workshops and the like, with a venue or a meeting link, a facilitator,
invited people, reminders, check-in and an attendance register.

It is **off by default**. It works for an organization only when `CALENDAR_MODULE_ENABLED=true`, the access engine is
on for the organization and a Tujitume admin switched the module on for it (or `PROGRAM_MODULES_ALL_ORGANIZATIONS`).
While it is off, every route here answers `404` with `errors.code: "module_off"`, and every round response is exactly
as before (no `activity_type`).

| Area | Reference |
|---|---|
| Sessions: calendar views, the editor, conflicts, publish, reschedule, cancel, complete, calendar files | [Sessions](sessions.md) |
| Attendance: the register, QR and guest check-in, reports, export, the requirement for completion | [Attendance](attendance.md) |
| A round's activity type | [Round activity](round-activity.md) |
| Participants' and facilitators' own sessions | [My calendar](my-calendar.md) |

## Who may do what

| Permission | Lets you |
|---|---|
| `calendar.view` | Read the calendar, sessions, the register, reports, completion |
| `calendar.create` | Create sessions |
| `calendar.edit` | Change, reschedule, cancel, complete sessions; take attendance; show the QR |
| `calendar.assign` | Choose who is invited and the facilitator |
| `calendar.publish` | Publish a draft (invitations go out) |
| `calendar.invite` | Send the invitations again |
| `calendar.delete` | Delete a draft or cancelled session |
| `calendar.export` | Download the attendance CSV |
| `rounds.view` / `rounds.edit` | Read / set a round's activity type |

System roles (Q-16): Super Admin and Admin everything; Editor everything but delete; Viewer view and export.
Scopes work as everywhere ([Access](../access/README.md)), and the calendar adds two: **assigned** reaches the sessions
the person facilitates (a *Trainer* role), **cohorts** reaches sessions that invite one of the role's cohorts.

## Times

A session is typed as `date` (`YYYY-MM-DD`), `start_time` (`HH:MM`), `duration_minutes` and `timezone` (for example
`Africa/Nairobi`). Responses give:

| Field | Example | Meaning |
|---|---|---|
| `starts_at`, `ends_at` | `2027-01-11T06:00:00+00:00` | The exact moments, in UTC (never reformatted) |
| `local_start`, `local_end` | `2027-01-11T09:00` | The clock time in the session's own zone, as typed |
| `timezone` | `Africa/Nairobi` | |

Other dates (`created_at`, `checked_in_at`...) come in the account's format (`11/01/2027 09:00:00`).

## Errors

The common envelope: `errors.code` says what happened, field messages sit under the field.

| `code` | Status | When |
|---|---|---|
| `module_off` | 404 | The module is off |
| `not_found` | 404 | The record does not exist or belongs to another organization |
| `forbidden` | 403 | You do not hold the permission for this record |
| `invalid` | 422 | A rule failed (the message is under the field) |
| `conflicts` | 409 | The time clashes with other sessions (`errors.conflicts`); send `override_conflicts` and `override_reason` |
| `over_capacity` | 422 | More people than the session's capacity |
| `use_reschedule` | 422 | A published session's time changes only through reschedule |
| `session_closed` | 422 | The session is cancelled, or completed (only post-session materials and notes change) |
| `invalid_status` | 422 | The action does not fit the session's status |
| `not_started` | 422 | Completing a session before it starts |
| `too_early` | 422 | Taking attendance more than an hour before the start |
| `checkin_closed` | 422 | Checking in outside the window (an hour before to 30 minutes after) |
| `manual_only` | 422 | The session takes attendance by hand, no QR |
| `invalid_code` | 404 | A check-in code or guest link that is not valid |
| `not_invited` | 403 | Checking in to a session you are not invited to |
| `not_available` | 422 | A Library item or survey reference while that module is not on |

## Worked example

1. The program manager creates *Financial literacy workshop* for *Youth Agri Fund*, Monday 11 January 2027, 09:00 to
   11:00 Nairobi time, at iHub Nairobi, facilitated by the external trainer Otieno, inviting the cohort *Nairobi A*
   (25 people) and one guest, with reminders a day and an hour before. It is saved as a draft.
2. She publishes it. The 25 participants, the guest and Otieno get an email with a calendar file and an in-app notice.
3. On Sunday at 09:00 and Monday at 08:00 everyone gets a reminder.
4. On Monday Otieno opens *My sessions*, shows the QR; participants scan it and are checked in (after 09:10, late).
   The guest uses the personal link from the invitation. Otieno marks two people excused, then completes the session:
   the three left unmarked become absent.
5. *Nairobi A* needs 80 % attendance for completion; the cohort's completion page shows who is on track.
