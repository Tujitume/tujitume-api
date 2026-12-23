# Phase 10B report: Shared meetings

One module behind one switch: **module key `meetings`** (`MEETINGS_MODULE_ENABLED`, needs the access engine on).
The code is in `app/Modules/Meetings`. The design is in [PHASE10_DESIGN.md](PHASE10_DESIGN.md) (10B), the API docs are
in `documentation/frontend/api/v1/programs/meetings/README.md`.

While the switch is off nothing changes: the new routes answer 404, the old meeting, schedule and message routes send
the same responses (the new columns are hidden), the booking saves only the old columns, and every screen is today's.

## What people get

- **Length**: 30 minutes, 1 hour, 1 hour 30 minutes or 2 hours. The time slots only offer times where the whole
  meeting fits in the other person's hours. The calendar, the table and the calendar file use the real length.
- **Place**: online (a link) or in person (an address and, if wanted, a map pin; people get an "Open the map" link;
  no map library).
- **Linked record**: a meeting booked from a deal room's M&E check-in is linked to that deal room. The meeting shows
  a chip that opens it. Other modules can register more record types (`Linkables::register`).
- **Change**: the host moves the meeting or changes its length, title or place; everyone is told. Clashes and times
  in the past are refused.
- **Cancel with a reason**: everyone sees the reason.
- **Attendance**: after the start the host marks each person Attended or Missed. A person marked Missed is told.
- **Add to Calendar**: a calendar file (.ics) with the real length, place and a sequence that grows with each change.
- **Reminders**: a day before and about an hour before (`meetings:send-reminders`, every 5 minutes).
- **Chat**: "Schedule meeting" in a chat header books a meeting with that person and posts it as a card. "Share in
  chat" posts an existing meeting. The card shows the time on the reader's clock, the place, the reader's answer,
  Join, and Accept / Decline. Only people in the meeting see the card's details.
- **Office Hours**: a default meeting link that fills new bookings.
- **Notices and emails**: booked, changed, cancelled, reminder, marked missed.

*Example:* Amina, a program manager, opens Kioko's deal room, schedules the month-3 check-in for 1 hour in person at
the farm with a map pin. Kioko gets a notice and an email with the address and map link, and a reminder the day
before. After the visit Amina marks Kioko Attended. The meeting shows "For: Kioko · Youth Agri Fund".

## Team levels

A team member (not the owner) who books for the organization, or changes or cancels its meeting, needs
`meetings.create` / `meetings.edit` while the module is on for the organization; otherwise today's rule applies
(Viewers cannot). Invited people answer as before; applicants and outside people are never limited.

## For other modules

`MeetingService` (book, change, cancel, markAttendance, forLinkable, freeSlots, clashes, hasOfficeHours, defaultLink),
`LinkableResolver` + `Linkables`, `MeetingException` codes. Phases 10C and 10D build on it.

## Audit

Organization meetings log `meeting_set`, `meeting_changed` (old and new values), `meeting_cancelled`,
`meeting_attendance_marked`. Message text, links and notes of other people are not logged.

## Database

`2026_12_23_910001_add_phase10_meeting_columns`: additive columns on `meetings` (group key, length, place, linked
record, organization, attendance, cancel details, reminders, sequence), `schedules.meeting_link`, `messages.type` and
`messages.meeting_id`. Older meetings get a group key from today's grouping. Reversible.

## Found, not fixed (open questions)

- `ScheduleMeetingController::meetings()` checks user type 2 for organization team members (organizations are type 4),
  so that branch never runs. Changing it would show team members the owner's meetings instead of their own.
- `clients_list` maps user types differently from the seeder (1 investor, 2 program, 4 business).
- M&E `updateCheckpoint` ignores `meeting_required` / `meeting_id`; the create path checks only that the meeting exists.
- `POST /messages` without `msg` answers 500 instead of 422 (validation caught as a general error).
- The messages page used `Textarea` without importing it (fixed: it is now imported).
- Should pending invitations block the invitee's time? Today only accepted ones do. Should changing the time ask
  everyone to answer again? Today answers are kept and attendance is cleared.
