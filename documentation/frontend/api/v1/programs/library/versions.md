## Versions and files

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/library/items/{item}/versions` | `library.view` |
| POST | `/library/items/{item}/versions` | `library.edit` |
| POST | `/library/items/{item}/versions/{version}/restore` | `library.edit` |
| POST | `/library/items/{item}/preview` | `library.view` |
| DELETE | `/library/items/{item}/change` | `library.edit` (the person who made the change) |

Every file or URL an item ever had is a **version**. Replacing the file adds a version: the item keeps its id, so every
link and notice that points to it keeps working, and the old files stay in the history.

Files go through Secure Files: the type is read from the bytes, the size is limited per content type, and every file waits
in quarantine until the virus scanner passes it (`pending_scan`). A new file becomes current only when it is clean; until
then the previous version keeps serving. An infected file is never served and the uploader is told.

**Approval of a new version (D-081).** When the item is `published` or `scheduled` and an approval template covers
`library.publish` for it, a new version (a file, a URL, or a restored old version) waits for approval: it is saved as
`pending_approval` (a file is scanned first) and the current version keeps being served to the audience. The item's
`pending_change` shows it. Approved, it becomes current (and `ask_again` takes effect then). Rejected or returned, it is
marked `rejected` or `returned` and the live version stays; withdrawn, or its file fails the scan, it is `cancelled`.
One change waits per item at a time (`change_pending`). Without a template it goes live at once, as before.

### The version object

| Field | Type | Description |
|---|---|---|
| `id`, `number` | integer | `number` counts from 1 per item |
| `kind` | string | `file` or `url` |
| `url` | string\|null | For `url` versions |
| `file` | object\|null | `{ name, mime, size }`. Never a path |
| `note` | string\|null | |
| `status` | string | `pending_scan`, `ready`, `infected`, `failed`; with an approval (D-081) `pending_approval`, `rejected`, `returned`, `cancelled` (withdrawn, or its file failed the scan) |
| `restored_from` | integer\|null | The version number it copies |
| `current` | boolean | In the versions list: the one people get |
| `created_by`, `created_at` | | |

### POST /library/items/{item}/versions

`multipart/form-data` with `file`, or JSON with `url` (for `link`, `video`, `recording`, `training`). Optional `note`, and
`ask_again` (`1`): everyone must acknowledge this version again (items that ask for an acknowledgement).

```json
{
  "success": true,
  "message": "New version added. It will replace the current one once its virus check is done.",
  "data": {
    "version": { "id": 80, "number": 2, "kind": "file", "url": null, "file": { "name": "budget-2027.xlsx", "mime": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "size": 48211 }, "note": "New rates", "status": "pending_scan", "restored_from": null },
    "item": { "id": 41, "version": { "number": 1 }, "pending_version": { "number": 2, "status": "pending_scan" } }
  }
}
```

Waiting for approval (D-081), the message is `Sent for approval. The current version stays live until it is approved.`,
`version.status` is `pending_approval` (or `pending_scan` while its file is scanned) and `item.pending_change` is set:

```json
{
  "success": true,
  "message": "Sent for approval. The current version stays live until it is approved.",
  "data": {
    "version": { "id": 81, "number": 3, "kind": "url", "url": "https://example.org/guide-2027", "file": null, "status": "pending_approval" },
    "item": { "id": 41, "version": { "number": 2 }, "pending_change": { "id": 7, "kind": "version", "status": "pending_approval", "version": { "number": 3 } } }
  }
}
```

### POST /library/items/{item}/versions/{version}/restore

Makes an old, clean version current again, as a new version (`restored_from` says which). Optional `note`. On a published
item that needs approval it waits for approval like any new version.

### DELETE /library/items/{item}/change

The person who made the change takes it back before it is decided (D-081): the change and its version become `cancelled`,
the approval request is withdrawn, and the live content stays. Returns the item. `404 not_found` when no change waits;
`403 not_submitter` for anyone else (they can wait for the decision).

### POST /library/items/{item}/preview

For staff, drafts included. `{ download?: boolean, version_id?: integer }` (default: the current version, inline; a version
waiting for approval opens too, so it can be reviewed; the audience only ever gets the current one). Not counted
in the analytics; a download is audited (`library_downloaded`, `as: "staff"`). The answer is the same as
[opening an item](my-library.md#post-mylibraryitemopen).

### Errors

| Status | `code` | When |
|---|---|---|
| 422 | `uploads_off` | No virus scanner is set up on the server |
| 422 | `file_type`, `file_too_large`, `file_invalid` | The file is not allowed for this content type |
| 422 | `invalid` | A FAQ takes no file; a file type takes no URL; neither a file nor a URL was sent |
| 422 | `file_not_ready` | Restoring a version that never passed its check |
| 422 | `change_pending` | A change to this published item already waits for approval |
| 403 | `not_submitter` | Withdrawing a change someone else made |
| 409 | `file_not_ready` | Previewing while the file is still being scanned |
| 423 | `file_blocked` | The file failed its check |
