## Requests

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/approvals/inbox` | Anyone on the team (their own decisions) |
| GET | `/approvals/requests` | Anyone on the team (`approvals.view` sees all) |
| GET | `/approvals/requests/{request}` | The submitter, anyone asked to decide it, or `approvals.view` |
| GET | `/approvals/requests/{request}/history` | The same |
| POST | `/approvals/requests/{request}/decide` | The approver whose turn it is |
| POST | `/approvals/requests/{request}/resubmit` | The submitter |
| POST | `/approvals/requests/{request}/cancel` | The submitter |
| POST | `/approvals/requests/{request}/retry` | The submitter |

A request is made by the module whose action needs approval (the funding release answers `202` with its id). It never comes from a form on this API.

### The request object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `label` | string | What it is ("Release of KES 750,000 for milestone 2 of Duka Hub") |
| `permission`, `module`, `action` | string | The action approved |
| `status` | string | `pending`, `returned`, `approved`, `rejected`, `cancelled`, `voided` |
| `round` | integer | 1, then +1 at each resubmission |
| `program_id` | integer\|null | |
| `subject` | object | `{type, id}`, e.g. `{"type":"program_milestone","id":41}` |
| `context` | object | The values conditions test: `amount`, `currency`... |
| `submitted_by`, `submitted_at`, `decided_at` | | |
| `bypassed` | boolean | Approved at once (the submitter holds a bypass role) |
| `action_status`, `action_error` | string\|null | After approval: `running`, `done`, `failed` (with the reason) |
| `voided_reason` | string\|null | `subject_changed` or `subject_deleted` |
| `current_steps` | object[] | The active steps: `{id, position, name, due_at}` |

The detail adds `payload`, `template` (`{id, name, version, current_version, prevent_self_approval}`), every `steps[]` of every round (status, rule, approvers with `source`: `role`, `person`, `escalation`, `fallback`, `reassigned`, `delegate`, and their `decisions`), `my_decision` (your seat when it is your turn: the step, whether it needs a signature or a comment, the fields you may edit, on whose behalf) and `can` (`decide`, `resubmit`, `cancel`, `retry`).

### GET /approvals/inbox

The decisions waiting for you, oldest first.

```json
{
  "success": true,
  "message": "Your pending decisions.",
  "data": {
    "count": 1,
    "items": [
      {
        "request_id": 7,
        "step_id": 19,
        "label": "Release of KES 750,000 for milestone 2 of Duka Hub",
        "permission": "funding.pay",
        "program_id": 4,
        "step": { "position": 2, "name": "Program Manager", "checkpoint": false, "requires_signature": false, "comment_required": false },
        "round": 1,
        "submitted_by": "Achieng Odhiambo",
        "submitted_at": "23/12/2026 10:20:11",
        "waiting_since": "23/12/2026 10:20:11",
        "due_at": "25/12/2026 10:20:11",
        "overdue": false,
        "source": "role",
        "on_behalf_of": null
      }
    ]
  }
}
```

### GET /approvals/requests

Filters: `status` (one status, or `open` for pending and returned), `scope` (`all` with `approvals.view`, `mine`, `assigned`; default: all for `approvals.view`, else yours and the ones you were asked to decide), `permission`, `subject_type` + `subject_id` (e.g. `program_milestone` and its id), `page`, `per_page` (up to 100). Returns `{ items, meta: { page, per_page, total, last_page, scope } }`.

### GET /approvals/requests/{request}/history

Its audit entries, oldest first: `{ items: [{ id, action, actor: {id, name}, changes, created_at }] }`.

### POST /approvals/requests/{request}/decide

| Parameter | Type | Rules |
|---|---|---|
| `decision` | string | Required: `approve`, `reject`, `return` |
| `comment` | string | Up to 5000. Required to reject or return, and to approve when the step says so |
| `signature_name` | string | Your full name as on your account, when the step needs a signature |
| `edits` | object | `field` → new value, only the step's editable fields, only when approving |
| `step_id` | integer | Optional: which of your steps, when two parallel steps both wait for you |

Returns the request detail. When it was the last approval, the action runs at once and `action_status` says how it went.

| Error `code` | Status | When |
|---|---|---|
| `not_an_approver` | 403 | Not your turn, already decided, or you lost the role or access |
| `self_approval` | 403 | You submitted it |
| `not_pending` | 422 | Already decided, returned, withdrawn or void |
| `comment_required` | 422 | `errors.comment` |
| `checkpoint_no_reject` | 422 | Return it instead |
| `signature_mismatch` | 422 | `errors.signature_name` |
| `edit_not_allowed` | 422 | `errors.edits.{field}` |
| `subject_changed` | 409 | The record changed since it was submitted: the request is now void |

### POST /approvals/requests/{request}/resubmit

For a `returned` request. Optional `payload` (only keys the request already has) and `comment`. The record is read again (its snapshot and context: a lowered amount may need fewer steps) and the steps of the **same template version** start again as round N+1. Usually you do not call this yourself: releasing the milestone again resubmits it.

### POST /approvals/requests/{request}/cancel

Withdraws an open request (optional `reason`). The approvers who were waiting are told.

### POST /approvals/requests/{request}/retry

For an approved request whose action failed (for example, the program wallet was short when the last approval came). Every check runs again; the action still runs only once.

**Example.** Wanjiru (Program Manager) opens her inbox and sees "Release of KES 750,000 for milestone 2 of Duka Hub". She sends `POST /approvals/requests/7/decide` with `{"decision":"approve"}`. The request stays `pending`: it is now the Finance Manager's turn. When Otieno (Finance Manager) approves with `{"decision":"approve","signature_name":"Otieno Kamau"}`, the request becomes `approved`, the release runs as the person who asked for it, and `action_status` is `done`.
