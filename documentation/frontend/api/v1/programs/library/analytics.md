## Analytics

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/library/items/{item}/analytics` | `library.view` |
| GET | `/library/items/{item}/analytics/export` | `library.export` |

A **view** is counted when a person opens an item's page or shows its file (once per person and item every 5 minutes, so
the page plus its file, or a refresh, is one view); a **download** when they download its file
(downloads are also in the audit log). Staff previews are not counted. Views and downloads are kept 24 months (Q-06), then
deleted by `library:tick`.

### GET /library/items/{item}/analytics

```json
{
  "success": true,
  "message": "Library analytics.",
  "data": {
    "totals": { "people": 25, "views": 61, "downloads": 12, "viewers": 22, "downloaders": 9, "opened": 22, "acknowledged": 18 },
    "by_audience": [
      { "audience_id": 5, "type": "participants", "target_id": 12, "target_name": "Youth Agri Fund", "people": 20, "opened": 18, "downloaded": 8, "acknowledged": 15 },
      { "audience_id": 6, "type": "role", "target_id": 9, "target_name": "Trainer", "people": 5, "opened": 4, "downloaded": 1, "acknowledged": 3 }
    ],
    "by_match": { "participants": { "views": 50, "downloads": 10 }, "role": { "views": 11, "downloads": 2 } },
    "daily": [{ "date": "2026-11-24", "views": 0, "downloads": 0 }],
    "waiting": { "count": 7, "people": [{ "id": 88, "name": "Peter Mutua" }] },
    "retention_months": 24
  }
}
```

| Field | Description |
|---|---|
| `totals.people` | Everyone the item reaches now (without the revoked) |
| `totals.opened`, `acknowledged` | Of those people, how many opened it, how many acknowledged (from `ack_from_version`) |
| `by_audience` | The same per audience. A person in two audiences counts in both |
| `by_match` | Views and downloads by the audience the person reached it through |
| `daily` | The last 30 days |
| `waiting` | Required items: who has not opened it (required reading) or not acknowledged it; up to 100 names |

### GET /library/items/{item}/analytics/export

A CSV, one row per person reached or who opened it: name, still shared, views, downloads, first and last opened,
acknowledged at. Names only, no contact details. A cell starting with `=`, `+`, `-` or `@` is written as text. Audited as
`library_exported` with the number of rows.
