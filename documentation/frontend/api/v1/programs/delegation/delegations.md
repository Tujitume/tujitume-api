# Delegations

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/delegation/mine` | any staff member |
| GET | `/delegation/options` | `delegation.create` |
| POST | `/delegation` | `delegation.create` |
| GET | `/delegation` | `delegation.view` |
| GET | `/delegation/{id}` | one of its two people, or `delegation.view` |
| POST | `/delegation/{id}/accept` | the recipient |
| POST | `/delegation/{id}/reject` | the recipient |
| POST | `/delegation/{id}/reclaim` | the delegator, or `delegation.delete` |

Writes are rate limited (30 a minute per person).

## The delegation object

| Field | Type | Notes |
|---|---|---|
| `id` | integer | |
| `kind` | string | `temporary` or `permanent` |
| `status` | string | See [statuses](README.md#statuses) |
| `effective` | boolean | A temporary one working right now |
| `from`, `to` | object | `{ id, name }`: the delegator and the recipient |
| `scope_type` | string | `organization`, `programs` or `cohorts` |
| `programs` | array | `[{ id, title }]` when `scope_type` is `programs` |
| `cohorts` | array | `[{ id, name, program_id }]` when `scope_type` is `cohorts` |
| `roles` | array | `[{ id, name }]`: the roles passed on (the name as it was when sent) |
| `include_approvals` | boolean | |
| `approval_request_ids` | array | Handover only: the tasks chosen (empty: all in its scope) |
| `move_programs` | boolean | Handover with programs only: the chosen programs the delegator created move to the recipient as creator |
| `starts_at`, `ends_at` | date or null | Temporary only |
| `note` | string or null | The delegator's message |
| `decision_note` | string or null | The recipient's reason when rejecting |
| `decided_at`, `started_at`, `ended_at` | date or null | |
| `end_reason` | string or null | `expired`, `reclaimed`, `cancelled`, `not_answered`, `member_left` |
| `can` | object | `{ accept, reject, reclaim, cancel }` for the person asking |
| `open` | boolean | Pending, or an active temporary one |
| `members_active` | boolean | Both people are still active members |

## GET /delegation/mine

```json
{
  "success": true,
  "message": "Your delegations.",
  "data": {
    "outgoing": [
      {
        "id": 7,
        "kind": "temporary",
        "status": "active",
        "effective": true,
        "from": { "id": 41, "name": "Amina Otieno" },
        "to": { "id": 52, "name": "Brian Mwangi" },
        "scope_type": "cohorts",
        "programs": [],
        "cohorts": [{ "id": 3, "name": "Cohort A", "program_id": 12 }],
        "roles": [{ "id": 9, "name": "Program Manager" }],
        "include_approvals": true,
        "approval_request_ids": [],
        "move_programs": false,
        "starts_at": "05/01/2027 00:00:00",
        "ends_at": "19/01/2027 23:59:59",
        "note": "On leave for two weeks",
        "decision_note": null,
        "decided_at": "23/12/2026 10:14:02",
        "started_at": "05/01/2027 00:00:00",
        "ended_at": null,
        "end_reason": null,
        "created_at": "23/12/2026 10:02:44",
        "can": { "accept": false, "reject": false, "reclaim": true, "cancel": false },
        "open": true,
        "members_active": true
      }
    ],
    "incoming": []
  }
}
```

## GET /delegation/options

What the person can pass on, and to whom (for the create form).

```json
{
  "success": true,
  "message": "What you can delegate.",
  "data": {
    "roles": [
      { "role_id": 9, "name": "Program Manager", "key": "program_manager", "is_system": false, "scope_type": "programs",
        "programs": [{ "id": 12, "title": "Youth Agri Fund" }], "cohorts": [], "delegable": true, "reason": null }
    ],
    "programs": [{ "id": 12, "title": "Youth Agri Fund" }],
    "cohorts": [{ "id": 3, "name": "Cohort A", "program_id": 12 }],
    "people": [{ "id": 52, "name": "Brian Mwangi", "email": "brian@example.org", "protected": false }],
    "approvals": { "available": true, "tasks": [{ "id": 88, "title": "Funding release: Duka Hub", "program_id": 12, "module": "funding", "since": "20/12/2026 09:00:00" }] },
    "max_days": 365,
    "kinds": ["temporary", "permanent"],
    "scope_types": ["organization", "programs", "cohorts"]
  }
}
```

`people.protected: true` marks Super Admins when the person asking is not one (they cannot delegate to them). Super Admin itself comes back with `delegable: false`.

## POST /delegation

| Parameter | Type | Rules |
|---|---|---|
| `to_user_id` | integer | Required. An active member of your organization |
| `kind` | string | Required. `temporary` or `permanent` |
| `starts_at` | date | Temporary. Optional (default now); not before today |
| `ends_at` | date | Required for temporary. After the start, at most 365 days later. A date alone means the end of that day |
| `scope_type` | string | Required. `organization`, `programs` or `cohorts` |
| `program_ids` | integer[] | Required with `programs` |
| `cohort_ids` | integer[] | Required with `cohorts` |
| `role_ids` | integer[] | Your extra roles to pass on |
| `include_approvals` | boolean | Your pending approval tasks in the scope |
| `approval_request_ids` | integer[] | Handover only: just these tasks |
| `move_programs` | boolean | Handover with programs only |
| `note` | string | Optional, at most 500 characters |

```http
POST /api/v1/delegation
{
  "to_user_id": 52,
  "kind": "temporary",
  "starts_at": "2027-01-05",
  "ends_at": "2027-01-19",
  "scope_type": "cohorts",
  "cohort_ids": [3],
  "role_ids": [9],
  "include_approvals": true,
  "note": "On leave for two weeks"
}
```

Answers `201` with the delegation (`status: pending`). The recipient is told in the app and by email.

## POST /delegation/{id}/accept

No body. A temporary delegation becomes `active` (working at once when its start has passed); a handover becomes `completed` and the roles and tasks move. The delegator is told.

## POST /delegation/{id}/reject

| Parameter | Type | Rules |
|---|---|---|
| `note` | string | Optional, at most 500 characters. Shown to the delegator |

## POST /delegation/{id}/reclaim

| Parameter | Type | Rules |
|---|---|---|
| `reason` | string | Optional, at most 500 characters |

A pending request becomes `cancelled`; an active temporary one becomes `reclaimed` and the recipient's delegated access ends at once.

## GET /delegation

Every delegation of the organization, newest first. Query: `status`, `kind`, `user_id` (either person), `per_page` (1 to 100), `page`. Answers `{ items, pagination }`.

## GET /delegation/{id}

The delegation plus `history`: its audit entries in order (`[{ id, action, actor_user_id, actor_name, changes, created_at }]`).

## Errors

| `code` | Status | When |
|---|---|---|
| `module_off` | 404 | The module is off for your organization |
| `not_found` | 404 | Another organization's delegation, a recipient outside your organization, or one you are not part of |
| `forbidden` | 403 | Missing the route's permission |
| See [Rules](README.md#rules) | | |

## Example: two weeks of leave

Amina is a Program Manager for *Youth Agri Fund* (a custom role with `delegation.create`). She goes on leave from 5 to 19 January.

1. She sends `POST /delegation` with `kind: temporary`, `scope_type: cohorts`, `cohort_ids: [3]` (Cohort A), `role_ids: [9]` and `include_approvals: true`.
2. Brian sees it in **Delegations › Received** and in his Pending drawer, and accepts.
3. On 5 January Brian can manage Cohort A as a Program Manager and decide Amina's approvals for that program. He cannot touch Cohort B, and Amina keeps her own access.
4. Amina comes back on 15 January and reclaims it: Brian's extra access ends at that moment. Had she not, it would have ended on 19 January at 23:59:59 by itself.
