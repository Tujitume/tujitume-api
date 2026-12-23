# Phase 7 design: group messaging and file sharing

Module key `groups` (switch `GROUPS_MODULE_ENABLED`), catalog module `messaging` (`view`, `create`, `edit`, `delete`,
`export`). Folder `app/Modules/Groups`, routes `routes/api/groups.php`, migrations `2026_12_23_6000xx`, frontend
namespace `groups`. The guide's section 8 plus the to-do note "allow grouping of people to message; people can create
a group; allow file sharing in messages".

## 1. What stays the same

- One-to-one messages (`messages` table, `MessageController`, the `chat.{userId}` channel, typing and read signals, the
  Messages pages) are not touched. Groups are a second area beside them.
- With the module off (the default), every new route answers 404 and no listener does anything.
- No existing table or column changes. The milestone step conversations stay as they are.

## 2. Tables (all new, additive)

| Table | What it holds |
|---|---|
| `message_groups` | A group: `organization_id`, `program_id`, `cohort_id`, `kind` (`private`, `program`, `cohort`), `channel_key` (`program:5`, `cohort:9`; unique, null for private groups), `audience` (`mixed`, `staff`, `participants`, `trainers`), `posting` (`everyone`, `moderators` = announcement-only), `status` (`active`, `archived`), name, description, `created_by`, `archived_at/by`, `last_message_at`. Soft deleted. |
| `message_group_members` | One row per group and person: `role` (`owner`, `moderator`, `member`), `member_type` (`staff`, `participant`, `coach`, `trainer`), `source` (`manual`, `cohort`, `program`), `joined_at`, `left_at`, `left_reason`, `added_by`, `removed_by`, `last_read_message_id`, `last_read_at`, `muted_until`. Leaving keeps the row (history); coming back reopens it. |
| `message_group_messages` | `group_id`, `organization_id`, `user_id` (author), `parent_id` (thread root), `body` (max 4,000 characters), `edited_at`, `removed_at/by` (soft delete: shown as "message removed"), `pinned_at/by`, `reply_count`, `last_reply_at`. |
| `message_group_mentions` | Who a message mentions (plain rows, D-007). |
| `message_group_attachments` | A file shared in a group: `stored_file_id` (SecureFiles), `message_id` (null until posted), `uploaded_by`, `kind` (`image`, `video`, `document`), name, mime, size, `status` (`pending_scan`, `clean`, `infected`, `failed`). |
| `message_group_settings` | Per organization: `retention_months` (6 to 60, default 24, Q-06), `auto_channels` (default on), `max_file_mb` (1 to the platform cap, default 25), `allowed_kinds` (`image,video,document`). |

## 3. Who does what

Staff routes (`/api/v1/groups`, `program.module:groups`, `access.gate`) manage groups. Everyone who is a member
(participants, coaches, external trainers and staff) uses the conversation routes (`/api/v1/my/groups`,
`program.module:groups,audience`, mapped `@personal`; the controller checks live membership).

| Method | Route | Permission |
|---|---|---|
| GET | `groups` | `messaging.view` (list filtered by scope) |
| GET | `groups/people` | `messaging.view`, and the controller needs `messaging.create` or `messaging.edit` |
| GET | `groups/settings` | `messaging.view` |
| PATCH | `groups/settings` | `messaging.delete` (retention decides when messages are deleted) |
| POST | `groups/channels/sync` | `messaging.create` |
| POST | `groups` | `messaging.create` |
| GET | `groups/{group}` and `groups/{group}/members` | `messaging.view` |
| PATCH | `groups/{group}`, POST `groups/{group}/archive`, `groups/{group}/restore` | `messaging.edit` |
| DELETE | `groups/{group}` | `messaging.delete` |
| POST, PATCH, DELETE | `groups/{group}/members[/{member}]` | `@team`: the controller needs `messaging.edit` on the group, or the person is a staff owner or moderator of it |
| all | `my/groups/...` (list, search, show, messages, thread, reads, post, edit, remove, pin, read, typing, mute, leave, files, upload, download) | `@personal` |

Scope: `AccessEngine::can($user, 'messaging.x', $group)` (organization, the group's program, own = `created_by`), plus
the role's cohorts for a cohort's group. System roles per Q-16: Super Admin and Admin everything; Editor view, create,
edit (no delete, so no retention change); Viewer view; Business Coach none (they still take part in groups they are
members of).

**Staff read messages only as members.** `messaging.view` shows a group's name, settings and members, never its
messages. A staff member with `messaging.edit` who needs to moderate adds themselves (audited, visible in the members
panel). No silent reading.

## 4. Rules and safeguards

- **Live membership** at every read and write: the row is open; the group is not deleted; the module is on for the
  group's organization; staff rows need an active team membership in that organization (an offboarded or deactivated
  member loses staff groups at once, even before any event); cohort rows need current cohort membership
  (`CohortDirectory::isMember`), program rows membership of one of the program's cohorts. Not a member: 404.
- **Who can be added** (connected to the organization): staff (active team members, the owner); participants (a current
  cohort member of the organization, or an applicant to one of its programs); coaches (accepted Business Coaches of
  its rounds, or external reviewers linked to it); trainers (service providers linked to it). Anyone else: 422
  `not_connected`. Audience: a staff group takes staff only; a participants group staff and participants; a
  trainers group staff, coaches and trainers; mixed takes everyone connected.
- **Roles.** The creator is the owner. Owners are staff. Moderators are staff, coaches or trainers (not participants).
  Nobody changes their own role. The last owner of a private group cannot be removed, demoted or leave.
  An owner who loses access is replaced at once by the longest-serving staff moderator, else the organization's
  owner (D-067a).
