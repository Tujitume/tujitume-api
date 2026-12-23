## Items

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/library/meta` | `library.view` |
| GET | `/library/items` | `library.view` |
| GET | `/library/items/{item}` | `library.view` |
| POST | `/library/items` | `library.create` (and `library.assign` to share it at once) |
| PATCH | `/library/items/{item}` | `library.edit` |
| DELETE | `/library/items/{item}` | `library.delete` |
| POST | `/library/items/{item}/publish` | `library.publish` |
| POST | `/library/items/{item}/unpublish` | `library.publish` |
| POST | `/library/items/{item}/archive` | `library.publish` |

### The item object

| Field | Type | Description |
|---|---|---|
| `id` | integer | Never changes, even when its file is replaced |
| `type` | string | See [content types](README.md#content-types) |
| `title` | string | At most 200 characters |
| `description` | string\|null | At most 5,000 characters |
| `body` | string\|null | A FAQ's answer (only for `faq`) |
| `status` | string | `draft`, `pending_approval`, `scheduled`, `published`, `expired`, `archived` |
| `live` | boolean | Its audience sees it now |
| `program` | object\|null | `{ id, name }` |
| `cohort_id` | integer\|null | |
| `folder`, `category` | object\|null | `{ id, name }` |
| `tags` | string[] | Lower case, at most 20 |
| `publish_at`, `expires_at` | date\|null | When it goes live, when it ends |
| `published_at`, `archived_at` | date\|null | |
| `allow_download` | boolean | `false`: view only (inline), no download |
| `required_reading` | boolean | Shown first, and waits in the person's Pending drawer until opened |
| `requires_acknowledgement` | boolean | The person must confirm they read it |
| `ack_from_version` | integer | Acknowledgements of this version or later count |
| `version` | object\|null | The current [version](versions.md#the-version-object): the one people get |
| `pending_version` | object\|null | A newer file still being scanned (it replaces `version` once clean) |
| `version_count` | integer | |
| `audiences_count` | integer | |
| `approval_request_id` | integer\|null | The approval request, when one was needed |
| `review_note` | string\|null | The last reason it was rejected or returned |
| `pending_change` | object\|null | A change to the published item waiting for approval (D-081): `{ id, kind (content, version, audiences), status, title, body, body_changed, version, ask_again, audiences: [label], restore: [name], approval_request_id, created_by, created_at }`. The fields above still show the live content |
| `created_by` | object | `{ id, name }` |
| `can` | object | On `GET /items/{item}` only: `{ edit, publish, assign, delete, export }` for you |

### GET /library/meta

The types, statuses, audience types, file rules per type, `uploads_on`, and the programs (with their cohorts) you may
place items in (`library.create` or `library.edit` there):

```json
{
  "success": true,
  "message": "Library settings.",
  "data": {
    "types": ["document", "video", "link", "image", "template", "form", "policy", "training", "recording", "faq"],
    "url_types": ["link", "video", "recording", "training"],
    "statuses": ["draft", "pending_approval", "scheduled", "published", "expired", "archived"],
    "audience_types": ["organization", "cohort", "participants", "coaches", "trainers", "role", "user"],
    "files": { "document": { "types": ["document", "spreadsheet", "presentation"], "max_kb": 20480 }, "link": null, "faq": null },
    "uploads_on": true,
    "approvals_available": true,
    "link_minutes": 5,
    "retention_months": 24,
    "programs": [{ "id": 12, "name": "Youth Agri Fund" }],
    "cohorts": [{ "id": 3, "name": "Nakuru 2027", "program_id": 12 }]
  }
}
```

### GET /library/items

| Parameter | Description |
|---|---|
| `q` | Searches title, description and tags |
| `type`, `status` | One value each |
| `folder_id` | A folder id, or `none` for items in no folder |
| `category_id`, `tag`, `program_id`, `cohort_id` | |
| `required=1` | Required reading or acknowledgement only |
| `sort` | `updated_at` (default), `created_at`, `title`, `publish_at`; `direction` `asc` or `desc` |
| `page`, `per_page` | Default 25, at most 100 |

Returns `{ items, meta: { total, page, per_page, last_page }, stats: { draft, pending_approval, ... }, tags: [...] }`.
Only items your scope reaches are listed and counted.

### POST /library/items

JSON, or `multipart/form-data` when it carries a file.

| Parameter | Type | Rules |
|---|---|---|
| `type` | string | Required. Cannot change later |
| `title` | string | Required, at most 200 |
| `description` | string | Optional |
| `body` | string | A FAQ's answer, at most 20,000 |
| `url` | string | `http(s)` URL, for `link`, `video`, `recording`, `training` |
| `file` | file | For file types. Checked from its bytes and virus scanned |
| `note` | string | A note on the first version |
| `program_id`, `cohort_id`, `folder_id`, `category_id` | integer | Must be your organization's. A cohort sets its program; a program folder sets its program |
| `tags` | string[] | |
| `publish_at`, `expires_at` | date | `expires_at` after `publish_at`. Send ISO 8601 with a zone (`2026-12-24T07:00:00Z`) |
| `allow_download`, `required_reading`, `requires_acknowledgement` | boolean | `allow_download` defaults to `true`. Multipart may send `1`/`0` or `true`/`false` |
| `audiences` | array | Optional, as in [Audiences](audiences.md) |

```http
POST /api/v1/library/items
{
  "type": "link", "title": "KRA iTax portal", "url": "https://itax.kra.go.ke",
  "program_id": 12, "tags": ["tax"], "required_reading": true,
  "audiences": [{ "type": "participants", "target_id": 12 }]
}
```

```json
{
  "success": true,
  "message": "Saved.",
  "data": {
    "id": 41, "type": "link", "title": "KRA iTax portal", "description": null, "body": null,
    "status": "draft", "live": false,
    "program": { "id": 12, "name": "Youth Agri Fund" }, "cohort_id": null, "folder": null, "category": null,
    "tags": ["tax"], "publish_at": null, "expires_at": null, "published_at": null, "archived_at": null,
    "allow_download": true, "required_reading": true, "requires_acknowledgement": false, "ack_from_version": 1,
    "version": { "id": 77, "number": 1, "kind": "url", "url": "https://itax.kra.go.ke", "file": null, "note": null, "status": "ready", "restored_from": null, "created_by": { "id": 4, "name": "Brian Kamau" }, "created_at": "23/12/2026 10:15:00" },
    "pending_version": null, "version_count": 1, "audiences_count": 1, "approval_request_id": null, "review_note": null,
    "created_by": { "id": 4, "name": "Brian Kamau" }, "created_at": "23/12/2026 10:15:00", "updated_at": "23/12/2026 10:15:00"
  }
}
```

### PATCH /library/items/{item}

Any of `title`, `description`, `body`, `program_id`, `cohort_id`, `folder_id`, `category_id`, `tags`, `publish_at`,
`expires_at`, `allow_download`, `required_reading`, `requires_acknowledgement`. Changes to a live item apply at once,
except its material content below. Moving an item to another program or cohort needs your permission there too. Refused
while it waits for approval (`pending_approval`).

**Approval of changes (D-081).** When the item is `published` or `scheduled` and an approval template covers
`library.publish` for it, a new `title` or a FAQ's new `body` waits for approval: the other fields are saved at once, the
item keeps its old title and text (the audience sees them) and `pending_change` shows the new ones. The message is then
`Saved. The new title or text goes live once it is approved.`. Approved, they go live; rejected or returned, the old ones
stay. The person who made it can withdraw it (`DELETE /library/items/{item}/change`, see [versions](versions.md)). One
change waits per item at a time: another title, text, version or audience change is refused (`change_pending`) until it
is decided. Without a template, changes apply at once. A draft never waits: it is checked when it is published.

### POST /library/items/{item}/publish

Optional `publish_at` and `expires_at`. The item needs content (a ready file or URL, or a FAQ's text) and at least one
audience.

- No approval needed: `published` now (everyone it reaches is told), or `scheduled` when `publish_at` is in the future.
- The organization has an approval template for `library.publish` (for this program): `pending_approval`, and the
  message is `Sent for approval.`. When approved it is published (or scheduled); rejected or returned, it goes back to
  `draft` with `review_note`. A request returned for changes is sent again by calling publish again (its submitter only).

### POST /library/items/{item}/unpublish, /archive

`unpublish` takes a published, scheduled, expired or archived item back to `draft`. `archive` keeps it, hidden, as
`archived`. Neither deletes anything.

### DELETE /library/items/{item}

Soft delete: the item, its versions and its history stay in the database and the audit log.

### Worked example

Brian (Editor) wants every participant of *Youth Agri Fund* to read the new safeguarding policy by Friday.
1. `POST /library/items` (multipart) with `type=policy`, the PDF, `requires_acknowledgement=1`, `program_id=12` and
   `audiences[0][type]=participants&audiences[0][target_id]=12`.
2. The PDF is scanned; `version.status` becomes `ready`.
3. `POST /library/items/41/publish`. Each participant gets "Required reading in your library: Safeguarding policy", in the
   app and by email, and it waits in their Pending drawer.
4. On Thursday Brian opens `GET /library/items/41/analytics`: 18 of 25 have acknowledged; `waiting.people` lists the 7 others.
