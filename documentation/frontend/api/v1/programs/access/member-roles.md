## Member roles (extra roles and their scope)

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/access/members/{user}/roles` | `team.assign` |
| POST | `/access/members/{user}/roles` | `team.assign` |
| PATCH | `/access/members/{user}/roles/{assignment}` | `team.assign` |
| DELETE | `/access/members/{user}/roles/{assignment}` | `team.assign` |

`{user}` is the member's user id. A member of another organization answers `404`.

The base role (Super Admin, Editor, Viewer, Business Coach) is still changed on the Team page (`POST /api/v1/programs/update-user`). Here you give **extra roles**: Admin, or a custom role.

### GET /access/members/{user}/roles

```json
{
  "success": true,
  "message": "Member roles.",
  "data": {
    "member": { "id": 5, "name": "Wanjiru Mwangi", "email": "wanjiru@example.org", "status": "active" },
    "base_role": { "key": "editor", "id": 3, "name": "Editor" },
    "roles": [
      {
        "id": 2,
        "role": { "id": 6, "key": "finance_manager", "name": "Finance Manager", "is_system": false, "deleted": false },
        "scope_type": "programs",
        "programs": [{ "id": 1, "title": "Youth Agri Fund 2027" }],
        "assigned_by": 1,
        "created_at": "22/12/2026 19:28:17",
        "updated_at": "22/12/2026 19:28:17"
      }
    ],
    "permissions": { "applications.view": ["organization"], "funding.pay": ["programs"] }
  }
}
```

`permissions` is the member's resulting access (base role plus extra roles), in the same shape as [`/access/me`](me-and-catalog.md).

### POST /access/members/{user}/roles

| Parameter | Type | Rules |
|---|---|---|
| `role_id` | integer | Required. Admin, Super Admin or a custom role of this organization |
| `scope_type` | string | Required. `organization`, `programs`, or `cohorts` (custom roles only, while [Cohort Management](../cohorts/README.md) is on) |
| `program_ids` | integer[] | Required when `scope_type` is `programs`: programs of this organization, at most 200 |
| `cohort_ids` | integer[] | Required when `scope_type` is `cohorts`: cohorts of this organization, at most 200. The answer then lists them under `cohorts` (`{ id, name, program_id }`) |

```http
POST /api/v1/access/members/5/roles
{ "role_id": 6, "scope_type": "programs", "program_ids": [1] }
```

Returns `201` with the assignment, as in the list above. The scope matters only for permissions whose scope is `assignment`. Team, wallet and billing permissions are organization-wide, so a role given for some programs does not reach them.

| Error `code` | Status | When |
|---|---|---|
| `self_change` | 422 | Changing your own roles |
| `owner` | 422 | The organization owner |
| `super_admin_protected` | 403 | Giving Super Admin, or changing a Super Admin, without being the owner or a Super Admin |
| `self_escalation` | 403 | The role holds permissions the person giving it does not hold (for programs: on those programs) |
| `base_role` | 422 | Editor, Viewer and Business Coach are base roles: set them on the Team page |
| `duplicate` | 422 | The member already holds this role: change its scope instead |
| `role_inactive` | 422 | The role is switched off ([role status](roles.md#patch-accessrolesrolestatus)); activate it first |
| `member_ended` | 422 | The member was deactivated or offboarded |
| `not_found` | 422 | A program or cohort is not in the organization |

### PATCH /access/members/{user}/roles/{assignment}

Changes the scope: `scope_type` (required) and `program_ids` or `cohort_ids`. Same errors as above.

### DELETE /access/members/{user}/roles/{assignment}

Takes the extra role. Taking the last Super Admin answers `422 last_super_admin`.

**Example.** Brian (a Super Admin) makes Peter, a Viewer, the M&E officer of one program:
1. `POST /access/roles` `{"name":"M&E Officer","permissions":{"monitoring.view":"assignment","monitoring.approve":"assignment"}}` returns role `9`.
2. `POST /access/members/7/roles` `{"role_id":9,"scope_type":"programs","program_ids":[12]}`.
3. Peter's browser gets `AccessChanged` and reloads `/access/me`. Its `programs` shows `{"monitoring.approve":[12]}`, so the *Approve* button appears on program 12 only.
