## Staff (roles given for a cohort)

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/cohorts/{cohort}/staff` | `cohorts.view` |
| GET | `/cohorts/{cohort}/staff/options` | `cohorts.assign` |
| POST | `/cohorts/{cohort}/staff` | `cohorts.assign` |
| DELETE | `/cohorts/{cohort}/staff/{assignment}` | `cohorts.assign` |

Cohort staff are team members given one of the organization's **custom roles** for the cohort. Behind the scenes it is
an [access engine](../access/member-roles.md) assignment with `scope_type: cohorts`; the same role for several cohorts
is one assignment with several cohorts. What the person may then do in the cohort is exactly the role's permissions
with scope `assignment` (for example `cohorts.view`, `applications.view`, `funding.view`, `monitoring.approve`).

### The staff object

```json
{
  "id": 14,
  "user": { "id": 9, "name": "Otieno Kamau", "email": "otieno@example.org" },
  "role": { "id": 15, "name": "Facilitator", "deleted": false },
  "cohort_ids": [4, 5],
  "assigned_by": 1,
  "updated_at": "23/12/2026 10:20:11"
}
```

### GET /cohorts/{cohort}/staff/options

What the form offers: `members` (active team members, without the owner, who holds everything, and without you: nobody
changes their own access) and `roles` (the organization's custom roles: `{ id, name, description, permissions,
reaches_cohort, can_give }`). `reaches_cohort` is false for a role with no program-work permission of scope
`assignment` (it would give nothing in a cohort); `can_give` is false when you do not hold all its permissions for this
cohort.

### POST /cohorts/{cohort}/staff

| Parameter | Type | Rules |
|---|---|---|
| `user_id` | integer | Required. A team member of your organization |
| `role_id` | integer | Required. A custom role of your organization |

Returns `201` with the staff object. The person's access changes at once and they get a notice.

### DELETE /cohorts/{cohort}/staff/{assignment}

The role stops reaching this cohort; if it was the last cohort of the assignment, the role is taken.

| Error `code` | Status | When |
|---|---|---|
| `self_change` | 422 | Giving yourself a role |
| `owner` | 422 | The organization owner |
| `super_admin_protected` | 403 | Changing a Super Admin without being the owner or a Super Admin |
| `self_escalation` | 403 | The role holds permissions you do not hold for this cohort (across the organization, for this cohort, or for its program) |
| `system_role` | 422 | Admin, Editor and the other system roles apply to the whole organization |
| `duplicate` | 422 | The person already holds the role for this cohort, or for the organization or programs (change that on the Team page) |
| `cohort_archived` | 422 | The cohort is archived |
| `not_found` | 404 | Not your organization's member, role, cohort or assignment |

**Example.** Otieno is a Viewer. `POST /cohorts/4/staff` `{"user_id":9,"role_id":15}` (role *Facilitator*:
`cohorts.view`, `applications.view`, `monitoring.view` with scope `assignment`). His browser reloads `/access/me`, whose
`cohorts` now says `{"applications.view":[4],"monitoring.view":[4]}`: he opens the Nakuru intake's members and their
deal rooms, and nothing of the program's other businesses.
