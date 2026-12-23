# Shared meetings API (Phase 10B)

**Switch:** `MEETINGS_MODULE_ENABLED` (config `program_modules.modules.meetings`, needs the access engine on). Off by default.
While it is off every route below answers **404** and the old meeting routes (`/create-meeting`, `/meetings`,
`/cancel-meeting`, `/respond-meeting`, `/schedules`, `/create-schedule`, `/messages`) answer exactly as before.
`GET /api/v1/program-modules/me` lists `meetings` under `platform` while it is on.

All routes: Sanctum, `/api/v1`. Every meeting has one row per invited person; `{meeting}` is any row of the meeting
(use the signed-in person's own row: `id` in the list).

## What the switch adds to the old routes

### POST `/create-meeting`

New optional fields (old fields unchanged; `link` is required only for online meetings):

| Field | Rule |
|---|---|
| `duration_minutes` | `30`, `60`, `90` or `120` (default 30) |
| `place_type` | `online` (default) or `in_person` |
| `location_address` | up to 500 characters; an in-person meeting needs an address or a pin |
| `location_lat`, `location_lng` | optional pin, both or neither (−90..90, −180..180) |
| `linkable_type`, `linkable_id` | `deal_room` + the application id: the meeting is for that deal room (module on for its organization, the host must see it, else 404) |
| `organization_id` | the booker's organization, when booked from its dashboard (ignored if the person is not on that team) |

Refusals: `422` with `errors.code` = `invalid_duration`, `invalid_place`, `in_past`, `clash` (the host already has a
live meeting then); `403 not_allowed` (team level, below); `404 not_found` (linked record).

### `GET /meetings` (list)

Each meeting also has `ends_at`, `duration_minutes`, `place_type`, `location_address`, `location_lat`, `location_lng`,
`map_url`, `linked` (`{type, id, title, subtitle, route: {name, params}}` or null), `my_attendance`, `cancel_reason`,
`actions` (`change`, `cancel`, `respond`, `mark_attendance`, `share`, `calendar`), and each attendee `row_id`,
`attendance`, `attendance_note` (the host and the person only). Frontend: encode `id` params with `encodeId` before `r()`.

### POST `/cancel-meeting`

Optional `reason` (≤500) from the host; everyone is told with the reason.

### POST `/create-schedule`, GET `/schedules`

Optional `meeting_link` (URL ≤200): the person's default meeting link. Leaving the field out keeps it. Never shown to
other people (`/client-schedules/{id}` leaves it out).

### `/messages`

`POST /messages {type: "meeting", meeting_id, to_id}` posts a meeting card (same as share below). Thread messages have
`type` (`text` or `meeting`) and, for a card, `meeting`: a summary for people in the meeting (null for anyone else):
`id, title, date, time, timezone, starts_at, ends_at, duration_minutes, place_type, link, location_address, map_url,
host, is_host, status, my_response, my_row_id, can_respond, bucket`. Answer with `POST /respond-meeting {id: my_row_id}`.

## New routes

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/meetings/{meeting}` | people in it; people who may see the linked record | the meeting as in the list |
| PATCH | `/meetings/{meeting}` | host (team level `meetings.edit`) | any of `date`, `time`, `timezone`, `duration_minutes`, `title`, `description`, `place_type`, `link`, `location_*`. Moving re-checks the past, clashes; everyone is told |
| POST | `/meetings/{meeting}/attendance` | host, after the start | `{attendance: attended\|missed, note?}` for that person's row; `missed` tells them |
| GET | `/meetings/{meeting}/ics` | people in it | `text/calendar` file, real length, `SEQUENCE` grows with each change |
| POST | `/meetings/{meeting}/share` | people in it | `{to_id}` another person in the meeting → `201 {message_id, to_id, type, meeting_id}` |
| GET | `/meetings/linked/{type}/{id}` | people who may see the record (or are in its meetings) | `{linked, items}` |

Changes are limited to 30 a minute. Another organization's meeting or record answers 404.

## Team levels (organizations)

A team member (not the owner) booking for the organization, or changing / cancelling its meeting, needs
`meetings.create` / `meetings.edit` when the module is on for the organization; otherwise today's rule applies
(Viewers cannot). Invited people answer as before. Applicants and outside people are never limited.

## Notices, emails, reminders, audit

Booked, changed, cancelled (with reason), reminder (a day before and about an hour before, `meetings:send-reminders`
every 5 minutes) and marked missed: an app notice (link `meeting`) and an email. Organization meetings are audited:
`meeting_set`, `meeting_changed` (old and new), `meeting_cancelled`, `meeting_attendance_marked`.

## For other modules (PHP)

`App\Modules\Meetings\Services\MeetingService`: `book`, `change`, `cancel`, `markAttendance`, `forLinkable`,
`freeSlots`, `clashes`, `hasOfficeHours`, `defaultLink`. Register a record type with
`Linkables::register('type', new YourLinkable())` (`anchors`, `canView`, `summary`, `route`).
Errors are `MeetingException` with a `code`.
