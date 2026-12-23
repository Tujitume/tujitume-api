# Library API v1 (Program Library)

**Base URLs:** `/api/v1/library` (staff) and `/api/v1/my/library` (everyone the organization shares with)

One central library for an organization's documents, videos, links, images, templates, forms, policies, training
materials, recordings and FAQs. Staff place each item in the organization, a program or a cohort, and share it with the
people it is for. Each person sees only what is shared with them, on the **Library** page of their own dashboard.

The module is **off by default**. While it is off every route on this page answers `404` with `errors.code:
"module_off"`, and nothing else in the API changes. It needs `LIBRARY_MODULE_ENABLED=true`, the access engine on for
the organization, and the module switched on for it by a Tujitume admin (or `PROGRAM_MODULES_ALL_ORGANIZATIONS`).
`/my/library` checks only the platform switch: each item is shown only when the module is on for the item's organization.

File uploads also need a virus scanner on the server (Q-17). Without one, uploads answer `422 uploads_off`; links, FAQs
and video URLs still work. `GET /library/meta` says `uploads_on`.

| Area | Reference |
|---|---|
| Items: create, edit, list, publish, archive, delete | [Items](items.md) |
| Files and versions: upload, replace without breaking the link, restore, preview | [Versions and files](versions.md) |
| Who an item is for: audiences, sharing many at once, revoking access | [Audiences](audiences.md) |
| Folders and categories | [Folders and categories](folders.md) |
| Views, downloads, acknowledgements, CSV export | [Analytics](analytics.md) |
| The person's own Library page (every dashboard) | [My library](my-library.md) |

## Content types

| `type` | Content | File groups |
|---|---|---|
| `document`, `template`, `form`, `policy` | A file | documents, spreadsheets, presentations (20 MB) |
| `training` | A file or a URL | documents, spreadsheets, presentations, images, video, audio (200 MB) |
| `image` | A file | images (10 MB) |
| `video`, `recording` | A file or a URL (YouTube, Vimeo...) | video, audio (200 MB) |
| `link` | A URL (`http` or `https`) | none |
| `faq` | Text (`body`) | none |

The limits come from `config/library_module.php` (`LIBRARY_DOCUMENT_MAX_KB`, `LIBRARY_IMAGE_MAX_KB`, `LIBRARY_MEDIA_MAX_KB`).

## Statuses

| `status` | Meaning | Seen by its audience |
|---|---|---|
| `draft` | Being prepared | No |
| `pending_approval` | Waiting for an approval (the organization has an approval template for `library.publish`) | No |
| `scheduled` | Published, waiting for its `publish_at` | No |
| `published` | Live (until `expires_at`, when set) | Yes |
| `expired` | Its `expires_at` passed | No |
| `archived` | Taken away, kept | No |

`live: true` on an item means its audience sees it now. Dates are checked when the item is read, so an item stops showing
the moment it expires; `library:tick` (every five minutes) moves the statuses and tells people when a scheduled item goes live.

