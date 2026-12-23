# Access API v1 (roles, permissions and the team)

**Base URL:** `/api/v1/access`

The access engine decides who in a program organization may do what. It is **off by default**. While it is off, every route on this page answers `404`, nothing in the rest of the API changes, and the Team page works exactly as before.

It is switched on per organization by a Tujitume admin at `/admin/access-engine` (or for every organization with `ACCESS_ENGINE_ALL_ORGANIZATIONS`), and only when `ACCESS_ENGINE_ENABLED=true`.

All routes need Sanctum authentication. They are for program organization accounts (user type 4): the owner and team members.

| Area | Reference |
|---|---|
| Your own access, the permission catalog | [Me and catalog](me-and-catalog.md) |
| System and custom roles | [Roles](roles.md) |
| Extra roles given to a member, and their scope | [Member roles](member-roles.md) |
| Departments, divisions, offices; member profiles | [Structure](structure.md) |
| Biography, expertise, the profile fields of a role | [Profiles](profiles.md) |
| Offboarding a member and moving their work | [Offboarding](offboarding.md) |
| Moving the organization to a new owner | [Ownership transfer](ownership-transfer.md) |

## How access works

Every person has one **base role**: the role on the Team page (`super_admin`, `editor`, `viewer`, or `business_coach`, which was `internal_reviewer`). The organization **owner** holds everything.

On top of the base role, a person can hold **extra roles**:
- the system role **Admin** (manages the team and everything else, except withdrawing money and deleting programs);
- any **custom role** the organization creates (for example Finance Manager, M&E Officer, Trainer).

A person's access is the **union** of their base role and their extra roles. Nothing is ever taken away by an extra role.

A **permission** is `module.action`, for example `programs.edit`, `funding.pay` or `team.invite`. Read the modules and permissions (147 in Phase 10, including the `configure` and `duplicate` actions) from the [catalog](me-and-catalog.md).

Each permission inside a role has a **scope**:

| Scope | Reaches |
|---|---|
| `organization` | Everything of that kind in the organization |
| `assignment` | What the role was given for: the whole organization, only some programs, or only some cohorts (set when the role is given; cohorts with [Cohort Management](../cohorts/README.md)) |
| `assigned` | Only work given to the person by name and accepted (a Business Coach's applications) |
| `own` | Only records the person created |

**Example.** Wanjiru is an Editor. The owner gives her the custom role *Finance Manager* (`funding.view` organization-wide, `funding.pay` with scope `assignment`) for the program *Youth Agri Fund*. Wanjiru can now see funding across the organization, but she can pay milestones only in *Youth Agri Fund*. Her Editor access stays exactly as it was.

## Safeguards

These hold whatever role a person has:

| Rule | Error `code` | Status |
|---|---|---|
| Nobody changes their own access | `self_change` | 422 |
| The owner's access is never changed | `owner` | 422 |
| Only the owner or a Super Admin gives or takes Super Admin, or changes a Super Admin | `super_admin_protected` | 403 |
| Nobody gives a permission they do not hold themselves | `self_escalation` | 403 |
| Bringing a member back (activate, re-invite) follows the rules for giving their roles | as above | |
| The last Super Admin cannot be removed, demoted or offboarded | `last_super_admin` | 422 |
| System roles cannot be edited, deleted or switched off (clone them instead) | `locked` | 422 |
| A role people still hold cannot be deleted | `role_in_use` | 422 |
| An inactive role cannot be given, delegated or handed over | `role_inactive` | 422 |
| Only the owner or a Super Admin switches off or on a role a Super Admin holds | `super_admin_protected` | 403 |

A change applies at once: the person's cached access is replaced on the next request, and their open browser is told (see [Realtime](#realtime)). Ending someone's access (deactivate, remove, offboard) also deletes all their sign-in tokens.

## Errors

Errors use the common envelope. `errors.code` says what happened; field messages sit under the field name, where a validation error puts them.

```json
{
  "success": false,
  "message": "This would make a reporting loop.",
  "errors": {
    "code": "invalid",
    "manager_user_id": ["This would make a reporting loop."]
  }
}
```

A route the person's roles do not allow returns `403` with the permission it needs:

```json
{
  "success": false,
  "message": "You do not have permission to do this.",
  "errors": { "code": "forbidden", "permission": "roles.view" }
}
```

| Status | When |
|---|---|
| 401 | Not signed in |
| 403 | The person's roles do not allow it (`forbidden`), or a safeguard above |
| 404 | The engine is off for the organization, or the record is not in the person's organization (`not_found`) |
| 422 | Invalid input (`invalid`, or Laravel's validation format), or a safeguard above |
| 429 | Too many changes (see Rate limits) |

## Rate limits

| Routes | Limit |
|---|---|
| Every change (POST, PATCH, DELETE) | 30 a minute per person (`ACCESS_CHANGES_PER_MINUTE`) |
| Starting an ownership transfer and entering its code | 5 every 10 minutes per person |

## Your access on `/users/me`

While the engine is on, `GET /api/v1/users/me` (user type 4) gains one field, `access`. Its shape is the same as [`GET /access/me`](me-and-catalog.md). While the engine is off the field is absent. Use it to show or hide buttons. The server still checks every request.

## The Team list

While the engine is on, every row of `GET /api/v1/organizations/team-members` gains an `access` object (department, division, office, job title, staff number, manager, last sign-in, offboarding date, extra roles, and a short profile: biography, expertise, how many fields are to complete). See [Structure](structure.md#the-team-list).

## Realtime

When a person's access changes, their private channel `notifications.{userId}` receives the event `AccessChanged`:

```json
{ "version": 7, "sign_out": false }
```

`sign_out: true` means their access ended: sign the browser out. Otherwise reload `GET /access/me` and redraw.

## Audit

Every change is written to the organization's audit log (`GET /api/v1/organizations/audit-logs`) with old and new values. The actions are:
- roles: `role_created`, `role_updated`, `role_deleted`, `role_status_changed`, `role_given`, `role_changed`, `role_taken`;
- profile fields: `profile_field_created`, `profile_field_updated`, `profile_field_deleted`;
- structure and profiles: `unit_created`, `unit_updated`, `unit_deleted`, `profile_updated`;
- offboarding: `offboarded`;
- ownership transfer: `transfer_started`, `transfer_confirmed`, `transfer_accepted`, `transfer_cancelled`;
- other: `feature_switched`, and `access_refused` for refused team, role or money attempts.

Codes and passwords are never written.

## Dates

Dates follow the account's date format, as in every API response (for example `22/12/2026 19:28:17`).
