## Sessions

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/calendar/options` | `calendar.view` |
| GET | `/calendar/facilitators?search=` | `calendar.view` |
| GET | `/calendar/sessions` | `calendar.view` |
| GET | `/calendar/upcoming?days=14` | `calendar.view` |
| POST | `/calendar/sessions/conflicts` | `calendar.create` or `calendar.edit` |
| POST | `/calendar/sessions` | `calendar.create` (+ `calendar.assign` with participants or a facilitator, + `calendar.publish` with `publish: true`) |
| GET | `/calendar/sessions/{session}` | `calendar.view` |
| PATCH | `/calendar/sessions/{session}` | `calendar.edit` (+ `calendar.assign` for participants or the facilitator) |
| DELETE | `/calendar/sessions/{session}` | `calendar.delete` (draft or cancelled only) |
| POST | `/calendar/sessions/{session}/publish` | `calendar.publish` |
| POST | `/calendar/sessions/{session}/reschedule` | `calendar.edit` |
| POST | `/calendar/sessions/{session}/cancel` | `calendar.edit` |
| POST | `/calendar/sessions/{session}/complete` | `calendar.edit` |
| PUT | `/calendar/sessions/{session}/participants` | `calendar.assign` |
| POST | `/calendar/sessions/{session}/invitations` | `calendar.invite` |
| GET | `/calendar/sessions/{session}/ics` | `calendar.view` |

**Business Coaches.** A person whose only role with calendar permissions is the Business Coach system role (not the
owner) sees, on these routes, only the published sessions they lead or are invited to (others: 403). `options` then
answers `own_sessions_only: true`; `facilitators` answers 403. On a session they are invited to (not leading),
`participants` is empty and `register_visible` is `false`. A second role with any `calendar.*` permission gives full
staff access (`own_sessions_only: false`). `GET /calendar/sessions/{session}` always carries `register_visible`.

### The session object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `title` | string | At most 200 characters |
| `activity_type` | string | `assessment`, `physical_meeting`, `virtual_meeting`, `interview`, `training`, `workshop`, `pitch_session`, `site_visit`, `group_exercise`, `mentorship_session`, `evaluation`, `final_selection` |
| `status` | object | `{value, label, color}`: `draft`, `scheduled`, `cancelled`, `completed` |
| `program` | object\|null | `{id, title}` |
| `round` / `round_id` | object\|integer\|null | The round it belongs to (detail: `{id, name, number}`) |
| `starts_at`, `ends_at` | string | ISO 8601, UTC |
| `local_start`, `local_end` | string | `YYYY-MM-DDTHH:MM` in `timezone` |
| `duration_minutes` | integer | 5 to 1440 |
| `timezone` | string | |
| `format` | string | `physical`, `virtual` or `hybrid` |
| `venue` | object\|null | `{name, address, map_url, latitude, longitude}` (physical and hybrid) |
| `virtual` | object\|null | `{url, notes}` (virtual and hybrid) |
| `facilitator` | object\|null | `{id, name, kind}`: `team` (a member) or `provider` (an external trainer or service provider) |
| `capacity` | integer\|null | The most people it invites |
| `counts` | object | `invited`, `expected`, `present`, `late`, `absent`, `excused` |
| `instructions` | string\|null | Detail only |
| `attendance_required` | boolean | Counts for the completion requirement (default `true`) |
| `checkin_method` | string | `qr`, `manual` or `both` (default) |
| `completion_rule` | string | `attended` (present or late, default) or `present_only` |
| `completion_notes` | string\|null | What completing it means |
| `reminders` | integer[] | Minutes before the start (null: the defaults, 1440 and 60) |
| `feedback_survey_id` | integer\|null | A survey of the organization (Surveys module) |
| `materials` | object[] | `{id, phase: before\|after, kind: link\|recording\|library_item, title, url, library_item_id}` |
| `participants` | object[] | The choices: `{type: cohort\|round\|application\|user\|guest, id, name, people?, email?}` |
| `sequence` | integer | Raised on every change people were told about (the calendar file's `SEQUENCE`) |
| `published_at`, `cancelled_at`, `cancel_reason`, `completed_at`, `created_by`, `created_at`, `updated_at` | | |

### GET /calendar/sessions

The organization calendar. Add `program_id` for a program calendar, `cohort_id` for a cohort calendar. Other filters:
`from`, `to` (days, `YYYY-MM-DD`, in your zone; default today and the next 30 days, at most 400), `round_id`, `status`,
`type`, `facilitator_id`, `search` (title or venue). Returns `{ items: [session summary], from, to }`.

### GET /calendar/upcoming

The dashboard: `today`, `this_week`, `drafts`, `needs_attendance` (started, not completed), `next` (the next 10) and
`waiting_for_attendance` (the last 10 started and not completed).

### POST /calendar/sessions

| Parameter | Type | Rules |
|---|---|---|
| `title`, `activity_type`, `date`, `start_time`, `duration_minutes`, `timezone`, `format` | | Required |
| `program_id`, `round_id` | integer | Optional, in your organization; a round places the session in its program |
| `venue_name`, `venue_address`, `map_url`, `latitude`, `longitude` | | A venue (name or address) is required for `physical` and `hybrid` |
| `virtual_url`, `virtual_notes` | | An `https://` link is required for `virtual` and `hybrid` |
| `facilitator_user_id` | integer | An active team member or the owner, or a service provider (or trainer) linked to the organization |
| `participants` | array | Up to 200 choices: `{type: "cohort", id}`, `{type: "round", id}` (its current applicants), `{type: "application", id}`, `{type: "user", id}` (on the team, a linked provider, or an applicant of your programs), `{type: "guest", name, email}` |
| `capacity`, `attendance_required`, `checkin_method`, `completion_rule`, `completion_notes`, `reminders`, `feedback_survey_id`, `instructions` | | Optional |
| `materials` | array | Up to 30: `{phase, kind, title, url}` or `{phase, kind: "library_item", id}` |
| `override_conflicts`, `override_reason` | | Save despite clashes (the reason is required and audited) |
| `publish` | boolean | Publish at once |

