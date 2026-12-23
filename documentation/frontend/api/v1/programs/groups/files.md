## Files in groups

Files go through [Secure files](../files/README.md): typed from their real bytes, kept in quarantine, scanned for
viruses, and opened only when clean. Until a virus scanner is configured on the server (Q-17), uploads answer
`422 uploads_off`; text messages and links still work. `uploads_on` on the group tells the app whether to show the
attach button.

| Method | Endpoint | Who |
|---|---|---|
| POST | `/my/groups/{group}/attachments` | Members who may post (multipart, field `file`) |
| GET | `/my/groups/{group}/attachments/{attachment}?inline=1` | Members (sent files; your own unsent uploads) |
| GET | `/my/groups/{group}/files?kind=image\|video\|document` | Members |

Flow: upload the file, then send its id in `attachment_ids` with a message (with or without text). Uploads never sent
are deleted after a day.

### The attachment object

| Field | Type | Description |
|---|---|---|
| `id`, `message_id` | integer | `message_id` is null until sent |
| `kind` | string | `image`, `video`, `document` (documents, spreadsheets, presentations) |
| `name`, `mime`, `size` | | |
| `status` | string | `pending_scan`, `clean`, `infected`, `failed` |
| `url`, `download_url` | string\|null | 5-minute signed links (inline / download), only when `clean` |
| `uploaded_by`, `created_at` | | |

```json
{ "id": 9, "message_id": null, "kind": "document", "name": "Budget 2027.pdf", "mime": "application/pdf", "size": 48213,
  "status": "clean", "uploaded_by": 51,
  "url": "https://api.tujitume.com/api/v1/secure-files/4d1c...?inline=1&expires=1798020000&signature=...",
  "download_url": "https://api.tujitume.com/api/v1/secure-files/4d1c...?expires=1798020000&signature=...",
  "created_at": "23/12/2026 09:20:11" }
```

| Error `code` | Status | When |
|---|---|---|
| `uploads_off` | 422 | No scanner configured |
| `file_type` | 422 | A type the organization does not allow, or a file whose bytes do not match its name |
| `file_too_large` | 422 | Over the organization's limit (default 25 MB, at most 50 MB) |
| `file_not_ready` | 409 | Download while still being checked |
| `file_blocked` | 423 | Download of an infected or failed file |
| `not_found` | 404 | Not in this group, or its message was removed |

When the check of a file already sent finishes, the group gets a live `message_edited` event for its message, so
open conversations read it again and show the file (or that it was blocked). An infected file is blocked: the uploader is told and `group_attachment_blocked` is audited. Refused types and sizes
are audited the same way. Removing a message hides its files at once; they are deleted with its text 30 days later.

**Example.** Peter uploads `Week3.pptx` (`POST .../attachments`): `status` comes back `clean` within seconds. He sends
`{"body":"Slides","attachment_ids":[9]}`. Members open it from the message or from the group's Files list.
