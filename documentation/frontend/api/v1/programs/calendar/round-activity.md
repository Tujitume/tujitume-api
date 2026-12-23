## Round activity

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/calendar/rounds/{round}/activity` | `rounds.view` |
| PUT | `/calendar/rounds/{round}/activity` | `rounds.edit` |

A round has an **activity type**: `application_form` (every existing round, the default), `document_submission`,
`assessment`, `physical_meeting`, `virtual_meeting`, `interview`, `training`, `workshop`, `pitch_session`,
`site_visit`, `group_exercise`, `mentorship_session`, `evaluation`, `final_selection`.

The question engine still attaches to any type: an interview round's questions are its scorecard, a training round's
its feedback form. Publishing and finalizing a round work exactly as today (a round still needs at least one question
to publish; `publish_needs_questions` says so).

While the module is on, every existing round response (`GET /programs/rounds/{round}`, the rounds lists...) gains
`activity_type`. While it is off they are exactly as before. Today's round endpoints never change it.

```http
PUT /api/v1/calendar/rounds/7/activity
{ "activity_type": "interview" }
```

```json
{
  "success": true,
  "message": "Round activity saved.",
  "data": {
    "round_id": 7, "program_id": 12, "activity_type": "interview", "types": ["application_form", "document_submission", "..."],
    "has_sessions": true, "questions": 0, "publish_needs_questions": true,
    "sessions": []
  }
}
```

`sessions` lists the round's sessions (create them with `round_id`, see [Sessions](sessions.md)). The change is audited
(`round_activity_changed`, old and new type). Another organization's round answers `404`.
