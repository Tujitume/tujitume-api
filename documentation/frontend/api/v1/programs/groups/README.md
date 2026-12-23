# Group messaging API v1 (groups, channels and files)

**Base URLs:** `/api/v1/groups` (staff manage groups) and `/api/v1/my/groups` (every member reads and posts)

Group messaging lets an organization talk to many people at once: private groups made by staff, a channel per
program and per cohort that fills itself from cohort membership, owners and moderators, threads, mentions, pins,
read receipts, search, mute, announcement-only channels and virus-scanned files.

It is **off by default**. It works for an organization only when `GROUPS_MODULE_ENABLED=true`, the
[access engine](../access/README.md) is on for the organization, and a Tujitume admin switched the module on for it
(Admin › Access engine) or `PROGRAM_MODULES_ALL_ORGANIZATIONS=true`. While off, every route on these pages answers
`404` with `errors.code` `module_off`. One-to-one messages (`/api/v1/messages`) are a separate feature and do not
change.

All routes need Sanctum authentication.

| Area | Reference |
|---|---|
| Staff: list, create, change, archive, delete groups; members and roles; people who can be added | [Groups](groups.md) |
| Everyone: my groups, messages, threads, mentions, pins, read receipts, search, mute, leave, live events | [Conversation](conversation.md) |
| Files in messages: upload, scan, download | [Files](files.md) |
| Retention, file controls, automatic channels | [Settings and channels](settings-and-channels.md) |

## Who is in a group

| Member type | Who | Can be |
|---|---|---|
| `staff` | The owner and active team members | owner, moderator, member |
| `participant` | A current cohort member of the organization, or an applicant to one of its programs | member |
| `coach` | An accepted Business Coach of its rounds, or an external reviewer linked to it | moderator, member |
| `trainer` | A service provider linked to the organization | moderator, member |

Anyone else cannot be added (`not_connected`). A group's **audience** limits who fits: `staff` (staff only),
`participants` (staff and participants), `trainers` (staff, coaches and trainers), `mixed` (everyone connected).

**Kinds.** `private`: made by staff, members added by hand. `program` and `cohort`: channels made by the system. A
cohort channel holds the cohort's current members; a program channel the current members of any of its cohorts.
Joining a cohort adds the person; leaving removes them. Staff can be added to a channel by hand to help run it.

**Membership is checked on every request.** A person is in a group only while their row is open, the module is on,
and the reason they are there still holds: an active team membership for staff (a deactivated or offboarded member
loses staff groups at once), current cohort membership for channel members. Otherwise the group is `404` for them.

**Staff do not read messages they are not part of.** `messaging.view` shows a group's name, settings and members.
Reading messages needs membership: a staff member with `messaging.edit` who must moderate adds themselves, which is
audited and visible in the members list.

## Permissions

| Permission | Lets staff | System roles |
|---|---|---|
| `messaging.view` | List groups, see members and settings | Super Admin, Admin, Editor, Viewer |
| `messaging.create` | Create groups, sync channels | Super Admin, Admin, Editor |
| `messaging.edit` | Change, archive and restore groups; add, remove and change members; moderate groups they are in | Super Admin, Admin, Editor |
| `messaging.delete` | Delete groups; change retention and file settings | Super Admin, Admin |

Business Coaches hold none: they take part only in groups they are members of. Custom roles can be given these for
some programs only; then a person sees the groups of those programs (and of those cohorts), plus groups they created.
Group owners who are staff may manage their own group's members without `messaging.edit`.

## Errors

The common envelope: `{ "success": false, "message": "...", "errors": { "code": "...", "<field>": ["..."] } }`.

| `code` | Status | When |
|---|---|---|
| `module_off` | 404 | Group messaging is off for the organization |
| `not_found` | 404 | No such group in your organization, or you are not (or no longer) a member |
| `forbidden` | 403 | Missing permission, or an action only for the author or moderators |
| `invalid` | 422 | A required value is missing (`errors.<field>`) |
| `not_connected` | 422 | Someone is not connected to the organization (`errors.user_ids`, ids in `user_ids`) |
| `audience_mismatch` | 422 | Someone does not fit the group's audience |
| `moderator_not_allowed` | 422 | Participants cannot be moderators |
| `owner_staff_only` | 422 | Only staff can own a group |
| `self_change` | 403 | You cannot change your own role |
| `last_owner` | 422 | A private group keeps at least one owner (an owner who loses access is replaced automatically) |
| `channel_locked` | 422 | Not possible on a program or cohort channel (delete, leave, add participants by hand) |
| `group_archived` | 422 | The group is archived: read only |
| `announcement_only` | 403 | Only owners and moderators post here |
| `message_removed` | 422 | The message was removed |
| `too_long` | 422 | Over 4,000 characters |
| `limit` | 422 | Too many pins (25), files in one message (10) or members (2,000) |
| `uploads_off` | 422 | No virus scanner is configured: files are refused, text and links still work |
| `file_type`, `file_too_large` | 422 | Not a type or size the organization allows |
| `file_blocked` | 422 / 423 | The virus check blocked the file |
| `file_not_ready` | 409 | The file is still being checked |
| `auto_channels_off` | 422 | Automatic channels are switched off |
| (rate limit) | 429 | Posting: 30 a minute; uploads: 10 a minute; staff changes: 30 a minute; typing: 40 a minute |

## Realtime

Subscribe to the private channel `private-group.{id}` (authorized by live membership). Event `GroupActivity`:

```json
{ "group_id": 12, "kind": "message_posted", "message_id": 345, "parent_id": null, "user_id": 51, "name": null, "at": "2026-12-23T09:15:02+00:00" }
```

`kind`: `message_posted`, `message_edited`, `message_removed`, `message_pinned`, `message_unpinned`, `read`, `typing`
(with `name`), `members_changed`. Events carry ids only, never text: read the message again through the API.

## Notifications

In-app (and live) on the person's own dashboard Groups page (`dashboard.programOrg.groups`,
`dashboard.entrepreneur.groups`, `dashboard.serviceProvider.groups`, `dashboard.businessCoach.groups`, with
`?group=@{id}`): added to a group, removed from one, mentioned (also when muted, plus an email when email
notifications are on), a reply to your message, a post in an announcement-only group (not when muted), your file was
blocked by the virus check.

## Audit

Every change is in the organization's audit log with old and new values, never message text: `group_created`,
`group_updated`, `group_archived`, `group_restored`, `group_deleted`, `group_member_added`, `group_member_removed`,
`group_role_changed`, `group_message_deleted`, `group_message_pinned`, `group_message_unpinned`,
`group_attachment_uploaded`, `group_attachment_blocked`, `group_retention_changed`, `group_settings_changed`,
`group_channels_synced`, `group_purged`.

**Example.** The program team wants a space for Cohort A's founders and their trainer:
1. `POST /api/v1/groups` with `{"name":"Cohort A founders","program_id":7,"member_ids":[51,52,53],"moderator_ids":[80]}`.
2. Each founder and the trainer get a notice and see the group in Messages › Groups.
3. The trainer posts `POST /api/v1/my/groups/12/messages {"body":"Week 3 slides are up","mentions":[51]}`; founder 51 gets a mention notice.
