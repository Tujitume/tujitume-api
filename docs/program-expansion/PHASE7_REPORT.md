# Phase 7 report: group messaging and file sharing

Module key `groups`, catalog module `messaging` (view, create, edit, delete, export), code in `app/Modules/Groups`,
migration `2026_12_23_600001_create_message_groups_tables.php` (six tables, `down()` drops them), frontend
namespace `groups`. Design: `PHASE7_DESIGN.md`. Decisions: D-060 to D-067 in `DECISIONS.md`. API docs:
`documentation/frontend/api/v1/programs/groups/`.

While the module is off for an organization, every groups route answers 404 (`module_off`), the realtime channel
refuses, the nightly commands skip it, the sidebar items are hidden and one-to-one Messages work as before.

## What was built, and how it works

### 1. Private groups (staff)
Staff with `messaging.create` make a group: name, description, audience (`mixed`, `staff`, `participants`,
`trainers`), posting (`everyone` or announcements only) and an optional program. The creator is the owner.
Only people connected to the organization can be added (`not_connected`): team members, cohort members or
applicants, accepted Business Coaches, and linked trainers.
Example: Wanjiru (Editor) makes "Cohort A founders" for Youth Agri Fund with three founders and trainer Peter as
moderator. All four get a notice and see it under Messages › Groups.

### 2. Program and cohort channels
With automatic channels on, the first person to join a cohort creates its channel and its program's channel
(`channel_key` `cohort:{id}` / `program:{id}`). `CohortMembershipChanged` adds and removes people; a nightly
`groups:sync-channels` (and the Sync button) repairs everything at once.
Example: Amina joins cohort "Nairobi 2027": she appears in "Nairobi 2027" and "Youth Agri Fund" channels. She
leaves the cohort: she is out of both, at once.

### 3. Owners, moderators, members
Only staff own; participants cannot moderate; nobody changes their own role; a private group keeps an owner.
If the last owner loses access, the longest-serving staff moderator (else the organization's owner) takes over,
audited and notified (D-067a).
Staff owners and moderators manage their group's members without `messaging.edit`.
Example: Wanjiru makes Peter (trainer) a moderator; making founder Amina a moderator is refused.

### 4. Messages, replies and threads
Text up to 4,000 characters (phone numbers and emails hidden as in one-to-one messages, except in staff-only groups;
bad words masked), links kept, one thread level (a reply to a reply joins the first
message's thread). Authors edit; authors and moderators remove (soft delete: "Message removed").
Example: Peter posts "Week 3 slides are up"; Amina replies in the thread; Peter sees "1 reply".

### 5. Mentions, pins, read receipts, search, mute
Mentions notify live members (also when muted, plus email when the person allows it). Moderators pin up to 25.
Read position never moves back; "Seen by" lists readers for the author and moderators. Search covers all of a
person's groups. Mute for 1 h, 8 h, 1 day, 1 week or until unmuted.
Example: Amina mutes the channel for a day; Peter's announcement does not notify her, his @Amina still does.

### 6. Announcement-only channels and archive
`posting: moderators` lets only owners and moderators post. Archived groups are read only. Channels cannot be
deleted or left (`channel_locked`); private groups can (deleted groups are purged after 30 days).

### 7. Files: size and type controls, malware scanning
Through Secure Files: real-byte type check, quarantine, scan, download only when clean, 5-minute signed links.
The organization picks images / videos / documents and a size limit (default 25 MB, cap 50). Infected or failed
files are blocked, audited and the uploader told. When a sent file's scan finishes, open conversations refresh.
Until a scanner is configured, uploads answer `uploads_off`; text and links still work.
Example: Peter uploads Week3.pptx, sends it with "Slides"; members open it from the message or the Files list.

### 8. Access removal
Read-time live check on every request and on the realtime channel: open row, module on, and the reason still
holds (active staff, current cohort member). `AccessChanged` closes staff rows; `CohortMembershipChanged` closes
channel rows. Staff never read groups they are not in (D-061).

### 9. Retention
`groups:purge` (02:30 nightly, idempotent): messages deleted 24 months (organization: 6–60) after the later of
posting and the program end (last cohort end date; no end date = still running); removed messages' text wiped
after 30 days; deleted groups purged after 30 days; unsent uploads after a day. Audited as counts only.

### 10. Audit, notifications, realtime, limits
17 audit actions with old and new values, never message text. Notices: added, removed, mentioned, replied,
announcement, file blocked, linked to `dashboard.*.groups?group=@id`. Private channel `group.{id}` with ids only.
Rate limits: posting 30/min, uploads 10/min, staff changes 30/min, typing 40/min.

## Frontend
- Everyone: `src/components/groups` (list with unread counts and search, conversation, composer with mentions
  and files, threads, pinned, files, members, read receipts, mute and leave, live via `group.{id}` with a
  30-second fallback refresh). Pages: `src/pages/dashboard/shared/groups` for participants, Business Coaches and
  service providers; `src/pages/dashboard/program-org/groups` for staff (Conversations, All groups table,
  New group, Settings with Sync channels).
- Routes `messages/groups` in four dashboards; sidebar "Groups" under Messages in five sidebars.
- `src/store/groups`, `src/api/groups`, `en`/`sw` `modules/groups.json`, audit labels in `app.json`, Amari
  sections `shared/groups.js` and `program-org/groups-manage.js`.

## Tests
| Suite | File | Tests |
|---|---|---|
| API | tests/Feature/Groups/GroupApiTest.php | 13 |
| API | tests/Feature/Groups/ConversationTest.php | 14 |
| API | tests/Feature/Groups/ChannelsAndAccessTest.php | 7 |
| API | tests/Feature/Groups/AttachmentsTest.php | 6 |
| API | tests/Feature/Groups/RetentionTest.php | 5 |
| Frontend | tests/flows/groups.test.jsx | 11 |

API Groups: 45 passed (401 assertions), also on PHP 8.1. RouteRegressionTest and StatusColoursTest pass.
Full API suite (one file per process, 4 at a time): 318 files, 1,735 passed, 5 skipped, 0 failed (18,285
assertions); the 20 risky and 11 deprecated are in older Programs and Commercial tests. Frontend: all 18 flow files (105 tests) pass; eslint, architecture,
i18n (0 hard-coded strings), locale parity, currency, notification links, URL state, navigation state, behavior,
imports, design system and pure checks pass on the new files.

## Open items
- File sharing needs a virus scanner on the server (Q-17); until then `uploads_off`.
- A browser already subscribed to `group.{id}` keeps receiving id-only events until it reconnects; every read
  is refused at once.
- Amari: `amari:index` and `amari:review` left to the integrator.

## Needs a decision
- D-060: participants cannot create groups. Proposal if wanted: a per-organization switch letting cohort members
  make a private group inside their cohort (staff of the program see and moderate it, same audit and retention).
- D-061: staff read messages only in groups they are members of. Keep, or let `messaging.view` read everything?
- The Messages sidebar item now lights up only on its own page (`exact: true`), so Groups and Messages are not
  both highlighted. No other change while the module is off.
