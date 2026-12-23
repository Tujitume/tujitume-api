## Attendance

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/calendar/sessions/{session}/attendance` | `calendar.view` |
| PATCH | `/calendar/sessions/{session}/attendance` | `calendar.edit` |
| GET | `/calendar/sessions/{session}/checkin-code` | `calendar.edit` |
| POST | `/calendar/sessions/{session}/checkin-code/rotate` | `calendar.edit` |
| POST | `/my/calendar/check-in` | an invitee (signed in) |
| GET, POST | `/calendar/guest-check-in/{token}` | the guest's personal link (no sign-in) |
| GET | `/calendar/reports/attendance` | `calendar.view` |
| GET | `/calendar/reports/attendance/export` | `calendar.export` |
| GET | `/calendar/cohorts/{cohort}/completion` | `calendar.view` |
| GET | `/calendar/requirements` | `calendar.view` |
| PUT | `/calendar/requirements` | `calendar.edit` |

A Business Coach without another calendar role (see [sessions](sessions.md)) gets 403 `forbidden` on the register of a
session they do not lead, on the report, the export and completion.

### The attendee object (the register)

| Field | Type | Description |
|---|---|---|
| `id` | integer | The attendee id used to mark them |
| `user_id`, `application_id` | integer\|null | |
| `name`, `email` | string | `email` only for staff and team facilitators |
| `guest` | boolean | No account: checks in with their personal link |
| `source` | string | `cohort`, `round`, `application`, `user` or `guest` |
| `cohort_id` | integer\|null | |
| `status` | object | `expected`, `present`, `late`, `absent`, `excused` |
| `checked_in_at`, `marked_at` | string\|null | |
| `method` | string\|null | `qr`, `manual` or `guest_link` |
| `note` | string\|null | A short note (never copied to the audit log) |

### PATCH /calendar/sessions/{session}/attendance

```http
PATCH /api/v1/calendar/sessions/41/attendance
{ "marks": [ { "attendee_id": 301, "status": "late", "note": "Traffic on Mombasa Road" }, { "attendee_id": 302, "status": "excused" } ] }
```

Returns `{ changed, items: [attendee] }`. From an hour before the start, for a scheduled or completed session (the
register can be corrected later). Each status change is audited (`attendance_marked`, `attendee:<id>` old and new).

### Check-in

The check-in window opens 60 minutes before the start and closes 30 minutes after the end. Checking in more than
10 minutes after the start counts as `late`. Checking in twice changes nothing.

**QR** (`checkin_method` `qr` or `both`). Staff or the facilitator open the code:

```json
{ "token": "41.b3J0aW5nLXNpZ25hdHVyZS1leGFtcGxl", "url": "https://tujitume.com/calendar/check-in/41.b3J0...",
  "opens_at": "2027-01-11T05:00:00+00:00", "closes_at": "2027-01-11T08:30:00+00:00", "open_now": true }
```

The QR shows `url`. A signed-in invitee scanning it lands on the app, which sends `POST /my/calendar/check-in {token}`.
`rotate` makes a new code (every old one stops working). The code is never stored or logged.

**Guest link** (Q-03). A guest invitee without an account gets a personal link in the invitation email
(`/calendar/check-in/g<attendee>.<signature>`). `GET /calendar/guest-check-in/{token}` shows the session's title, time
and venue and the guest's attendance; `POST` checks them in. It gives nothing else: no files, no other people, no
messages. 10 requests a minute.

### Reports

`GET /calendar/reports/attendance?from&to&program_id&cohort_id` (default: the last 90 days and the next 90):

```json
{
  "sessions": [{ "id": 41, "title": "Financial literacy workshop", "status": { "value": "completed" }, "invited": 26,
    "counts": { "expected": 0, "present": 20, "late": 2, "absent": 2, "excused": 2 }, "attended": 22, "rate": 84.6 }],
  "people": [{ "user_id": 77, "name": "Amina Njeri", "expected": 3, "attended": 3, "excused": 0, "absent": 0, "percent": 100 }],
  "totals": { "sessions": 4, "completed_sessions": 3, "invited": 80, "rate": 81.3, "present": 60, "late": 5, "absent": 9, "excused": 4, "expected": 2 },
  "truncated": false
}
```

`attended` follows each session's `completion_rule`. `/export` downloads the same sessions as CSV, one row per person
per session (session, type, start, zone, status, name, email, invited as, attendance, checked in, method, note). The
export is audited (`attendance_exported`, with the filters and the row count).

### Attendance requirement for completion

`GET /calendar/cohorts/{cohort}/completion`: for each current member, of the **completed** sessions that require
attendance, invite the cohort and expected them, how many they attended.

```json
{
  "cohort": { "id": 3, "name": "Nairobi A", "program_id": 12 },
  "cohort_id": 3, "min_percent": 80, "source": "program", "sessions_required": 4,
  "members": [
    { "user_id": 77, "name": "Amina Njeri", "required": 4, "attended": 4, "excused": 0, "percent": 100, "meets_requirement": true },
    { "user_id": 78, "name": "Kevin Otieno", "required": 4, "attended": 2, "excused": 1, "percent": 50, "meets_requirement": false }
  ]
}
```

The requirement comes from the cohort, else its program, else the default (80 %): `source` says which.
`PUT /calendar/requirements {cohort_id | program_id, min_percent}` sets it (`null` removes it); audited as
`attendance_requirement_changed`.
