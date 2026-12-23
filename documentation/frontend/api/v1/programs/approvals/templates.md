## Templates

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/approvals/options` | `approvals.view` |
| GET | `/approvals/templates` | `approvals.view` |
| GET | `/approvals/templates/{template}` | `approvals.view` |
| GET | `/approvals/templates/{template}/versions` | `approvals.view` |
| POST | `/approvals/templates` | `approvals.create` |
| PATCH | `/approvals/templates/{template}` | `approvals.edit` |
| POST | `/approvals/templates/{template}/activate` | `approvals.edit` |
| POST | `/approvals/templates/{template}/deactivate` | `approvals.edit` |
| DELETE | `/approvals/templates/{template}` | `approvals.delete` |
| POST | `/approvals/reassign` | `approvals.edit` |

A template says **which action** needs approval (a catalog permission such as `funding.pay`, `library.publish`, `applications.approve`), **where** (the whole organization, or one program: a program's own template wins over the organization's), and **the steps**. Only one template can be active for an action and scope. Every change to the definition saves a new **version**; a request always stays on the version it started with.

### The template object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `name`, `description` | string | |
| `permission`, `module`, `action` | string | `funding.pay`, `funding`, `pay` |
| `connected` | boolean | An adapter acts when it is approved (today: `funding.pay`). Other actions get their adapter as their module ships |
| `scope` | string | `organization` or `program` |
| `program_id`, `program_title` | integer\|null, string\|null | For a program template |
| `status` | string | `active` or `inactive` |
| `version` | integer | The current version |
| `open_requests` | integer | Requests still pending or returned |
| `definition` | object | The current version's definition (detail only, below) |
| `versions_count` | integer | Detail only |
| `created_by`, `updated_by` | object | `{id, name}` |

### The definition

| Field | Type | Description |
|---|---|---|
| `flow` | string | `sequential` (default) or `parallel` (every step at once) |
| `prevent_self_approval` | boolean | Default `true`: the submitter never decides their own request |
| `bypass_role_ids` | integer[] | Holders of these roles are approved at once (recorded as bypassed) |
| `steps` | object[] | 1 to 10 steps, in order |

Each step:

| Field | Type | Description |
|---|---|---|
| `name` | string | Required, up to 150 characters |
| `approver_role_ids` | integer[] | Access roles (system or custom) whose holders approve |
| `approver_user_ids` | integer[] | Named people (active team members). At least one role or person |
| `rule` | string | `one` (the first decision decides), `quorum` (N approvals), `all` (everyone; one reject rejects) |
| `quorum` | integer | 2 to 20, for `quorum` |
| `checkpoint` | boolean | A review stop: approve or return, never reject |
| `requires_signature` | boolean | Approving needs the approver's typed full name; the time and IP are stored |
| `comment_required` | boolean | Approving needs a comment (reject and return always do) |
| `can_edit`, `editable_fields` | boolean, string[] | Approvers may change these fields of the request's payload (only fields the action's adapter allows; none for `funding.pay`) |
| `parallel_with_previous` | boolean | Sequential flow: runs at the same time as the step before |
| `conditions` | object[] | `{field, operator, value}` on the request's context; operators `eq ne gt gte lt lte in not_in`. A step whose conditions fail is skipped. A value the request does not have counts as met |
| `condition_match` | string | `all` (default) or `any` |
| `due_hours` | integer | Deadline after the step starts (1 to 2160) |
| `reminder_hours` | integer | Remind every N hours, at most 3 times |
| `escalate_after_hours` | integer | Escalate once after N hours |
| `escalate_to_user_id` / `escalate_to_role_id` | integer | To a person or a role's holders (one of them) |

### GET /approvals/options

What the editor offers: `permissions` (each with `connected`, `context_fields` such as `amount` in KES for `funding.pay`, and `editable_fields`), `roles`, `members` (the active team), `programs`, `operators`, `rules`, `flows`, `max_steps`, `max_hours`.

### GET /approvals/templates

Filters: `permission`, `status` (`active`, `inactive`), `program_id`. Active templates first. Returns `{ "items": [template, ...] }`.

### POST /approvals/templates

| Parameter | Type | Rules |
|---|---|---|
| `name` | string | Required, up to 150 |
| `description` | string | Optional, up to 1000 |
| `permission` | string | Required. A catalog permission; not `approvals`, `roles`, `team`, `delegation` or `audit` |
| `program_id` | integer | Optional. One of your programs |
| `status` | string | Optional, `inactive` (default) or `active` |
| `definition` | object | Required (above) |

```http
POST /api/v1/approvals/templates
{
  "name": "Funding release",
  "permission": "funding.pay",
  "status": "active",
  "definition": {
    "steps": [
      { "name": "Owner check", "approver_user_ids": [1], "conditions": [{ "field": "amount", "operator": "lte", "value": 500000 }] },
      { "name": "Program Manager", "approver_role_ids": [12], "due_hours": 48, "reminder_hours": 24,
        "conditions": [{ "field": "amount", "operator": "gt", "value": 500000 }] },
      { "name": "Finance Manager", "approver_role_ids": [13], "requires_signature": true,
        "escalate_after_hours": 72, "escalate_to_user_id": 1,
        "conditions": [{ "field": "amount", "operator": "gt", "value": 500000 }] }
    ]
  }
}
```

```json
{
  "success": true,
  "message": "Approval template created.",
  "data": {
    "id": 3,
    "name": "Funding release",
    "description": null,
    "permission": "funding.pay",
    "module": "funding",
    "action": "pay",
    "connected": true,
    "program_id": null,
    "program_title": null,
    "scope": "organization",
    "status": "active",
    "version": 1,
    "open_requests": 0,
    "created_by": { "id": 1, "name": "Achieng Odhiambo" },
    "updated_by": { "id": 1, "name": "Achieng Odhiambo" },
    "created_at": "23/12/2026 10:15:02",
    "updated_at": "23/12/2026 10:15:02",
    "definition": {
      "flow": "sequential",
      "prevent_self_approval": true,
      "bypass_role_ids": [],
      "steps": [
        { "name": "Owner check", "approver_role_ids": [], "approver_user_ids": [1], "rule": "one", "quorum": null, "checkpoint": false,
          "requires_signature": false, "comment_required": false, "can_edit": false, "editable_fields": [], "parallel_with_previous": false,
          "conditions": [{ "field": "amount", "operator": "lte", "value": 500000 }], "condition_match": "all",
          "due_hours": null, "reminder_hours": null, "escalate_after_hours": null, "escalate_to_user_id": null, "escalate_to_role_id": null }
      ]
    },
    "versions_count": 1
  }
}
```

(The second and third steps are cut from the example.) Returns `201`.

| Error `code` | Status | When |
|---|---|---|
| `invalid` | 422 | A field is wrong; messages under `errors.permission`, `errors.program_id`, `errors.definition.steps.1.quorum`... |
| `template_conflict` | 422 | Created as `active` while another is active for the action and scope (`errors.template_id`) |

### PATCH /approvals/templates/{template}

Any of `name`, `description`, `permission`, `program_id`, `definition` (the whole new definition). A changed definition becomes version N+1; requests already open keep their version. `status` is changed only with activate / deactivate.

### GET /approvals/templates/{template}/versions

`{ "items": [{ id, version, current, definition, requests_count, created_by, created_at }] }`, newest first.

### POST /approvals/templates/{template}/activate · /deactivate

Activate answers `422 template_conflict` if another template is active for the same action and scope. Deactivating stops new requests; open requests continue on their version.

### DELETE /approvals/templates/{template}

Soft delete; its versions stay as history. `422 template_in_use` (with `errors.open_requests`) while requests are open.

### POST /approvals/reassign

Moves a person's open decisions to another active team member (an approver who left, or a stuck request).

| Parameter | Type | Rules |
|---|---|---|
| `from_user_id`, `to_user_id` | integer | Required, team members of your organization (else 404), different |
| `request_ids` | integer[] | Optional: only these requests |

Returns `{ "moved": 2 }`. Requests where the new person cannot decide (the submitter, or no access to the record) are left as they are.

**Example.** "Releases over KES 500,000 need the Program Manager, then the Finance Manager; smaller ones, the owner":
1. Make two custom roles on [Roles](../access/roles.md), each with `funding.view`, and give them to the right people.
2. `POST /approvals/templates` as above, with `"status": "active"`.
3. Releasing KES 750,000 now answers `202` and appears in the Program Manager's inbox ([Requests](requests.md)).