The start must be in the future. Saved as a `draft`: nobody is told until it is published.

```http
POST /api/v1/calendar/sessions
{
  "title": "Financial literacy workshop", "activity_type": "workshop", "program_id": 12,
  "date": "2027-01-11", "start_time": "09:00", "duration_minutes": 120, "timezone": "Africa/Nairobi",
  "format": "physical", "venue_name": "iHub Nairobi", "venue_address": "Senteu Plaza, Ngong Road",
  "facilitator_user_id": 88, "capacity": 30, "reminders": [1440, 60],
  "participants": [{ "type": "cohort", "id": 3 }, { "type": "guest", "name": "Wanjiru", "email": "wanjiru@example.com" }],
  "materials": [{ "phase": "before", "kind": "link", "title": "Cash flow basics", "url": "https://example.com/cashflow" }]
}
```

```json
{
  "success": true,
  "message": "Session saved.",
  "data": {
    "id": 41, "title": "Financial literacy workshop", "activity_type": "workshop",
    "status": { "value": "draft", "label": "Draft", "color": "neutral" },
    "program": { "id": 12, "title": "Youth Agri Fund" }, "round_id": null, "round": null,
    "starts_at": "2027-01-11T06:00:00+00:00", "ends_at": "2027-01-11T08:00:00+00:00",
    "local_start": "2027-01-11T09:00", "local_end": "2027-01-11T11:00", "duration_minutes": 120, "timezone": "Africa/Nairobi",
    "format": "physical",
    "venue": { "name": "iHub Nairobi", "address": "Senteu Plaza, Ngong Road", "map_url": null, "latitude": null, "longitude": null },
    "virtual": null,
    "facilitator": { "id": 88, "name": "Otieno Trainer", "kind": "provider" },
    "capacity": 30,
    "counts": { "expected": 26, "present": 0, "late": 0, "absent": 0, "excused": 0, "invited": 26 },
    "instructions": null, "attendance_required": true, "checkin_method": "both", "completion_rule": "attended",
    "completion_notes": null, "reminders": [1440, 60], "feedback_survey_id": null, "sequence": 0,
    "materials": [{ "id": 7, "phase": "before", "kind": "link", "title": "Cash flow basics", "url": "https://example.com/cashflow", "library_item_id": null }],
    "participants": [
      { "type": "cohort", "id": 3, "name": "Nairobi A", "people": 25 },
      { "type": "guest", "name": "Wanjiru", "email": "wanjiru@example.com" }
    ],
    "published_at": null, "cancelled_at": null, "cancel_reason": null, "completed_at": null,
    "created_by": { "id": 4, "name": "Brian Kamau" },
    "created_at": "04/01/2027 11:00:00", "updated_at": "04/01/2027 11:00:00"
  }
}
```

