# Cohort Management API v1

**Base URL:** `/api/v1/cohorts` (staff) and `/api/v1/my/cohorts` (participants)

Cohort Management is the new name of the **Program Deal Room** (Q-01). The deal room stays exactly as it was: one
workspace per awarded application (funding setup, checks, final approval, monitoring). Cohort Management adds
**cohorts**: groups of a program's participants, with dates, a capacity and their own staff. Each member's deal room
workspace opens from the cohort page.

The module is **off by default**. It works for an organization only when:
1. `COHORTS_MODULE_ENABLED=true` (the platform switch);
2. the [access engine](../access/README.md) is on for the organization;
3. a Tujitume admin switched Cohort Management on for it (Admin › Access engine), or `PROGRAM_MODULES_ALL_ORGANIZATIONS=true`.

While it is off, every route on these pages answers `404` (`errors.code: module_off`) and the deal room works as
before.

| Area | Reference |
|---|---|
| Cohorts: list, create, read, change, archive, delete | [Cohorts](cohorts.md) |
| Participants: list, add (one or many), remove, move, export | [Members](members.md) |
| Staff given a role for a cohort | [Staff](staff.md) |
| A participant's own cohorts | [My cohorts](my-cohorts.md) |

## Who may do what

| Permission | Super Admin, Admin | Editor | Viewer | Business Coach |
|---|---|---|---|---|
| `cohorts.view` (lists, details, members, staff) | yes | yes | yes | no |
| `cohorts.export` | yes | yes | yes | no |
| `cohorts.create` | yes | yes | no | no |
| `cohorts.edit` (change, archive, add, remove, move) | yes | yes | no | no |
| `cohorts.assign` (cohort staff) | yes | yes | no | no |
| `cohorts.delete` | yes | no | no | no |

Custom roles can hold these permissions for the whole organization, for some programs, for some cohorts, or for the
cohorts the person created (`own`).

**A role given for a cohort** (scope `cohorts`, see [Staff](staff.md)) reaches:
- the cohort, its members and the members' applications, milestones and other records (for each permission the role
  holds with scope `assignment`);
- the members' deal room workspaces (`GET /api/v1/programs/dealroom/applications/{application}` and the pages it opens);
- the cohort's program **for viewing only** (its name).

It never reaches the program's other applications or program-wide lists.

## Rules

| Rule | Error `code` | Status |
|---|---|---|
| Only applications of the cohort's program that are selected (`approved`) or in the deal room (`awarded`, `in_monitoring`, `completed`) can join | in `skipped`: `not_eligible` | |
| An application is in at most one cohort of its program at a time (use Move) | in `skipped`: `in_another_cohort` | |
| Members never exceed the capacity; a bulk add that does not fit is refused as a whole | `cohort_full` | 422 |
| Only `draft` and `active` cohorts take new members | `cohort_closed` | 422 |
| `archived` is final: every member leaves; only delete is left | `cohort_archived` | 422 |
| Cohort names are unique within a program | `duplicate_name` | 422 |
| The end date is not before the start date | `invalid_dates` | 422 |
| A cohort, member or person of another organization | `not_found` | 404 |
| A cohort you can see but may not change | `forbidden` | 403 |

## Errors

The common envelope: `errors.code` says what happened, field messages sit under the field name.

```json
{
  "success": false,
  "message": "This cohort has 3 seats left.",
  "errors": { "code": "cohort_full", "seats_left": 3 }
}
```

## Events and notices

- Every join and leave (add, re-add, remove, move, archive, delete) dispatches
  `App\Modules\Cohorts\Events\CohortMembershipChanged` (organization, program, cohort, user, application,
  `joined`/`left`) after the change is saved. Group messaging, the library and surveys listen to it.
- Participants get an in-app notice and an email when they are added, moved or removed (never the reason). Staff get
  one when they are given a role for a cohort.
- Every change is in the organization's audit log: `cohort_created`, `cohort_updated`, `cohort_archived`,
  `cohort_deleted`, `cohort_member_added`, `cohort_member_removed`, `cohort_member_moved`, `cohort_exported` (subject
  types `cohort`, `cohort_member`), and the access engine's `role_given`, `role_changed`, `role_taken` for staff.

## Easy example

Amina runs *Youth Agri Fund 2027*. Twelve businesses were awarded.
1. `POST /cohorts` `{"program_id":12,"name":"Nakuru intake","status":"active","starts_on":"2027-02-01","capacity":15}`.
2. `GET /cohorts/4/candidates` lists the twelve. `POST /cohorts/4/members` `{"application_ids":[31,32,33]}` adds three.
3. She makes Otieno (a Viewer) the cohort's facilitator: `POST /cohorts/4/staff` `{"user_id":9,"role_id":15}` (her
   custom role *Facilitator*). Otieno now sees the Nakuru intake and its three businesses' deal rooms, nothing else.
4. Each of the three businesses sees the cohort under **My cohorts** (`GET /my/cohorts`), with Otieno's name.
