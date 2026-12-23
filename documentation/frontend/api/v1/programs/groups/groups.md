## Groups (staff)

| Method | Endpoint | Who / needs |
|---|---|---|
| GET | `/groups` | `messaging.view` |
| POST | `/groups` | `messaging.create` |
| GET | `/groups/{group}` | `messaging.view` |
| PATCH | `/groups/{group}` | `messaging.edit` |
| POST | `/groups/{group}/archive`, `/groups/{group}/restore` | `messaging.edit` |
| DELETE | `/groups/{group}` | `messaging.delete` (private groups only) |
| GET | `/groups/{group}/members` | `messaging.view` |
| POST | `/groups/{group}/members` | `messaging.edit`, or a staff owner or moderator of the group |
| PATCH | `/groups/{group}/members/{member}` | as above |
| DELETE | `/groups/{group}/members/{member}` | as above |
| GET | `/groups/people` | `messaging.create` or `messaging.edit` |

Every permission is checked on the group with its scope (the organization, the group's program or cohort, or groups
the person created). Another organization's group answers `404`; a group outside your scope `403`.

### The group object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `kind` | string | `private`, `program`, `cohort` |
| `audience` | string | `mixed`, `staff`, `participants`, `trainers` |
| `posting` | string | `everyone`, or `moderators` (announcement-only) |
| `status` | string | `active`, `archived` (read only) |
| `name`, `description` | string | |
| `program` | object\|null | `{id, title}` |
| `cohort` | object\|null | `{id, name}` (cohort channels) |
| `created_by` | object\|null | `{id, name}`; null for channels made by the system |
| `members_count` | integer | Open members |
| `last_message_at`, `archived_at`, `created_at`, `updated_at` | date | In the account's format |
| `my_role` | string\|null | Your role if you are a member |
| `can` | object | `{edit, delete}` for you |
| `uploads_on` | boolean | (detail only) files can be shared |

### GET /groups

Query: `status` (`active` default, `archived`, `all`), `kind`, `program_id`, `search` (name), `page`, `per_page`
(max 100). Returns `{ items: [group], meta: {total, page, per_page} }`, most recent activity first.

### POST /groups

| Parameter | Type | Rules |
|---|---|---|
| `name` | string | Required, at most 120 characters |
| `description` | string | Optional, at most 1,000 |
| `audience` | string | Optional, default `mixed` |
| `posting` | string | Optional, default `everyone` |
| `program_id` | integer | Optional; a program of your organization within your scope |
| `member_ids` | integer[] | Optional; people connected to the organization who fit the audience |
| `moderator_ids` | integer[] | Optional; staff, coaches or trainers |

You become the owner. Everyone added is told. Returns `201` with the group.

```http
POST /api/v1/groups
{ "name": "Cohort A founders", "program_id": 7, "member_ids": [51, 52], "moderator_ids": [80] }
```

```json
{
  "success": true,
  "message": "Group created.",
  "data": {
    "id": 12, "kind": "private", "audience": "mixed", "posting": "everyone", "status": "active",
    "name": "Cohort A founders", "description": null,
    "program": { "id": 7, "title": "Youth Agri Fund" }, "cohort": null,
    "created_by": { "id": 5, "name": "Wanjiru Mwangi" },
    "members_count": 4, "last_message_at": null, "archived_at": null,
    "created_at": "23/12/2026 09:12:40", "updated_at": "23/12/2026 09:12:40",
    "my_role": "owner", "can": { "edit": true, "delete": true }, "uploads_on": false
  }
}
```

| Error `code` | Status | When |
|---|---|---|
| `not_connected` | 422 | `errors.user_ids`; the ids in `user_ids` |
| `audience_mismatch` | 422 | Someone does not fit the audience |
| `moderator_not_allowed` | 422 | A participant in `moderator_ids` |
| `not_found` | 404 | `program_id` is not your organization's |
| `forbidden` | 403 | The program is outside your scope |

### PATCH /groups/{group}

Any of `name`, `description`, `audience`, `posting`, `program_id`. Changing the audience needs every member to fit it
(`audience_mismatch`, with `misfits`). A channel's audience and program cannot change (`channel_locked`).

### Archive, restore, delete

- `POST /groups/{group}/archive`: read only for everyone (no posts, edits, pins or uploads). `restore` reopens it.
- `DELETE /groups/{group}`: hidden at once from everyone; messages and files are purged after 30 days. Channels
  cannot be deleted (`channel_locked`): archive them, or switch automatic channels off.

### Members

The member object: `id` (the membership), `user` `{id, name, image, email}`, `role` (`owner`, `moderator`,
`member`), `member_type` (`staff`, `participant`, `coach`, `trainer`), `source` (`manual`, `cohort`, `program`),
`joined_at`, `left_at`, `left_reason` (`left`, `removed`, `left_cohort`, `access_ended`, `group_deleted`),
`last_read_message_id`, `last_read_at`.

- `GET /groups/{group}/members` (`?include_left=1` for history). Owners first.
- `POST /groups/{group}/members` `{user_ids: [..], role: "member"|"moderator"}`: returns the rows opened (people
  already in are skipped). On a channel only staff, coaches and trainers are added by hand; participants come with
  their cohort (`channel_locked`).
- `PATCH /groups/{group}/members/{member}` `{role}`: only staff can be owners (`owner_staff_only`); nobody changes
  their own role (`self_change`); the last owner of a private group stays (`last_owner`).
- A group is never left without an owner. When its last owner loses access (offboarded, deactivated), ownership
  moves at once to the longest-serving staff moderator, else to the organization's owner (added as a member first).
  Audited as `group_role_changed` (`reason: owner_left`) and the new owner gets a notice. The nightly
  `groups:sync-channels` repairs any group missed (an owner deactivated without the access event).
- `DELETE /groups/{group}/members/{member}`: the person is told. Channel members from a cohort leave with their
  cohort (`channel_locked`).

### GET /groups/people

Who can be added: `type` (`staff`, `participant`, `coach`, `trainer`), `search` (name or email), `group_id` (fits that
group's audience, not in it yet) or `audience`. At most 50: `{ items: [{id, name, email, image, type}] }`.

**Example.** An Editor makes an announcement channel for trainers: `POST /groups {"name":"Trainer notices","audience":"trainers","posting":"moderators","member_ids":[80,81]}`. Trainers 80 and 81 can read; only the Editor (the owner) and moderators post.
