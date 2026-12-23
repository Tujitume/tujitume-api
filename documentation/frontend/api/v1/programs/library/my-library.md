## My library

| Method | Endpoint | Who |
|---|---|---|
| GET | `/my/library` | Anyone signed in |
| GET | `/my/library/{item}` | A person the item is shared with |
| POST | `/my/library/{item}/open` | A person the item is shared with |
| POST | `/my/library/{item}/acknowledge` | A person the item is shared with |

The Library page of every dashboard: participants (entrepreneurs), Business Coaches, service providers and trainers,
and team members. It shows only **live** items shared with the signed-in person, from every organization where the
library is on. An item that is not shared with them, not live, revoked for them, or of an organization with the library
off answers `404`, whichever organization it belongs to.

### The shared item object

| Field | Type | Description |
|---|---|---|
| `id`, `type`, `title`, `description` | | |
| `organization` | string\|null | Who shared it |
| `category` | object\|null | `{ id, name }` |
| `tags` | string[] | |
| `has_file`, `file` | | `file`: `{ name, mime, size }` |
| `version` | integer\|null | The current version number |
| `allow_download` | boolean | `false`: view only |
| `required_reading`, `requires_acknowledgement` | boolean | |
| `published_at`, `expires_at`, `updated_at` | date | |
| `viewed` | boolean | You opened it |
| `acknowledged_at` | date\|null | Your acknowledgement of this version (or a later one) |
| `done` | boolean | Nothing left for you to do |

### GET /my/library

| Parameter | Description |
|---|---|
| `q` | Searches title, description and tags |
| `type`, `category_id`, `organization_id` | |
| `required=1` | Only what you still have to read or acknowledge |

Required items come first, then the newest.

```json
{
  "success": true,
  "message": "Your library.",
  "data": {
    "items": [
      {
        "id": 41, "type": "policy", "title": "Safeguarding policy", "description": "Read before the field visits.",
        "organization": "Kilimo Trust", "category": { "id": 2, "name": "Policies" }, "tags": ["safeguarding"],
        "has_file": true, "file": { "name": "safeguarding.pdf", "mime": "application/pdf", "size": 182044 }, "version": 2,
        "allow_download": false, "required_reading": true, "requires_acknowledgement": true,
        "published_at": "23/12/2026 10:15:00", "expires_at": null, "updated_at": "23/12/2026 10:15:00",
        "viewed": false, "acknowledged_at": null, "done": false
      }
    ],
    "outstanding": 1,
    "organizations": [{ "id": 3, "name": "Kilimo Trust" }],
    "categories": [{ "id": 2, "name": "Policies" }]
  }
}
```

### GET /my/library/{item}

The item, plus `body` (a FAQ's answer) and `url` (a link or video URL). Opening it counts as a view.

### POST /my/library/{item}/open

`{ download?: boolean }`. Returns what to show:

| `kind` | Fields |
|---|---|
| `text` | `body` (a FAQ) |
| `url` | `url` (a link or video URL), `version` |
| `file` | `url`: a signed link that lives 5 minutes and needs no sign-in (use it in `<img>`, `<video>`, `<iframe>` or a new tab); `expires_at`; `download`; `file`; `version` |

```json
{ "success": true, "message": "Link ready.", "data": { "kind": "file", "url": "https://api.tujitume.com/api/v1/secure-files/9d6c...?inline=1&expires=1766484000&signature=...", "expires_at": "23/12/2026 10:20:00", "download": false, "file": { "name": "safeguarding.pdf", "mime": "application/pdf", "size": 182044 }, "version": 2 } }
```

Without `download` the link shows the file in the browser. `download: true` gives a download link, only when
`allow_download` is true (else `403 view_only`), and is audited (`library_downloaded`). Ask for a new link each time; do not
store it.

### POST /my/library/{item}/acknowledge

"I have read and understood". Only for items with `requires_acknowledgement`, after opening it once. Recorded once per
version (calling it again changes nothing) and audited (`library_acknowledged`).

```json
{ "success": true, "message": "Thank you. Your acknowledgement is recorded.", "data": { "item_id": 41, "version": 2, "acknowledged_at": "23/12/2026 10:16:40" } }
```

| Status | `code` | When |
|---|---|---|
| 403 | `view_only` | Download of a view-only item |
| 404 | `not_found` | Not shared with you, not live, or revoked |
| 409 | `file_not_ready` | The file is being replaced and checked |
| 422 | `not_opened` | Open it before acknowledging |
| 422 | `no_acknowledgement` | The item asks for none |
| 423 | `file_blocked` | The file failed its virus check |

### Worked example

Peter is a participant of *Youth Agri Fund*. His dashboard's Library shows *Safeguarding policy* at the top, marked
"Required". He opens it (`GET /my/library/41`, then `POST /my/library/41/open`): the PDF shows in the page; there is no
download button because it is view only. He presses "I have read it" (`POST /my/library/41/acknowledge`); the item is
marked done and leaves his Pending drawer.
