## Conversation (every member)

Participants, coaches, external trainers and staff use the same routes for the groups they are members of. A group
you are not (or no longer) in answers `404`.

| Method | Endpoint | Who |
|---|---|---|
| GET | `/my/groups` | Me |
| GET | `/my/groups/search?q=` | Me (messages in all my groups, at least 2 characters) |
| GET | `/my/groups/{group}` | Members |
| GET | `/my/groups/{group}/messages` | Members |
| GET | `/my/groups/{group}/messages/{message}/thread` | Members |
| GET | `/my/groups/{group}/messages/{message}/reads` | The author, owners and moderators |
| POST | `/my/groups/{group}/messages` | Members (announcement-only: owners and moderators) |
| PATCH | `/my/groups/{group}/messages/{message}` | The author |
| DELETE | `/my/groups/{group}/messages/{message}` | The author, owners and moderators |
| POST, DELETE | `/my/groups/{group}/messages/{message}/pin` | Owners and moderators |
| POST | `/my/groups/{group}/read` | Members |
| POST | `/my/groups/{group}/typing` | Members who may post |
| PATCH | `/my/groups/{group}/membership` | Members (mute) |
| POST | `/my/groups/{group}/leave` | Members of private groups |

**Moderators** are owners, moderators, and staff members of the group who hold `messaging.edit` on it.

### GET /my/groups

`{ items: [group + my + last_message], unread_total }` (muted groups do not count in `unread_total`). `status`:
`all` (default), `active`, `archived`.

| `my` field | Description |
|---|---|
| `member_id`, `role`, `member_type`, `source` | Your membership |
| `moderates` | You may pin, remove anyone's message and post in announcement-only groups |
| `can_post`, `can_leave` | |
| `muted`, `muted_until` | |
| `last_read_message_id`, `unread_count` | |

`last_message`: `{id, author, preview (120 characters), removed, has_attachments, created_at}`.

### GET /my/groups/{group}

The group with `my`, plus `members` (open members), `pinned` (messages), `uploads_on`, `max_message_length`.

### The message object

| Field | Type | Description |
|---|---|---|
| `id`, `group_id` | integer | |
| `parent_id` | integer\|null | The thread it belongs to |
| `author` | object | `{id, name, image}` |
| `is_mine` | boolean | |
| `body` | string\|null | Null when removed |
| `removed`, `removed_by_moderator` | boolean | A removed message shows as "message removed" |
| `edited`, `edited_at` | | |
| `pinned`, `pinned_at`, `pinned_by` | | |
| `reply_count`, `last_reply_at` | | Thread roots |
| `mentions` | array | `[{id, name}]` |
| `attachments` | array | See [Files](files.md) |
| `read_count` | integer | Members (not the author) who read it |
| `created_at` | date | |

### GET /my/groups/{group}/messages

Thread roots only, newest first. Query: `before` / `after` (a message id), `q` (search), `limit` (max 100, default
30). Returns `{ items, has_more }`. `GET .../messages/{message}/thread` returns `{ message, replies }` (oldest first).

### POST /my/groups/{group}/messages

| Parameter | Type | Rules |
|---|---|---|
| `body` | string | At most 4,000 characters. Required unless files are attached |
| `parent_id` | integer | Optional: reply in this message's thread (a reply to a reply joins the first message's thread) |
| `mentions` | integer[] | Optional: user ids of members (others are dropped) |
| `attachment_ids` | integer[] | Optional: your uploads in this group, not sent yet (at most 10) |

```http
POST /api/v1/my/groups/12/messages
{ "body": "Week 3 slides are up. @Amina can you share yours?", "mentions": [51] }
```

```json
{
  "success": true,
  "message": "Sent.",
  "data": {
    "id": 345, "group_id": 12, "parent_id": null,
    "author": { "id": 80, "name": "Peter Otieno", "image": null }, "is_mine": true,
    "body": "Week 3 slides are up. @Amina can you share yours?",
    "removed": false, "removed_by_moderator": false, "edited": false, "edited_at": null,
    "pinned": false, "pinned_at": null, "pinned_by": null, "reply_count": 0, "last_reply_at": null,
    "mentions": [{ "id": 51, "name": "Amina Hassan" }], "attachments": [], "read_count": 0,
    "created_at": "23/12/2026 09:15:02"
  }
}
```

Phone numbers and email addresses are replaced with `***`, the same rule as one-to-one messages, so members cannot
collect each other's contacts: "Call me on +254 712 345 678" is saved as "Call me on ***". Only a staff-only group
(`audience: staff`) keeps them; when such a group is opened to others, its history is masked first. Bad words are
masked with the platform's word list. Links are kept as written. Edits follow the same rules.

| Error `code` | Status | When |
|---|---|---|
| `invalid` | 422 | No text and no files |
| `too_long` | 422 | Over 4,000 characters |
| `group_archived` | 422 | Archived |
| `announcement_only` | 403 | Only owners and moderators post |
| `not_found` | 404 | `parent_id` or a file is not in this group, or a file is not yours or was sent already |
| `file_blocked` | 422 | A file failed the virus check |

### Edit, remove, pin

- `PATCH .../messages/{message}` `{body}`: the author only; `edited` becomes true.
- `DELETE .../messages/{message}`: a soft delete. Everyone sees "message removed"; the text is kept hidden for 30 days
  (for moderation) and then wiped. Audited as `group_message_deleted` (who removed it, never the text).
- `POST .../pin` and `DELETE .../pin`: at most 25 pinned messages per group.

### Read receipts

- `POST /my/groups/{group}/read` `{message_id}` (default: the latest): your read position; it never moves back.
  Sends `read` live.
- `GET .../messages/{message}/reads`: `{ read: [{id, name, read_at}], not_read_count }`.

### Mute and leave

- `PATCH /my/groups/{group}/membership` `{muted: true, hours: 1|8|24|168}` (no `hours`: until you unmute) or
  `{muted: false}`. Muted: no notices for announcements and replies; mentions still reach you.
- `POST /my/groups/{group}/leave`: private groups only. Program and cohort channels follow your cohort
  (`channel_locked`); the last owner cannot leave (`last_owner`).

**Example.** Amina opens Messages › Groups: `GET /my/groups` shows "Cohort A founders" with `unread_count: 3`. She
opens it (`GET /my/groups/12/messages`), replies in a thread (`POST .../messages {"body":"Done","parent_id":345}`)
and marks it read (`POST /my/groups/12/read`). Peter sees the read receipt live.
