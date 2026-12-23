## Ratings and performance history

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/trainers/{trainer}/ratings?program_id=` | `providers.view` |
| GET | `/trainers/{trainer}/performance` | `providers.view` |

Participants rate trainers on their side ([My trainer work](my-trainer.md#ratings-participants)): 1 to 5 and an optional comment, once per session and trainer, only for sessions they attended.

### GET /trainers/{trainer}/ratings

| Field | Type | Description |
|---|---|---|
| `count` | integer | Always shown |
| `average` | number\|null | `null` below `shown_from` ratings |
| `distribution` | object | `{ "5": 3, "4": 1, ... }`, each `null` below `shown_from` |
| `shown_from` | integer | 3 (setting `TRAINERS_RATING_MIN_GROUP`) |
| `comments` | array | `[{ rating, comment, created_at }]`, newest first, at most 50, **never with names**; empty below `shown_from` |

```json
{
  "success": true,
  "message": "Ratings.",
  "data": {
    "count": 4, "average": 4.25, "distribution": { "5": 2, "4": 1, "3": 1, "2": 0, "1": 0 }, "shown_from": 3,
    "comments": [ { "rating": 5, "comment": "Clear examples from real farms.", "created_at": "21/01/2027 18:02:44" } ]
  }
}
```

### GET /trainers/{trainer}/performance

| Field | Type | Description |
|---|---|---|
| `sessions_delivered` | integer | Sessions completed, or ended and not cancelled (Calendar) |
| `sessions_upcoming` | integer | |
| `attendance_rate` | number\|null | Attended ÷ expected over delivered sessions (0 to 1) |
| `ratings` | object | As above, without comments |
| `deliverables` | object | `{ total, accepted, on_time, late, overdue, waiting_review, on_time_rate }` |
| `by_program` | array | `[{ program: {id, title}, sessions_delivered, attendance_rate, rating_count, average_rating, deliverables }]` |
| `calendar_connected` | boolean | `false` when the Calendar module is not installed (session figures are 0) |

A deliverable is **on time** when it was submitted by the end of its due date (no due date: on time).

**Example.** Wanjiru delivered 6 sessions of *Youth Agri Fund* with 108 of 120 participants present (`attendance_rate` 0.9), has 14 ratings averaging 4.4, and 5 of her 6 accepted deliverables came in on time (`on_time_rate` 0.8333).
