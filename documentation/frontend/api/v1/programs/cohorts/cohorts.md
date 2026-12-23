## Cohorts

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/cohorts/programs` | `cohorts.view` |
| GET | `/cohorts` | `cohorts.view` |
| POST | `/cohorts` | `cohorts.create` on the program |
| GET | `/cohorts/{cohort}` | `cohorts.view` on the cohort |
| PATCH | `/cohorts/{cohort}` | `cohorts.edit` on the cohort |
| POST | `/cohorts/{cohort}/archive` | `cohorts.edit` on the cohort |
| DELETE | `/cohorts/{cohort}` | `cohorts.delete` on the cohort |

### The cohort object

| Field | Type | Notes |
|---|---|---|
| `id` | integer | |
| `program` | object | `{ id, title }` |
| `name` | string | 2 to 120 characters, unique in the program |
| `description` | string or null | up to 2000 characters |
| `status` | object | `{ value, label, color }`; `value` is `draft`, `active`, `completed` or `archived` |
| `starts_on`, `ends_on` | string or null | in the reader's date format |
| `starts_on_value`, `ends_on_value` | string or null | the same dates as `YYYY-MM-DD`, for edit forms |
| `capacity` | integer or null | null: no limit |
| `members_count` | integer | current members |
| `created_by` | integer or null | user id |
| `can` | object | what the signed-in person may do: `edit`, `delete`, `export`, `assign`, `add_members` |
| `stats` | object | detail, create, change and archive answers only (below) |

`stats`: `members`, `left`, `capacity`, `seats_left` (null without a capacity), `by_application_status`
(`approved`, `awarded`, `in_monitoring`, `completed`: how many current members are at each), `funding_setup_completed`.

```json
{
  "success": true,
  "message": "Cohort.",
  "data": {
    "id": 4,
    "program": { "id": 12, "title": "Youth Agri Fund 2027" },
    "name": "Nakuru intake",
    "description": "Farmers around Nakuru, first year.",
    "status": { "value": "active", "label": "Active", "color": "success" },
    "starts_on": "01/02/2027",
    "ends_on": "30/06/2027",
    "starts_on_value": "2027-02-01",
    "ends_on_value": "2027-06-30",
    "capacity": 15,
    "members_count": 3,
    "created_by": 1,
    "created_at": "23/12/2026 10:12:40",
    "updated_at": "23/12/2026 10:12:40",
    "can": { "edit": true, "delete": true, "export": true, "assign": true, "add_members": true },
    "stats": {
      "members": 3, "left": 1, "capacity": 15, "seats_left": 12,
      "by_application_status": { "approved": 0, "awarded": 2, "in_monitoring": 1, "completed": 0 },
      "funding_setup_completed": 1
    }
  }
}
```

### GET /cohorts/programs

The programs whose cohorts the person may see (the program picker): `items` of `{ id, title, status, cohorts_count,
can_create }`. Someone with a role for some programs or cohorts gets only those programs.

### GET /cohorts

| Query | Notes |
|---|---|
| `program_id` | one program |
| `status` | `draft`, `active`, `completed` or `archived` |
| `search` | words of the name |

Answers `items` (cohort objects without `stats`, newest first, at most 500) and `stats`: `cohorts`, `by_status`,
`participants` (current members of the listed cohorts) and, with `program_id`, `eligible_without_cohort` (selected or
awarded applications of the program not in any cohort yet).

### POST /cohorts

| Parameter | Type | Rules |
|---|---|---|
| `program_id` | integer | Required. A program of your organization |
| `name` | string | Required. 2 to 120 characters, unique in the program |
| `description` | string | Optional, up to 2000 |
| `status` | string | Optional: `draft` (default), `active` or `completed` |
| `starts_on`, `ends_on` | string | Optional, `YYYY-MM-DD`; the end not before the start |
| `capacity` | integer | Optional, 1 to 100000 |

Returns `201` with the cohort.

### PATCH /cohorts/{cohort}

Any of `name`, `description`, `status` (`draft`, `active`, `completed`), `starts_on`, `ends_on`, `capacity`. The
program cannot change. The capacity cannot go below the current members (`422 capacity_too_low`). An archived cohort
cannot change (`422 cohort_archived`).

### POST /cohorts/{cohort}/archive

Every current member leaves (reason "Cohort archived"), the status becomes `archived`, and the cohort can no longer
change or take members. Staff keep their role (to read its history).

### DELETE /cohorts/{cohort}

Super Admins and Admins (`cohorts.delete`). Members leave (reason "Cohort deleted"), the roles given for the cohort
stop reaching it (the last cohort of a role takes the role), and the cohort disappears from every list.

| Error `code` | Status | When |
|---|---|---|
| `not_found` | 404 | Not a cohort or program of your organization, or a cohort your roles do not reach |
| `forbidden` | 403 | You see the cohort but may not do this |
| `duplicate_name` | 422 | The program already has a cohort with this name |
| `invalid_dates` | 422 | The end date is before the start date |
| `capacity_too_low` | 422 | Below the current members |
| `cohort_archived` | 422 | Changing or archiving an archived cohort |
