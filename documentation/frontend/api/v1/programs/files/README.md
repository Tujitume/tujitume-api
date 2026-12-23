# Secure files (uploads and downloads in Library and Group messaging)

Library items and group message attachments are kept by one shared file service. This page explains how an upload
behaves, what a file looks like in a response, how to show or download it, and the errors to handle. The upload and
list routes themselves belong to each module (see the Library and Group messaging pages); this page is what they
have in common.

## How an upload behaves

1. The app sends the file in a module's upload route (`multipart/form-data`, field `file` unless the module says
   otherwise).
2. The API checks it at once:
   - **uploads on**: a virus scanner must be set up on the server. Until then every upload is refused with
     `uploads_off` (text messages and links still work);
   - **size**: the module's limit (20 MB unless the module or organization chooses another);
   - **type**: decided from the file's real content, not its name or the browser's type. The extension and the
     content must agree, inside the types the module allows. Programs, scripts, web pages, office files with
     macros, SVG images with scripts and names that hide another type (`cv.php.pdf`) are refused.
3. The file is saved in quarantine with status `pending_scan`, and the virus scan starts.
4. When the scan ends the status becomes `clean` (the file can be opened), `infected` (deleted, the organization's
   audit trail records it) or `failed` (the scanner could not check it; it is never opened).

On most servers the scan finishes before the upload answers, so the response already says `clean`. When the scan
runs in the background, the response says `pending_scan`: show "Checking for viruses…" and reload the item (or
wait for the module's realtime event) until the status changes.

### Allowed types

A module allows some of these groups:

| Group | Extensions |
|---|---|
| `document` | pdf, doc, docx, odt, rtf, txt |
| `image` | jpg, jpeg, png, gif, webp, bmp, heic, heif, svg (no scripts) |
| `video` | mp4, m4v, mov, webm, mkv, avi, 3gp, mpeg, mpg |
| `audio` | mp3, wav, ogg, opus, m4a, aac, amr, weba |
| `spreadsheet` | xlsx, xls, ods, csv |
| `presentation` | pptx, ppt, odp |
| `archive` | zip, 7z, rar, gz, tar |

Use the module's list for the file picker's `accept`, but always expect the API to refuse a file anyway (its content
decides).

## A file in a response

Modules put this object wherever a file appears (for example `attachments[]` or `file`):

| Field | Type | Meaning |
|---|---|---|
| `id` | integer | The file's id |
| `uuid` | string | Its public id |
| `name` | string | The cleaned file name (no folders, no hidden characters) |
| `mime` | string | The real type, from the content (`application/pdf`, `image/png`...) |
| `size` | integer | Bytes |
| `status` | string | `pending_scan`, `clean`, `infected` or `failed` |
| `scanned_at` | string or null | When the scan ended, in the account's date format |

```json
{
  "id": 412,
  "uuid": "9b6f0c8e-5d0a-4c1e-9a52-1f7a3c2b8e10",
  "name": "Ripoti ya Mwaka 2026.pdf",
  "mime": "application/pdf",
  "size": 482113,
  "status": "clean",
  "scanned_at": "23/12/2026 09:14:02"
}
```

Status colours come from the usual status meta (`stored_file` in the status list): `pending_scan` warning, `clean`
success, `infected` and `failed` danger.

## Showing or downloading a file

Modules give a short-lived **signed link** (for example `download_url` or `preview_url`) after checking the person
may see the file:

```
GET /api/v1/secure-files/{uuid}?expires=1798010042&signature=4f1c...  (&inline=1 for a preview)
```

- No sign-in header is needed, so it works in `<img src>`, `<video src>`, `<audio src>`, `<a href download>` and
  `window.open`.
- The link lasts a few minutes (the module chooses, at most 2 hours). Do not store it: ask the module again for a new
  one when it has expired (`403`).
- Changing anything in the link (the uuid, `inline`, the expiry) breaks its signature (`403`).
- Preview links (`inline=1`) open in the browser only for images, video, audio and PDF; anything else downloads.
- Video and audio support seeking (`Range` requests).
- The response is sent with `Content-Disposition` (the cleaned name, always with the file's real extension),
  `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store` and a sandboxing `Content-Security-Policy`.

## Errors

Upload refusals use the common error envelope, with the message also under `errors.file`, so a form shows it under
the file field:

```json
{
  "success": false,
  "message": "Files of type .dwg are not allowed here. Allowed: .pdf, .doc, .docx, .odt, .rtf, .txt.",
  "errors": { "code": "file_type", "file": ["Files of type .dwg are not allowed here. Allowed: .pdf, .doc, .docx, .odt, .rtf, .txt."] }
}
```

| `code` | Status | When | What to show |
|---|---|---|---|
| `uploads_off` | 422 | No virus scanner is set up on the server yet | Hide or disable the upload button when the module says uploads are off; otherwise the message |
| `file_type` | 422 | The type is not allowed, the content does not match the name, a program or script, macros, an unsafe SVG, a hidden double extension, an empty file | The message |
| `file_too_large` | 422 | Over the limit; `errors.max_kb` gives the limit in KB | The message |
| `file_invalid` | 422 | The upload did not arrive completely | "Try again" |
| `file_not_saved` | 503 | Storage was not reachable | "Try again" |
| `file_not_ready` | 409 | Opening a file still being scanned | "Still checking for viruses, try again in a moment" |
| `file_blocked` | 423 | Opening an infected file, or one the scan could not check | "This file was blocked by the virus check" |
| `not_found` | 404 | The file was deleted, or never existed | "File not found" |
| — | 403 | A signed link that expired or was changed | Ask the module for a new link |
| — | 429 | Too many downloads from one address in a minute | Wait and retry |

## Example

Amina attaches `Mpango wa Biashara.pdf` to a group message.

1. The upload answers `201` with the attachment `{ "name": "Mpango wa Biashara.pdf", "status": "clean", ... }` and a
   `download_url`.
2. Baraka opens the group: the app lists the attachment and links it to `download_url`; the browser downloads
   `Mpango wa Biashara.pdf`.
3. Later Baraka clicks the same link again after 10 minutes: `403`. The app reloads the message list, which gives a
   fresh link.
4. If Amina had renamed `setup.exe` to `Mpango.pdf`, the upload would have answered `422` with
   `errors.code = "file_type"` and the message "Programs and scripts cannot be uploaded." under the file field.
