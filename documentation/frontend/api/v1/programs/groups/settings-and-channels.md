## Settings and channels

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/groups/settings` | `messaging.view` |
| PATCH | `/groups/settings` | `messaging.delete` (Super Admin, Admin) |
| POST | `/groups/channels/sync` | `messaging.create` |

### Settings

| Field | Type | Rules |
|---|---|---|
| `retention_months` | integer | 6 to 60, default 24 (Q-06) |
| `auto_channels` | boolean | Program and cohort channels made from cohort membership. Default on |
| `max_file_mb` | integer | 1 to `max_file_mb_cap` (50), default 25 |
| `allowed_kinds` | string[] | Any of `image`, `video`, `document`. Empty: no files |

Read-only in the answer: `retention` `{min, max, default}`, `max_file_mb_cap`, `kinds`, `uploads_on`,
`max_message_length`, `updated_at`. A retention change is audited as `group_retention_changed`; the rest as
`group_settings_changed`.

```json
{ "success": true, "message": "Group settings.", "data": {
  "retention_months": 24, "retention": { "min": 6, "max": 60, "default": 24 }, "auto_channels": true,
  "max_file_mb": 25, "max_file_mb_cap": 50, "allowed_kinds": ["image", "video", "document"],
  "kinds": ["image", "video", "document"], "uploads_on": false, "max_message_length": 4000, "updated_at": null } }
```

### Retention

`groups:purge` runs every night and can run any number of times:
- a message and its files are deleted `retention_months` after the later of its posting and the end of its program.
  Tujitume has no program end date, so a program ends with the last end date of its cohorts (a cohort channel: its
  cohort's end date). A cohort without an end date keeps the program running;
- a removed message's hidden text is wiped 30 days after removal;
- a deleted group is purged (messages, files, members) 30 days after deletion;
- each purge is audited as `group_purged` with counts only.

### Channels

With `auto_channels` on, a cohort's channel and its program's channel are made the first time someone joins the cohort
(audience `participants`, `posting` `everyone`; staff can change posting to make it announcement-only). Joining adds
the person, leaving removes them. `POST /groups/channels/sync` (and the nightly `groups:sync-channels`) makes every
channel and member list right at once, for cohorts that existed before group messaging was switched on:

```json
{ "success": true, "message": "Channels synced.", "data": { "channels_created": 2, "members_added": 14, "members_removed": 0 } }
```

| Error `code` | Status | When |
|---|---|---|
| `auto_channels_off` | 422 | Switched off in the settings |
| `cohorts_unavailable` | 422 | Cohorts are not set up on the server yet |

**Example.** An Admin shortens retention to 12 months: `PATCH /groups/settings {"retention_months":12}`. From the next
night, messages from programs whose last cohort ended over 12 months ago are deleted.
