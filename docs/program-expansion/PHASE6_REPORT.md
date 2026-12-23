# Phase 6 report: Program Library

Module key `library`, catalog module `library`, code in `app/Modules/Library`, migrations
`2026_12_23_500001_create_library_tables.php` (tables `library_folders`, `library_categories`, `library_items`,
`library_item_tags`, `library_versions`, `library_audiences`, `library_acknowledgements`, `library_events`) and
`2026_12_23_500002_create_library_changes_table.php` (`library_changes`, D-081),
config `config/library_module.php`, frontend namespace `library`. Design: `PHASE6_DESIGN.md`. Decisions: D-076 to
D-083a in `DECISIONS.md`. API docs: `documentation/frontend/api/v1/programs/library/`.

While the module is off (`LIBRARY_MODULE_ENABLED`, the engine and the per-organization switch), every library route
answers 404 `module_off`, `library:tick` does nothing for that organization, the sidebar items are hidden and the
pages say "not available". Nothing else in the app changes.

## What was built, and how it works

### 1. Items and content types
- Ten types: document, video, link, image, template, form, policy, training material, recording, FAQ. A file type
  takes a file; link takes a URL; video, recording and training take a file or a URL; a FAQ takes its answer as text.
- An item sits in the organization, a program, or a cohort (a cohort sets its program). It has a folder, a
  category, tags (lower case, at most 20), and flags: allow download (off = view only), required reading,
  asks for an acknowledgement.
- Statuses: draft, pending_approval, scheduled, published, expired, archived. `live` is checked on every read, so an
  item disappears the moment it expires.
- Example: Brian adds "KRA iTax portal" (link) in Youth Agri Fund with the tag "tax", marked required reading.
  It is a draft until he publishes it.

### 2. Files, versions and virus scanning
- Files go through Secure Files: type read from the bytes, size per type (documents 20 MB, images 10 MB, video
  and audio 200 MB), quarantine until the scanner passes it. Without a scanner uploads answer `uploads_off`;
  links and FAQs still work.
- Every file or URL is a version. Replacing the file adds a version: the item keeps its id, so every link and
  notice still works. A new file becomes current only once clean; until then the old one keeps serving. An
  infected file is never served and the uploader is told. A scan that finishes before the version row exists is
  applied afterwards (`settle`).
- Restore makes an old clean version current again, as a new version (`restored_from`).
- On a published item covered by an approval template (D-081), a new version waits for approval: it is scanned,
  then `pending_approval`, and the current version keeps serving until it is approved (see section 4).
- Files are served by signed links that live 5 minutes: inline to view, attachment to download.
- Example: the budget template changes. Brian uploads the new XLSX as version 2 with the note "New rates". Until
  the scan passes, people still get version 1; then version 2, at the same link.

### 3. Audiences (who sees what, at read time)
- Types: organization staff, a cohort, a program's participants (or every program), a program's Business Coaches,
  trainers, a role (system or custom: evaluators, M&E officers...), a selected person.
- Matching happens when the item is read, from live records: joining a cohort shows its items at once; leaving it,
  losing a role or being offboarded hides them at once. Revoking one person adds an `exclude` row that wins over
  every audience; removing that row gives access back.
- A selected person must already work with the organization (`unknown_person` otherwise), so the picker cannot
  look up platform accounts.
- Share many: the same audiences on many items, all or nothing.
- Example: Amina shares "Bookkeeping basics" with cohort Nakuru 2027. Peter joins the cohort on Monday and sees it;
  he leaves on Wednesday and it is gone, with no one touching the item.

### 4. Publishing, scheduling, expiry and approval
- Publish needs content (a ready file, a URL or a FAQ answer) and at least one audience. Now: published and
  everyone reached is told (in the app; required reading also by email). With a future date: scheduled.
- `library:tick` (every 5 minutes, one server, no overlap) publishes scheduled items once (conditional update, so
  it is idempotent), expires items past their end date, and deletes views and downloads older than 24 months.
- With an approval template for `library.publish`, the item waits (`pending_approval`): edits, versions and new
  audiences wait; taking access away is allowed and voids the approval. Approved: published or scheduled.
  Rejected or returned: back to draft with the reason, and the submitter is told. A returned request is sent
  again by its submitter (Engine resubmit). A stuck "waiting" item with no open request heals to draft.