**Changes to a published item (D-081).** While an approval template covers `library.publish` for a `published` or
`scheduled` item, a change to its material content (its title or FAQ text, a new file or link version, new audiences, a
person given back their access) waits for approval as the item's `pending_change`; the audience keeps getting the live
content until it is approved. Rejected, returned or withdrawn, the live content stays. Taking access away never waits.
Without a template, changes go live at once. See [items](items.md#patch-libraryitemsitem) and [versions](versions.md).

## Permissions

| Permission | Lets you |
|---|---|
| `library.view` | Read the manager: items, versions, audiences, analytics, folders, categories; preview files |
| `library.create` | Create items, folders, categories |
| `library.edit` | Edit items, add or restore versions, rename and move folders, rename categories |
| `library.publish` | Publish, schedule, unpublish, archive |
| `library.assign` | Share: add and remove audiences, revoke one person |
| `library.export` | Download an item's analytics as CSV |
| `library.delete` | Delete items, empty folders, categories |

System roles (Q-16): the owner, Super Admins and Admins hold everything; Editors everything except `library.delete`;
Viewers `library.view` and `library.export`; Business Coaches none (they see what is shared with them in their own library).

**Scope.** An item can sit in the organization, in a program (`program_id`) or in a cohort (`cohort_id`, which also sets its
program). A role given for some programs reaches only their items; given for some cohorts, the items placed in those cohorts;
with scope `own`, the items the person created. Organization-level items, organization-level folders and categories need the
permission across the organization.

## Errors

The common envelope. `errors.code` says what happened; field messages sit under the field name.

| Status | `code` | When |
|---|---|---|
| 401 | | Not signed in |
| 403 | `forbidden` | Your roles do not allow it (`errors.permission` names the permission) |
| 403 | `view_only` | The item can be viewed but not downloaded |
| 404 | `module_off` | The library is off |
| 404 | `not_found` | The item, version, audience, folder, category, cohort, program or role is not in your organization, or not shared with you |
| 409 | `file_not_ready` | The file is still being checked for viruses |
| 409 | `approval_open` | The item was sent back for changes to the person who submitted it; only they can send it again |
| 422 | `invalid` | Invalid input (also Laravel's validation format) |
| 422 | `invalid_dates` | `expires_at` is not after the publish date |
| 422 | `no_content`, `no_audience` | Publishing needs content and at least one audience |
| 422 | `file_not_ready` | Publishing while the only file is still being scanned |
| 422 | `already_published`, `not_published`, `already_archived` | The item is already in that state |
| 422 | `pending_approval` | The item is waiting for approval: it changes again once decided |
| 422 | `change_pending` | A change to this published item already waits for approval (D-081): the next one waits until it is decided or withdrawn |
| 403 | `not_submitter` | Withdrawing a change someone else made |
| 422 | `uploads_off`, `file_type`, `file_too_large`, `file_invalid` | The upload was refused (Secure Files) |
| 422 | `unknown_person` | Sharing with someone who does not work with your organization |
| 422 | `name_taken`, `folder_loop`, `too_deep`, `folder_not_empty` | Folder and category rules |
| 422 | `not_opened`, `no_acknowledgement` | Acknowledging before opening, or an item that asks for none |
| 423 | `file_blocked` | The file failed its virus check |
| 429 | | Too many changes (30 a minute) or file links (60 a minute) |

## Audit

Every change is in the organization's audit log with old and new values: `library_item_created`, `library_item_updated`,
`library_published`, `library_unpublished`, `library_archived`, `library_item_deleted`, `library_version_added`,
`library_shared`, `library_access_revoked`, `library_downloaded`, `library_acknowledged`, `library_folder_created`,
`library_folder_updated`, `library_folder_deleted`, `library_category_created`, `library_category_updated`,
`library_category_deleted`, `library_exported`, and for a change to a published item that needs approval (D-081)
`library_change_submitted` (what changes, `approval: pending`) and `library_change_decided` (`approval: approved`,
`rejected`, `returned` or `cancelled`, with what went live). A FAQ's text and file contents are never copied into the audit. Views go
to the analytics only (kept 24 months, Q-06).

## Notifications

- An item goes live (now, on its date, or after its approval): everyone it reaches gets an in-app notice that opens their
  own Library page (`dashboard.entrepreneur.library`, `dashboard.businessCoach.library`, `dashboard.serviceProvider.library`,
  `dashboard.programOrg.myLibrary`). Required reading is also emailed. The person who published it is not told.
- People added to a live item's audience are told the same way.
- An approval is rejected or returned: the submitter, with the reason (`dashboard.programOrg.library`). The same for a
  change to a published item (D-081): the published version stays as it was.
- An uploaded file fails its virus check: the uploader.
- Required reading not yet read (or not yet acknowledged) waits in the person's Pending drawer (`library.required_reading`).

## Dates

Dates follow the account's date format, as in every API response (for example `23/12/2026 10:15:00`). Send them as ISO 8601.
