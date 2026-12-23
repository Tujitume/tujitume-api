## Deliverables and contracts

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/trainers/{trainer}/deliverables?status=` | `providers.view` |
| POST | `/trainers/{trainer}/deliverables` | `providers.edit` |
| PATCH | `/trainers/{trainer}/deliverables/{deliverable}` | `providers.edit` |
| POST | `/trainers/{trainer}/deliverables/{deliverable}/review` | `providers.edit` |
| DELETE | `/trainers/{trainer}/deliverables/{deliverable}` | `providers.delete` |
| GET | `/trainers/{trainer}/deliverables/{deliverable}/download` | `providers.view` |
| GET | `/trainers/{trainer}/contracts` | `providers.edit` |
| POST | `/trainers/{trainer}/contracts` | `providers.edit` |
| PATCH | `/trainers/{trainer}/contracts/{contract}` | `providers.edit` |
| DELETE | `/trainers/{trainer}/contracts/{contract}` | `providers.delete` and `providers.edit` |
| GET | `/trainers/{trainer}/contracts/{contract}/download` | `providers.edit` |

### The deliverable object

| Field | Type | Description |
|---|---|---|
| `id`, `trainer_id` | integer | |
| `title` | string | At most 160 characters |
| `description` | string\|null | |
| `due_on` | date\|null | `Y-m-d` |
| `status` | string | `pending`, `submitted`, `accepted`, `returned` |
| `overdue` | boolean | Pending or returned after the due date |
| `program_id`, `cohort_id` | integer\|null | |
| `submission` | object\|null | `{ url, note, file: {name}\|null, submitted_at, on_time }` |
| `review` | object\|null | `{ comment, reviewed_at }` |

The flow: staff add it (`pending`, the trainer is told) → the trainer submits a link, a note or a file (`submitted`, its creator is told) → staff **accept** (`accepted`) or **return** with a comment (`returned`, the trainer is told and submits again). A reminder goes to the trainer two days before the due date (once).

```http
POST /api/v1/trainers/3/deliverables/21/review
{ "decision": "return", "comment": "Add the attendance list." }
```

```json
{
  "success": true,
  "message": "Sent back.",
  "data": {
    "id": 21, "trainer_id": 3, "title": "Session report", "description": null, "due_on": "2027-01-24", "status": "returned", "overdue": false,
    "program_id": 12, "cohort_id": null,
    "submission": { "url": "https://docs.example.com/report", "note": null, "file": null, "submitted_at": "23/01/2027 15:40:02", "on_time": true },
    "review": { "comment": "Add the attendance list.", "reviewed_at": "24/01/2027 08:01:10" },
    "created_at": "20/01/2027 10:00:00"
  }
}
```

### The contract object (only with `providers.edit`)

| Field | Type | Description |
|---|---|---|
| `title` | string | Required when creating |
| `fee_amount` | number | Required when creating, 0 or more, two decimals |
| `currency` | string | Three letters. Default: the program's currency, else your organization's, else the platform's |
| `basis` | string | Required: `per_session`, `per_day`, `fixed` |
| `starts_on`, `ends_on` | date\|null | The period |
| `status` | string | `draft` (default), `active`, `completed`, `cancelled` |
| `document` | object\|null | `{ kind: "link", url }` or `{ kind: "file", name }` (send `document_url` or a multipart `file`) |
| `program_id` | integer\|null | |
| `notes` | string\|null | For staff only; not shown to the trainer |

```json
{
  "success": true,
  "message": "Contract added.",
  "data": {
    "id": 5, "trainer_id": 3, "title": "Workshop fee", "fee_amount": 25000, "currency": "KES", "basis": "per_day",
    "starts_on": "2027-01-01", "ends_on": "2027-06-30", "status": "active", "program_id": 12,
    "document": { "kind": "link", "url": "https://docs.example.com/contract" }, "notes": null,
    "created_at": "23/12/2026 10:30:00", "updated_at": "23/12/2026 10:30:00"
  }
}
```

`GET .../contracts` also returns `default_currency` and `uploads_on`. The trainer is told when a contract is added as active, or a draft becomes active (the notice never carries the amount); they see their non-draft contracts. Only drafts can be deleted; cancel the others (`status: cancelled`).

### Errors

| `code` | Status | When |
|---|---|---|
| `not_active` | 422 | The trainer has not accepted the invitation yet |
| `not_submitted` | 422 | Accepting or returning a deliverable that is not submitted |
| `self_review` | 422 | Nobody accepts or returns their own deliverable (an internal trainer who is also staff) |
| `invalid` | 422 | `comment` is required to return |
| `not_draft` | 422 | Deleting a contract that is not a draft |
| `uploads_off` | 422 | A file while the virus scanner is not set up |

### Audit

`trainer_deliverable_created`, `trainer_deliverable_updated`, `trainer_deliverable_submitted`, `trainer_deliverable_accepted`, `trainer_deliverable_returned`, `trainer_deliverable_deleted`; `trainer_contract_created`, `trainer_contract_updated`, `trainer_contract_deleted` with the amount, currency, basis, period and status, old and new. Amounts are never written to error logs.

**Example.** Amina adds "Session report", due 24 January. Wanjiru submits a link on the 23rd; Amina returns it ("Add the attendance list."). Wanjiru adds a note and submits again; Amina accepts it. In Wanjiru's performance it counts as accepted and on time.