- **Moderators** (owners, moderators, and staff members of the group who hold `messaging.edit` on it) pin and unpin,
  remove anyone's message, and post in announcement-only groups. Authors edit and remove their own messages.
- **Participants cannot create groups** (DECISIONS.md, Phase 7): every group belongs to the organization, and
  staff create them (`messaging.create`). Channels are created by the system.
- **Program and cohort channels** (when `auto_channels` is on): a cohort channel per cohort and a program channel per
  program, created on the first `CohortMembershipChanged` "joined" event or by `POST groups/channels/sync` /
  `php artisan groups:sync-channels` (idempotent). Joining a cohort adds the person to both; leaving removes them
  from the cohort channel, and from the program channel when they are in none of the program's cohorts. Channels can be
  archived but not deleted (they would come back), and members cannot leave them (they can mute).
- **Access removal**: `CohortMembershipChanged` (above); `AccessChanged` closes the person's staff rows wherever they
  are no longer an active team member. The read-time check covers anything between events.
- **Archived** groups are read-only: no posts, edits, pins or uploads.
- **Messages**: 1 to 4,000 characters (or attachments only); phone numbers and emails hidden as in one-to-one messages
  except in staff-only groups (D-065); bad words masked with the platform's checker; mentions
  must be live members (others are dropped); one thread level (a reply to a reply joins the root's thread); at most 10
  attachments and 25 pins per group. Removing is a soft delete (body hidden, "message removed"); the body is wiped
  30 days later by the purge.
- **Attachments**: through `App\Modules\SecureFiles` only. Type families per organization (images, videos,
  documents), size up to the organization's limit (platform cap `GROUPS_MAX_FILE_MB`, default 50). Uploads go to
  quarantine (`pending_scan`) and download only when `clean`, through a checked route and a 5-minute signed link.
  Infected files are blocked (audited, the uploader told). With uploads off (no scanner, Q-17) uploads answer 422
  `uploads_off`; text and links still work.
- **Rate limits**: posting 30 a minute per person (`groups-posting`), uploads 10 a minute (`groups-uploads`), staff
  changes 30 a minute (`groups-changes`), typing 40 a minute.
- **Retention** (Q-06): a message is deleted `retention_months` (default 24, 6 to 60) after the later of its posting
  and the end of its program. Tujitume has no program end date, so a program's end is the last `ends_on` of its
  cohorts (a cohort channel: its cohort's). Removed messages lose their body after 30 days; deleted groups are purged
  after 30 days. `groups:purge` runs daily, is idempotent, and audits `group_purged` with counts only.
- **No bodies in logs**: audit entries, error reports and broadcasts never carry message text or file contents;
  broadcasts carry ids, the client re-reads through the API (which checks membership).

## 5. Realtime

Private channel `group.{id}` (Pusher name `private-group.{id}`), authorized in `routes/channels.php` by live membership.
Event `GroupActivity` (`broadcastAs` `GroupActivity`), `{group_id, kind, message_id, parent_id, user_id, name}` with
kind `message_posted`, `message_edited`, `message_removed`, `message_pinned`, `message_unpinned`, `read`, `typing`,
`members_changed`. Sent now (not queued), best effort.

## 6. Notifications

In-app (`NotificationService`, with broadcast) to the recipient's own dashboard (`dashboard.programOrg.groups`,
`dashboard.entrepreneur.groups`, `dashboard.serviceProvider.groups`, `dashboard.businessCoach.groups`, with
`?group=@id`): added to a group; removed from a group (manual only); mentioned (even when muted); a reply to your
message; a post in an announcement-only group (not when muted); your file was blocked. Email: mentions only, when the
person's email notifications are on. Never the message text in emails other than the mention's first 140 characters.

## 7. Audit actions

`group_created`, `group_updated`, `group_archived`, `group_restored`, `group_deleted`, `group_member_added`,
`group_member_removed`, `group_role_changed`, `group_message_deleted`, `group_message_pinned`,
`group_message_unpinned`, `group_attachment_uploaded`, `group_attachment_blocked`, `group_retention_changed`,
`group_settings_changed`, `group_channels_synced`, `group_purged`. Subject types `message_group`, `group_member`,
`group_message`, `group_attachment`, `group_settings`. Values are names, roles, statuses and counts; never bodies.

## 8. Flags and settings

`GROUPS_MODULE_ENABLED` (platform), the organization switch (Admin › Access engine), `config/groups_module.php`
(`max_message_length`, `max_file_mb`, `posts_per_minute`, `uploads_per_minute`, `removed_body_days`,
`deleted_group_days`, `max_pins`, `max_attachments`).

## 9. Other modules

- Cohorts (Phase 3): `CohortDirectory` (members, cohorts of a person, of a program) and the `CohortMembershipChanged`
  event. Nothing else.
- SecureFiles (shared files): `uploadsOn`, `store`, `download`, `signedUrl`, `StoredFile::toPublicArray`, event
  `FileScanned`. Called only through `App\Modules\Groups\Support\Attachments`, which answers `uploads_off` while the
  class is missing.
- Access (Phase 1): `AccessEngine`, `Modules`, `AccessAudit`, `RouteMap`, the `AccessChanged` event.

## 10. Frontend

A Groups area inside Messages in the organization dashboard and in the participant, coach and service provider
dashboards: group list with unread counts, conversation with threads, attachments (when uploads are on), mentions,
pins, read receipts, search, mute, members panel, and for staff: create group, members, settings (retention, files),
sync channels. `src/api/groups`, `src/store/groups`, namespace `groups`, `RequireModule module="groups"`.