- Changes to a published or scheduled item (D-081): while an approval template covers `library.publish` for it, a
  change to its material content (a new file or link version, a restored version, a new title or FAQ text, new
  audiences, a revoked person given back their access) is saved as a pending change (`library_changes`) and submitted
  through ApprovalGate, with the change as the subject. The audience keeps getting the live content. Approved
  (`LibraryPublishHandler` → `ChangeService::approved`): it goes live, the version becomes current, new people are
  told. Rejected or returned: the live content stays, the change and its version are marked `rejected`/`returned`,
  the maker is told and makes a new change (a returned request is closed so it is not sent again). The maker can
  withdraw it (`DELETE /library/items/{item}/change`); a file that fails its scan cancels it; a request withdrawn or
  voided in Approvals is settled when the item is read. One change waits per item (`change_pending`). Other fields
  save at once; taking access away never waits. No template: changes go live at once. Audited as
  `library_change_submitted` and `library_change_decided` (a FAQ's text never appears, only "(text changed)").
- Unpublish (back to draft) and archive never delete anything; delete is a soft delete (a waiting change is withdrawn).
- Dates sent with a zone are stored as that instant (the server's zone); the UI sends the person's clock as UTC.
- Example: the organization requires approval. Brian presses Publish: "Sent for approval." The manager approves in
  Approvals; the policy goes live and 25 participants are told.
- Example: next month Brian uploads the 2027 version of that policy. "Sent for approval. The current version stays
  live until it is approved." Participants still open the 2026 file; the drawer shows "A change is waiting for
  approval". The manager approves and the 2027 file is served at the same link.

### 5. Required reading and acknowledgement
- Required items come first in the person's library and wait in their Pending tasks (`library.required_reading`)
  until opened (or acknowledged, when asked).
- "I have read and understood" is recorded once per version, after a view (`not_opened` otherwise). A new version
  can ask everyone again (`ask_again`).
- Example: Peter opens the safeguarding policy (view only, no download button) and presses "I have read and
  understood". It is marked Acknowledged and leaves his Pending tasks.

### 6. Analytics
- Per item: people reached, opened, acknowledged, views, downloads, by audience and by how they were reached, the
  last 30 days, and who is still waiting (up to 100 names). CSV export (names only, formula-safe cells, audited).
- A view counts once per person every 5 minutes; staff previews are not counted; downloads are audited.
- Example: on Thursday Brian sees 18 of 25 acknowledged and the 7 names still waiting.

### 7. Folders, categories, search and filters
- Folders are a tree (6 levels, unique names among siblings, only empty folders deleted), optionally in a program.
  Categories are one list per organization; deleting one keeps its items.
- The manager filters by status, type, folder (or none), category, program, required, and searches titles,
  descriptions and tags; the person's library by type, organization, category and "only what I still have to read".

### 8. Access, isolation and audit
- Permissions `library.view/create/edit/publish/assign/export/delete`, with program, cohort and own scopes.
  Another organization's item answers 404. `/my/library` answers 404 for anything not live and shared with you.
- Audit with old and new values: item created/updated/published/unpublished/archived/deleted, version added,
  shared, access revoked, downloaded, acknowledged, folder and category changes, exported. FAQ text and file
  contents are never copied. Views go to the analytics only.

## Frontend
- `src/api/library`, `src/store/library`, helpers and the file/video/link viewer in `src/components/library`.
- Staff: `Library → Manage library` (`/dashboard/:org/library`): status tabs, filters, table with selection, item
  drawer (Details with preview, Shared with, Versions, Analytics), editor, publish, folders and categories, share many.
- Everyone: a Library page on every dashboard: entrepreneur, service provider, Business Coach
  (`/business-coach/library`) and team members (`Library → My library`). `?item=<id>` opens one item.
- English and Swahili in `modules/library.json`; audit labels in `app.json`. Amari sections:
  `program-org/library.js`, `program-org/library-item.js`, `shared/my-library.js`.

## Tests
| Suite | File | Tests |
|---|---|---|
| API | tests/Feature/Library/LibraryItemApiTest.php | 19 |
| API | tests/Feature/Library/LibraryAudienceTest.php | 13 |
| API | tests/Feature/Library/LibraryFilesTest.php | 8 |
| API | tests/Feature/Library/LibraryPublishingTest.php | 9 (includes the real Approvals engine) |
| API | tests/Feature/Library/LibraryChangeApprovalTest.php | 6 (D-081: pending version not served, approval swaps it, reject and return keep the live content, no template → at once, audiences, withdraw, scan) |
| Frontend | tests/flows/library.test.jsx | 13 |

RouteRegressionTest and StatusColoursTest pass; the Library suite also passes on PHP 8.1. Frontend checks on the new
files: eslint, architecture, i18n, locale parity, hard-coded text and currency, notification links, URL and
navigation state, design system.

## Open items
- Trainers have no per-program audience (D-077): `TrainerDirectory` has no per-program list yet.
- No reminder emails for required reading that stays unread or unacknowledged (the Pending task stays).
- An "applicants" audience (everyone who applied, not only accepted participants) could be added if wanted.
- `scripts/notification-link-routes.json` is generated from the API (`php artisan notifications:link-routes --json`);
  the integrator should regenerate it so the new `dashboard.*.library` names are checked.
- `amari:index` and `amari:review` were not run (the integrator runs them).

## Needs a decision
- None for the library. D-081 (changes to a published item wait for approval under a template) and D-083a were
  decided by the integrator and are implemented as described above and in DECISIONS.md.
- Gate 3: none. Shared files got only additive lines (provider, schedule, status colours, routes, sidebar items,
  audit labels); behavior with the module off is unchanged.