### Conflicts

Saving checks the organization's other open sessions at an overlapping time: the same **facilitator**, the same
**venue** (physical or hybrid; the name compared without case or extra spaces) or a shared **cohort**. A clash answers:

```json
{
  "success": false,
  "message": "This time clashes with other sessions.",
  "errors": {
    "code": "conflicts",
    "conflicts": [
      { "session_id": 40, "title": "Mentor clinic", "starts_at": "2027-01-11T06:30:00+00:00", "ends_at": "2027-01-11T07:30:00+00:00",
        "type": "venue", "detail": "The venue is already booked for this time." }
    ]
  }
}
```

Send the same body with `"override_conflicts": true, "override_reason": "Two rooms at iHub"` to save anyway (audited as
`conflict_overridden`). `POST /calendar/sessions/conflicts` gives the same list without saving, for live warnings in
the editor: `{date, start_time, duration_minutes, timezone, format?, venue_name?, facilitator_user_id?, cohort_ids?, session_id?}`.

### PATCH /calendar/sessions/{session}

Any field of `POST`. Rules by status:

| Status | What changes |
|---|---|
| `draft` | Everything, the time too |
| `scheduled` | Everything except the time (use reschedule). A change to the title, instructions, format, venue or link raises `sequence` and everyone gets an update with a new calendar file. New invitees get an invitation, removed ones a cancellation; a new facilitator is told, the old one too |
| `completed` | Only `materials` (recordings, post-session material) and `completion_notes` |
| `cancelled` | Nothing |

### Life cycle

| Action | Body | Effect |
|---|---|---|
| `POST .../publish` | | `draft` → `scheduled`; invitations (email with `.ics`, `METHOD:REQUEST`) and in-app notices to every invitee and the facilitator |
| `POST .../reschedule` | `date`, `start_time`, `duration_minutes?`, `timezone?`, `reason?`, `override_conflicts?`, `override_reason?` | New time; for a scheduled session `sequence` + 1 and everyone is told |
| `POST .../cancel` | `reason` (required) | `cancelled`; everyone gets a cancellation (`METHOD:CANCEL`) |
| `POST .../complete` | | After the start: `completed`; unmarked people become `absent`; other modules are told (`SessionCompleted`) |
| `DELETE ...` | | A draft or cancelled session only |
| `PUT .../participants` | `participants: [...]` | Replaces who is invited (marked attendance is never deleted) |
| `POST .../invitations` | `attendee_ids?` | Sends the invitation again (to everyone, or to these people) |
| `GET .../ics` | | The calendar file |

### Notices

| When | In-app link | Email |
|---|---|---|
| Invited, updated, rescheduled, cancelled, removed, reminder | participants `dashboard.entrepreneur.mySessions`; service providers `dashboard.serviceProvider.mySessions`; team members `dashboard.programOrg.calendarSession` (or `dashboard.programOrg.mySessions` when they facilitate) | With the calendar file; a guest's invitation carries their personal check-in link |
| A full session could not take a new cohort member | `dashboard.programOrg.calendarSession` (to its creator) | No |

### Google Calendar

Not connected yet (Q-18): the calendar files work with Google Calendar, Outlook and phones. `GET /calendar/options`
says `integrations.google_sync: false`.
