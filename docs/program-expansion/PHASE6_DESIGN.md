# Phase 6 design: Program Library

Guide section 7 and the to-do note ("share documents and videos from the program down to its people; a Library page on
every dashboard"). Module key `library` (catalog module `library`), folder `app/Modules/Library`, migrations
`2026_12_23_5000xx`, frontend namespace `library`. Built on Phase 1 (engine, scopes, audit) and uses Cohorts (Phase 3),
Secure Files and Approvals (Phase 2) through their public classes.

## 1. Switch

- `LIBRARY_MODULE_ENABLED` (env, default off) plus the per-organization module switch (Admin › Access engine).
- Off: every library route answers 404 (`module_off`); nothing else in the app changes.
- Audience routes (`/my/library`) check only the platform switch; each item is shown only when the module is on for the
  item's organization (`Modules::on`).
- File uploads also need Secure Files on (`SecureFiles::uploadsOn()`, Q-17). Without a scanner, links, FAQs and URL
  videos still work; uploads answer 422 `uploads_off`.

## 2. Tables (one additive migration, `2026_12_23_500001`)

| Table | Holds |
|---|---|
| `library_folders` | Folders (tree by `parent_id`), per organization, optionally inside a program. Soft deleted. |
| `library_categories` | The organization's categories (name, unique in the organization). |
| `library_items` | One resource: type, title, description, FAQ text, program / cohort / folder / category, status, publish and expiry dates, download allowed, required reading, acknowledgement (and the version it counts from), current version. Soft deleted. |
| `library_item_tags` | Tags, one row each (D-007). |
| `library_versions` | Every file or URL the item ever had: number, Secure Files id, URL, name, type, size, note, status (`pending_scan`, `ready`, `infected`, `failed`). |
| `library_audiences` | Who an item is shared with: `organization`, `cohort`, `participants`, `coaches`, `trainers`, `role`, `user`; `effect` `include` or `exclude` (a person whose access was revoked). |
| `library_acknowledgements` | Who acknowledged which version, when. |
| `library_events` | Views and downloads (analytics): item, version, person, how they matched (audience type), time. Pruned after 24 months (Q-06). |

Types: `document`, `video`, `link`, `image`, `template`, `form`, `policy`, `training`, `recording`, `faq`. A FAQ is text,
a link is a URL, a video, recording or training material is a file or a URL, the rest are files.

Item statuses: `draft`, `pending_approval`, `scheduled`, `published`, `expired`, `archived`.

## 3. Who sees what (computed at read time)

A person sees an item when the module is on for its organization, it is `published` (publish date reached, expiry date
not passed), no `exclude` row names them, and an `include` audience matches them now:

| Audience | Matches |
|---|---|
| `organization` | The owner and active team members (staff) |
| `cohort` (id) | Current members of the cohort (`CohortDirectory`) |
| `participants` (program id, or every program) | Accepted participants: an application `approved`, `awarded`, `in_monitoring` or `completed` |
| `coaches` (program id, or every program) | Business Coaches who accepted a round of the program |
| `trainers` (program id, or every program) | The Trainers module's trainers when it exists, else the organization's linked service providers |
| `role` (access role id) | Active members holding the role (base or extra role): evaluators, M&E officers, any custom role |
| `user` (id) | That person (must be known to the organization: staff, participant, coach, provider, cohort member) |

Leaving a cohort, losing a role or being offboarded removes access at once (nothing is copied).

## 4. Routes and permissions

Staff (`/api/v1/library`, `program.module:library`, `access.gate`; changes `throttle:library-changes`):

| Route | Permission |
|---|---|
| `GET meta`, `GET items`, `GET items/{item}`, `GET items/{item}/versions`, `GET items/{item}/audiences`, `GET items/{item}/analytics`, `GET folders`, `GET categories` | `library.view` |
| `POST items/{item}/preview` (signed link, drafts too) | `library.view` |
| `GET items/{item}/analytics/export` | `library.export` |
| `POST items`, `POST folders`, `POST categories` | `library.create` |
| `PATCH items/{item}`, `POST items/{item}/versions`, `POST items/{item}/versions/{version}/restore`, `PATCH folders/{folder}`, `PATCH categories/{category}` | `library.edit` |
| `POST items/{item}/publish`, `POST items/{item}/unpublish`, `POST items/{item}/archive` | `library.publish` |
| `GET audience-options`, `POST items/{item}/audiences`, `POST items/share` (many items at once), `DELETE items/{item}/audiences/{audience}`, `POST items/{item}/revoke` | `library.assign` |
| `DELETE items/{item}`, `DELETE folders/{folder}`, `DELETE categories/{category}` | `library.delete` |

Scope: an item, folder or category sits in its organization; an item or folder can sit in a program (and an item in a
cohort). A role given for some programs reaches only their items; given for cohorts, the items placed in those cohorts;
`own` reaches items the person created. Organization-level items need an organization-wide permission.

Audience (`/api/v1/my/library`, `program.module:library,audience`, all `@personal`): `GET /`, `GET {item}`,
`POST {item}/open` (`{download: bool}`), `POST {item}/acknowledge`. Downloads: `throttle:library-downloads`.

## 5. Rules and safeguards

- Another organization's item, folder, category, audience or version: 404.
- Publishing needs content (a ready version, a URL or FAQ text) and at least one audience (`no_content`, `no_audience`).
  An expiry date must be after the publish date (`invalid_dates`).
- Files: Secure Files only (type and size per content type, virus scan). A file waiting for its scan or infected is never
  served; publishing waits for a clean file (`file_not_ready`). Replacing a file adds a version: the item id and link stay,
  the old version keeps serving until the new file is clean, and every old file stays in the history.
- Downloads: short-lived signed links (5 minutes) after the checks; `allow_download: false` gives a view-only (inline)
  link, and download answers 403 `view_only`. Staff preview with `library.view`.
- Approval before publication: when `ApprovalGate::requires(org, 'library.publish', program)` is true, publishing submits a
  request (`pending_approval`); the handler publishes on approval, returns to draft on rejection or return. While it is
  pending the item cannot be edited, published or archived (`pending_approval`).
- Approval of changes (D-081): while the same template covers a published or scheduled item, a change to its material
  content (new version, title, FAQ text, new audiences, access given back) is a pending `library_changes` row submitted
  through ApprovalGate (subject: the change); the live content keeps serving until approved; rejected, returned or
  withdrawn, it never goes live. Without a template it goes live at once.
- A selected individual must be known to the organization (`unknown_person`); a cohort, program or role must be the
  organization's (`not_found`).
- Scheduled publishing and expiry run every five minutes (`library:tick`), and are idempotent (a conditional update moves
  each item once). Visibility also checks the dates at read time, so a late run never shows an expired item.

## 6. Notifications

- Published (now or on its date): every audience member gets an in-app notice (their dashboard's Library page); required
  reading also sends an email. Newly added audiences get the same when the item is already live.
- Approval rejected or returned: the submitter is told, with the reason.
- An uploaded file failed its virus scan: the uploader is told.
- Required reading not yet read or acknowledged appears in the Pending drawer (`library.required_reading`).

## 7. Audit actions

`library_item_created`, `library_item_updated`, `library_published`, `library_unpublished`, `library_archived`,
`library_item_deleted`, `library_version_added`, `library_shared`, `library_access_revoked`, `library_downloaded`,
`library_acknowledged`, `library_folder_created`, `library_folder_updated`, `library_folder_deleted`,
`library_category_created`, `library_category_updated`, `library_category_deleted`, `library_exported`. Old and new values;
never file contents. Views go to analytics only.

## 8. What stays the same

Existing files in applications, deal rooms and monitoring stay where they are. No existing table, route or response
changes. The only shared files touched: `config/app.php` (provider), `config/status.php` (two status lists),
`app/Console/Kernel.php` (two schedule lines), the API docs index row, `DECISIONS.md`, and one new Pending scenario file.

## 9. Integration

- Cohorts: `CohortDirectory` (members, a person's cohorts, find in organization).
- Trainers: `App\Modules\Trainers\Support\TrainerDirectory` if present (behind `class_exists`), else linked providers.
- Secure Files: `SecureFiles::store/signedUrl/download/uploadsOn`, `FileScanned` (a clean file makes its version current; an
  infected one is marked and the uploader told).
- Approvals: `ApprovalGate` with a `LibraryPublishHandler` registered for `library.publish` (behind `class_exists`).
