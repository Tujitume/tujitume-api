## Members (participants)

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/cohorts/{cohort}/members` | `cohorts.view` |
| GET | `/cohorts/{cohort}/export` | `cohorts.export` |
| GET | `/cohorts/{cohort}/candidates` | `cohorts.edit` |
| POST | `/cohorts/{cohort}/members` | `cohorts.edit` |
| POST | `/cohorts/{cohort}/members/{member}/remove` | `cohorts.edit` |
| POST | `/cohorts/{cohort}/members/{member}/move` | `cohorts.edit` on both cohorts |

A member is an **application** of the cohort's program (and its applicant's account, when it has one). `{member}` is
the member row id.

### The member object

```json
{
  "id": 21,
  "cohort_id": 4,
  "active": true,
  "application": {
    "id": 31,
    "business_name": "Shamba Fresh",
    "contact_name": "Grace Achieng",
    "sector": "Agriculture",
    "status": { "value": "awarded", "label": "Awarded", "color": "success" },
    "funding_setup_status": { "value": "in_progress", "label": "In Progress", "color": "warning" }
  },
  "participant": { "id": 77, "name": "Grace Achieng", "email": "grace@example.org" },
  "joined_at": "23/12/2026 10:15:02",
  "left_at": null,
  "left_reason": null,
  "added_by": 1,
  "removed_by": null,
  "workspace": { "available": true, "application_id": 31 }
}
```

`workspace` opens the deal room: the app's route `dashboard.programOrg.programDealroomDetail` with `id` =
`application_id`. `available` is false until the application is awarded (a selected application has no deal room yet).

### GET /cohorts/{cohort}/members

`status`: `active` (default), `left` or `all`; `search`: words of the business or contact name. Answers `items` (at
most 1000, newest first) and the cohort's `stats`.

### GET /cohorts/{cohort}/export

The same filters. Answers `items` of flat rows (`business_name`, `participant`, `sector`, `application_status`,
`funding_setup_status`, `joined_at`, `left_at`, `left_reason`; no emails), at most 5000, and `truncated`. The app's
Export button builds the CSV, Excel, PDF or JSON file from them. Each export is audited (`cohort_exported`, with the
number of rows).

### GET /cohorts/{cohort}/candidates

The program's applications that may join: selected or awarded, and in no cohort of the program yet. `search` filters
by business or contact name. `items` of `{ id, business_name, contact_name, sector, status, funding_setup_status,
has_account }`.

### POST /cohorts/{cohort}/members

| Parameter | Type | Rules |
|---|---|---|
| `application_ids` | integer[] | Required, 1 to 200, no repeats |

```http
POST /api/v1/cohorts/4/members
{ "application_ids": [31, 32, 40] }
```

```json
{
  "success": true,
  "message": "2 participants added.",
  "data": {
    "added": [{ "id": 21, "application": { "id": 31 } }, { "id": 22, "application": { "id": 32 } }],
    "skipped": [{ "application_id": 40, "reason": "not_eligible" }],
    "stats": { "members": 2, "left": 0, "capacity": 15, "seats_left": 13 }
  }
}
```

Each id is added or skipped with a reason: `not_found` (not an application of this program), `not_eligible` (not
selected or awarded), `already_member`, `in_another_cohort`. When nothing can be added the answer is `422
nothing_added` with `errors.skipped`. Someone who left this cohort before gets their row back (`left_at` cleared).

### POST /cohorts/{cohort}/members/{member}/remove

| Parameter | Type | Rules |
|---|---|---|
| `reason` | string | Required, 3 to 500 characters. Kept for the organization (member row and audit log); the participant is told they left, not why |

### POST /cohorts/{cohort}/members/{member}/move

| Parameter | Type | Rules |
|---|---|---|
| `to_cohort_id` | integer | Required. Another `draft` or `active` cohort of the same program, with a free seat |
| `reason` | string | Optional, 3 to 500 characters (default "Moved to …") |

The member leaves this cohort and joins the other; answers the new member row.

| Error `code` | Status | When |
|---|---|---|
| `not_found` | 404 | The member is not in this cohort, or the target cohort is not yours |
| `already_left` | 422 | Removing or moving someone who already left |
| `cohort_closed` | 422 | The cohort (or the target) is completed or archived |
| `cohort_full` | 422 | Not enough seats (`errors.seats_left`) |
| `same_cohort`, `other_program` | 422 | Moving to the same cohort, or to another program's cohort |

**Example.** Grace's business needs evening sessions. `POST /cohorts/4/members/21/move`
`{"to_cohort_id":5,"reason":"Prefers evening sessions"}`: she leaves *Nakuru intake*, joins *Nakuru evening*, and gets
the notice "You moved from the cohort Nakuru intake to Nakuru evening in Youth Agri Fund 2027."
