## My calendar (participants and facilitators)

**Base URL:** `/api/v1/my/calendar`. For anyone signed in (applicants, service providers, team members). Only
published sessions of organizations with the module on; anything else answers `404`.

| Method | Endpoint | Who |
|---|---|---|
| GET | `/sessions?role=participant\|facilitator&from&to` | Your sessions (default: today and the next 60 days) |
| GET | `/sessions/{session}` | An invitee or the facilitator |
| GET | `/sessions/{session}/ics` | An invitee or the facilitator |
| POST | `/check-in` `{token}` | An invitee (the session's QR) |
| GET | `/sessions/{session}/attendance` | The facilitator |
| PATCH | `/sessions/{session}/attendance` `{marks}` | The facilitator |
| GET | `/sessions/{session}/checkin-code` | The facilitator |
| POST | `/sessions/{session}/complete` | The facilitator |

### The session object (audience)

The [session summary](sessions.md) plus:

| Field | Description |
|---|---|
| `organization` | `{id, name}` |
| `role` | `participant` or `facilitator` |
| `instructions`, `checkin_method`, `completion_rule` | |
| `materials` | Pre-reading; recordings and post-session material once completed (the facilitator sees all) |
| `feedback_survey_id` | Once completed |
| `my_attendance` | `{status, checked_in_at, method}` (participants) |
| `checkin` | `{opens_at, closes_at, open_now, qr}` |
| `cancel_reason` | When cancelled |
| `counts` | The facilitator only |

Participants never see who else is invited. An external facilitator's register shows names and statuses, no emails.

### Example

```http
GET /api/v1/my/calendar/sessions?from=2027-01-01&to=2027-01-31
```

```json
{
  "success": true,
  "message": "My sessions.",
  "data": {
    "items": [{
      "id": 41, "title": "Financial literacy workshop", "activity_type": "workshop",
      "status": { "value": "scheduled", "label": "Scheduled", "color": "info" },
      "starts_at": "2027-01-11T06:00:00+00:00", "local_start": "2027-01-11T09:00", "timezone": "Africa/Nairobi",
      "format": "physical", "venue": { "name": "iHub Nairobi", "address": "Senteu Plaza, Ngong Road", "map_url": null, "latitude": null, "longitude": null },
      "organization": { "id": 2, "name": "Kilimo Trust" }, "role": "participant",
      "my_attendance": { "status": { "value": "expected", "label": "Expected", "color": "neutral" }, "checked_in_at": null, "method": null },
      "checkin": { "opens_at": "2027-01-11T05:00:00+00:00", "closes_at": "2027-01-11T08:30:00+00:00", "open_now": false, "qr": true },
      "materials": [{ "id": 7, "phase": "before", "kind": "link", "title": "Cash flow basics", "url": "https://example.com/cashflow", "library_item_id": null }]
    }],
    "from": "2027-01-01T00:00:00+00:00", "to": "2027-01-31T23:59:59+00:00"
  }
}
```
