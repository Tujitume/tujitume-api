# Site visits in person or online (Phase 10D)

**Switch:** the meetings module (`MEETINGS_MODULE_ENABLED`, needs the access engine on) for the **program's**
organization. While it is off, assigning, showing, accepting, declining and submitting a visit answer exactly as
before, the visit resource has no new keys, and the three new routes below answer **404**.

All routes: Sanctum, under `/api/v1/programs`. The older visit routes are in [Site visits](../monitoring/site-visits.md).

## Assign: new optional fields

`POST /monitoring/checkpoints/{checkpoint}/site-visit/assign`

| Field | Rule |
|---|---|
| `visit_type` | `in_person` (default) or `online` |
| `start_time` | `HH:MM`; required for `online` |
| `timezone` | any time zone name (default: the owner's own zone, then `Africa/Nairobi`) |
| `duration_minutes` | `30`, `60` (default), `90` or `120` |
| `meeting_link` | full URL, up to 500; kept only for `online` |

A meeting is booked (host: the officer, invitee: the business, status `accepted`, linked as `site_visit`) once the
checkpoint is **sent** and the visit has a date and a time. Online: always, with the link (or none yet). In person:
only when the business is told about the visit (`should_notify_applicant`) and the visit has a location or a pin; the
meeting is at that place. Changing the date, time, type, length or link moves the same meeting; giving the visit to
another officer cancels it and books a new one.

Refusals at assign (sent checkpoint only, nothing saved): `422` with `errors.code` = `clash` (the officer or the
business already has a meeting then) or `in_past`. At send, these never stop the send (the visit just has no meeting).

## The visit resource (module on)

`GET /monitoring/site-visits/{visit}` and every route that returns a visit (also `site_visit` inside a checkpoint)
add:

```json
{
  "meetings_enabled": true,
  "visit_type": "online",
  "start_time": "10:00",
  "timezone": "Africa/Nairobi",
  "duration_minutes": 60,
  "meeting_link": "https://meet.example.com/abc",
  "starts_at": "2027-01-12T07:00:00+00:00",
  "meeting": { "id": 300, "group_key": "…", "status": "accepted", "date": "2027-01-12", "time": "10:00",
               "timezone": "Africa/Nairobi", "starts_at": "…", "duration_minutes": 60, "place_type": "online",
               "link": "https://meet.example.com/abc", "location_address": null },
  "meeting_rules": { "can_change": true, "can_set_link": true },
  "cancelled_at": null,
  "cancel_reason": null
}
```

`meeting` is null while there is none. `can_change`: the visit is scheduled, not declined, and its report is not
handed in yet. `can_set_link`: online, `can_change`, and the checkpoint is sent.

## New routes

| Method | Endpoint | Who (route permission) | Body |
|---|---|---|---|
| PATCH | `/monitoring/site-visits/{visit}/schedule` | Program team (`monitoring.assign`) | `start_date`, `start_time` (required), `visit_type`, `timezone`, `duration_minutes`, `meeting_link` |
| POST | `/monitoring/site-visits/{visit}/cancel` | Program team (`monitoring.assign`) | `reason` (optional, ≤500) |
| PATCH | `/monitoring/site-visits/{visit}/meeting-link` | The assigned officer (`@assignee`) | `meeting_link` (required URL, ≤500) |

Each answers `200` with the visit (the resource above). Refusals (`errors.code`):

- `404 not_found`: module off, or the visit belongs to another organization.
- `403 forbidden`: the person is on the team but may not set visits. `403 not_allowed`: the owner calling meeting-link.
- `422 not_changeable`: report handed in, visit cancelled or declined. `422 not_sent`: the checkpoint is not sent
  (meeting-link). `422 link_not_allowed`: not online, or no longer changeable. `422 clash` / `in_past` (schedule).

Rules:

- **Reschedule** works before and after the officer accepts, until the report is handed in. The officer does not have
  to accept again. Changing the officer stays the assign route (blocked after acceptance, as before).
- **Cancel** sets the visit `cancelled` (with `cancelled_at`, `cancelled_by`, `cancel_reason`), ends the officer's
  order (`work_status` `rejected`), cancels the meeting. The officer then cannot accept, decline or propose a fee
  (`422`). Assigning the visit again starts it over with a new meeting.
- The officer **declining** cancels the meeting. Deleting the checkpoint cancels it too.
- **Submit** of an online visit ignores `gps_lat` / `gps_lng` (no location check; the project location is kept).

## Notices and emails

- Business: the "site visit planned" email now has the date, time, time zone, length, and the link (online) or the
  address (in person). When the meeting moves or is cancelled, the meeting's own "changed" / "cancelled" notice goes
  out.
- Officer: `site_visit.changed` ("Site Visit Moved") when the owner moves a visit with no meeting change to tell, and
  `site_visit.cancelled` ("Site Visit Cancelled", with the reason).

## Audit

`site_visit_rescheduled`, `site_visit_cancelled`, `site_visit_link_set` (record type `site_visit`), old and new values.
A link is stored as its site only (for example `meet.example.com`), because links can carry passcodes. The meeting
itself is audited by the meetings module (`meeting_set`, `meeting_changed`, `meeting_cancelled`).

## Frontend

`src/components/programs/siteVisits/` (card, forms, helpers), API calls in `src/api/programs` and actions in the
monitoring store (`rescheduleSiteVisit`, `cancelSiteVisit`, `setSiteVisitLink`). Strings: `modules/siteVisits.json`.
