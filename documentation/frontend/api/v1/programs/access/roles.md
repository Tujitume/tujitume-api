## Roles

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/access/roles` | `roles.view` or `team.assign` |
| GET | `/access/roles/{role}` | `roles.view` |
| POST | `/access/roles` | `roles.create` |
| POST | `/access/roles/{role}/clone` | `roles.duplicate` |
| PATCH | `/access/roles/{role}` | `roles.edit` |
| PATCH | `/access/roles/{role}/status` | `roles.edit` |
| DELETE | `/access/roles/{role}` | `roles.delete` |

The fields a role adds to its holders' profiles have their own routes: see [Profiles](profiles.md).

The owner, Super Admins and Admins hold these. A role is either a **system role** or a **custom role**:
- **System roles** are the same for every organization and locked: Super Admin, Admin, Editor, Viewer and Business Coach. Clone one to change it.
- **Custom roles** belong to one organization.

### The role object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `key` | string | `super_admin`, `admin`, `editor`, `viewer`, `business_coach`, or a key made from a custom role's name |
| `name`, `description` | string | |
| `is_system` | boolean | A system role |
| `locked` | boolean | Cannot be edited or deleted (system roles) |
| `status` | string | `active` or `inactive`. System roles are always `active`. An inactive role gives nothing and cannot be given |
| `assignable` | boolean | Can be given as an extra role now: not a base role, and active. Base roles are set on the Team page instead |
| `based_on_role_id` | integer\|null | The role it was cloned from |
| `permissions` | object | `permission` → scope (`organization`, `assignment`, `assigned`, `own`) |
| `permission_count` | integer | |
| `holders_count` | integer | People holding it, as a base role or an extra role. The owner counts as a Super Admin |

### GET /access/roles

System roles first (Super Admin, Admin, Editor, Viewer, Business Coach), then custom roles by name. Returns `{ "items": [role, ...] }`.

### GET /access/roles/{role}

The role, plus `holders` (who holds it and how) and `profile_fields` (the fields it adds to its holders' profiles, see [Profiles](profiles.md)).

```json
{
  "success": true,
  "message": "Role.",
  "data": {
    "id": 6,
    "key": "finance_manager",
    "name": "Finance Manager",
    "description": "Pays approved milestones.",
    "is_system": false,
    "locked": false,
    "status": "active",
    "assignable": true,
    "based_on_role_id": null,
    "permissions": { "funding.pay": "assignment", "funding.view": "organization", "wallet.view": "organization" },
    "permission_count": 3,
    "holders_count": 1,
    "created_at": "22/12/2026 19:28:16",
    "updated_at": "22/12/2026 19:28:16",
    "holders": [
      { "id": 5, "name": "Wanjiru Mwangi", "email": "wanjiru@example.org", "as": "extra", "scope_type": "organization", "programs": [], "cohorts": [] }
    ],
    "profile_fields": []
  }
}
```

`as` is `base` (their Team page role) or `extra` (given on top). `programs` lists the program ids of a role given for programs; `cohorts` lists `{ id, name }` of a role given for cohorts (Cohort Management).

### POST /access/roles

| Parameter | Type | Rules |
|---|---|---|
| `name` | string | Required, at most 120 characters, unique in the organization |
| `description` | string | Optional, at most 500 characters |
| `permissions` | object | Required. `permission` → scope. At least one, at most 200 |
| `based_on_role_id` | integer | Optional. Recorded only; the permissions sent are what count |

Every permission needs its module's `view`, plus anything listed in the catalog's `requires`. Nobody can put a permission in a role that they do not hold themselves.

```http
POST /api/v1/access/roles
{
  "name": "Finance Manager",
  "description": "Runs the money side of programs.",
  "permissions": { "funding.view": "organization", "funding.pay": "assignment", "wallet.view": "organization" }
}
```

Returns `201` with the role object.

| Error `code` | Status | When |
|---|---|---|
| `invalid` | 422 | Unknown permission or scope, or a missing requirement (`"Funding.pay needs funding.view."`, under `errors.permissions`) |
| `name_taken` | 422 | Another role has this name |
| `limit` | 422 | The organization has reached its custom role limit |
| `self_escalation` | 403 | The role contains permissions the person does not hold. `errors.missing` lists them |

### POST /access/roles/{role}/clone

Copies any role, system roles included, into a new custom role with the same permissions. Optional body: `name` (default "Copy of {name}") and `description`. Returns `201`.

It needs `roles.duplicate` (before Phase 10A it needed `roles.create`). To copy a role and change its permissions at the same time, use `POST /access/roles` with `based_on_role_id`, which needs `roles.create`. Nobody can copy a role holding permissions they do not hold themselves (`403 self_escalation`).

### PATCH /access/roles/{role}

Any of `name`, `description`, `permissions` (the full new map). It applies at once to everyone holding the role, and they are told. System roles answer `422 locked`.

### PATCH /access/roles/{role}/status

Switches a custom role off or back on: `{ "status": "inactive" }` or `{ "status": "active" }`. Returns the role object.

While a role is inactive:
- it gives nothing, to anyone who holds it as an extra role or through a delegation;
- it cannot be given (`POST /access/members/{user}/roles`), delegated or handed over: `422 role_inactive`;
- the people who hold it keep it. They get the access back as soon as the role is activated again.

Every holder (direct or through a delegation) is refreshed at once (`AccessChanged`) and told. The change is audited as `role_status_changed` with the old and new status and how many people hold the role.

| Error `code` | Status | When |
|---|---|---|
| `locked` | 422 | A system role: they are always active |
| `super_admin_protected` | 403 | Someone who is not the owner or a Super Admin switches a role that a Super Admin holds |
| `self_escalation` | 403 | Activating a role holding permissions the person does not hold |
| `invalid` | 422 | `status` is not `active` or `inactive` |

Sending the status the role already has changes nothing.

### DELETE /access/roles/{role}

Deletes a custom role nobody holds. Otherwise `422 role_in_use` with `errors.holders`, the number of people holding it.

**Example.** The owner wants a Trainer role that can see programs and cohorts and run the calendar:
1. `POST /access/roles` with `{"name":"Trainer","permissions":{"programs.view":"assignment","cohorts.view":"assignment","calendar.view":"assignment","calendar.create":"assignment","calendar.edit":"assignment"}}`.
2. Give it to the trainer for their programs on [Member roles](member-roles.md).
