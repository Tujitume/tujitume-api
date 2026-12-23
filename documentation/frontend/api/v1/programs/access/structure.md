## Structure: units and member profiles

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/access/units?kind=` | `team.view` |
| POST | `/access/units` | `team.edit` |
| PATCH | `/access/units/{unit}` | `team.edit` |
| DELETE | `/access/units/{unit}` | `team.edit` |
| GET | `/access/members/{user}/profile` | `team.view` |
| PATCH | `/access/members/{user}/profile` | `team.edit` |

A **unit** is a department, a division or team, or an office or location (`kind`: `department`, `division`, `office`). Each member can belong to one unit of each kind, and has a job title, a staff number and a reporting manager.

### The unit object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `kind` | string | `department`, `division` or `office` |
| `name` | string | Unique within its kind (case is ignored) |
| `description` | string\|null | |
| `head` | object\|null | `{ id, name }`: an active member or the owner |
| `members_count` | integer | Members in it (offboarded members not counted) |

### GET /access/units

All units, by kind and name. `?kind=department` gives one kind only. Returns `{ "items": [unit, ...] }`.

### POST /access/units

| Parameter | Type | Rules |
|---|---|---|
| `kind` | string | Required: `department`, `division` or `office` |
| `name` | string | Required, at most 120 characters, unique within the kind |
| `description` | string | Optional, at most 500 characters |
| `head_user_id` | integer | Optional: an active member or the owner |

```http
POST /api/v1/access/units
{ "kind": "department", "name": "Finance", "description": "Payments and budgets", "head_user_id": 4 }
```

```json
{
  "success": true,
  "message": "Saved.",
  "data": {
    "id": 1, "kind": "department", "name": "Finance", "description": "Payments and budgets",
    "head": { "id": 4, "name": "Brian Kamau" }, "members_count": 0,
    "created_at": "22/12/2026 19:28:17", "updated_at": "22/12/2026 19:28:17"
  }
}
```

`PATCH` takes any of `name`, `description` and `head_user_id`. The kind does not change.

`DELETE` removes the unit. Its members keep their profiles without it, and the response says how many changed: `{ "members_updated": 1 }`.

### GET /access/members/{user}/profile

```json
{
  "success": true,
  "message": "Member profile.",
  "data": {
    "user_id": 5,
    "department": { "id": 1, "name": "Finance and Admin", "deleted": false },
    "division": null,
    "office": { "id": 2, "name": "Nairobi HQ", "deleted": false },
    "job_title": "Program Manager",
    "staff_number": "TJ-014",
    "manager": { "id": 4, "name": "Brian Kamau" },
    "last_sign_in_at": "20/12/2026 11:30:00",
    "offboarded_at": null,
    "offboard_reason": null
  }
}
```

`last_sign_in_at` comes from the audit log. `deleted: true` marks a unit that was deleted after it was set.

The response also has the member's biography, expertise, role profile fields and what is still to complete: see [Profiles](profiles.md#the-profile-details).

### PATCH /access/members/{user}/profile

Any of these (send `null` to clear one):

| Parameter | Type | Rules |
|---|---|---|
| `department_id`, `division_id`, `office_id` | integer\|null | A unit of that kind in this organization |
| `job_title` | string\|null | At most 120 characters |
| `staff_number` | string\|null | At most 60 characters, unique in the organization |
| `manager_user_id` | integer\|null | An active member or the owner. Not the person themselves, and no reporting loop |

Errors are `422` with `code: "invalid"` and a message under the field, for example `errors.manager_user_id: ["This would make a reporting loop."]`.

The same request can also change `biography`, `expertise` and `fields` ([Profiles](profiles.md#patch-accessmeprofile-and-patch-accessmembersuserprofile)). The member is told when someone else changes their profile.

### The Team list

While the engine is on, each row of `GET /api/v1/organizations/team-members` (both the plain list and the paged list) gains:

```json
"access": {
  "department": { "id": 1, "name": "Finance and Admin" },
  "division": null,
  "office": { "id": 2, "name": "Nairobi HQ" },
  "job_title": "Program Manager",
  "staff_number": "TJ-014",
  "manager": { "id": 4, "name": "Brian Kamau" },
  "last_sign_in_at": "20/12/2026 11:30:00",
  "offboarded_at": null,
  "extra_roles": [{ "assignment_id": 2, "role_id": 6, "name": "Finance Manager", "scope_type": "programs", "status": "active" }],
  "profile": { "biography": null, "expertise": ["Agri finance"], "to_complete": 1 }
}
```

`extra_roles[].status` and `profile` were added in Phase 10A (see [Profiles](profiles.md#the-team-list)).

While the engine is off, the rows are exactly as before, with no `access` field.
