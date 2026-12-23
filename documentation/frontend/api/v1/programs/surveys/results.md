## Results

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/surveys/{survey}/participants?status=&page=` | `surveys.view` on the survey |
| GET | `/surveys/{survey}/results?group_by=&…` | `surveys.view` on the survey |
| GET | `/surveys/{survey}/outcomes` | `surveys.view` on the survey |
| GET | `/surveys/{survey}/responses?page=` | `surveys.view` on the survey; identified surveys only |
| GET | `/surveys/{survey}/export` | `surveys.export` on the survey |

### The response rate (`rate`)

Returned by `participants` and `results`.

| Field | Notes |
|---|---|
| `asked`, `pending`, `started`, `completed`, `overdue` | people (removed people are not counted) |
| `rate` | `completed` / `asked`, in percent (one decimal) |
| `responses` | answers stored |
| `by_source` | `[{ source, asked, started, completed, rate }]`; source `program`, `cohort`, `role`, `user` or `session` |
| `by_cohort` | `[{ cohort: { id, name }, asked, started, completed, rate }]`, from who was asked |
| `by_session` | "after a session" surveys: `[{ session_id, asked, started, completed, rate }]` |
| `by_day` | `[{ day, completed }]` (`day` is `YYYY-MM-DD`) |

### GET /surveys/{survey}/participants

Who was asked and whether they answered (never what): `items` of `{ id, person: { id, name }, source, session_id,
status, status_meta, invited_at, due_at, completed_on, reminders_sent, last_reminded_at }`, 50 a page, `meta` and
`rate`. `status`: `pending`, `in_progress`, `completed` or `removed` (left out unless asked for). An anonymous survey
gives no `completed_on`.

### GET /surveys/{survey}/results

| Query | Notes |
|---|---|
| `group_by` | compare groups: `cohort`, `program`, `session`, `gender`, `age_band`, `sector`, `stage`, `location`, `language` |
| `cohort_id`, `program_id`, `session_id`, `language`, `from`, `to` | narrow the responses (identified surveys only; `filters_applied` says whether they were used) |

```json
{
  "success": true,
  "message": "Results.",
  "data": {
    "rate": { "asked": 12, "completed": 9, "rate": 75.0, "...": "..." },
    "filters_applied": true,
    "results": {
      "anonymous": false, "min_group": null, "responses": 9, "waiting": 0, "suppressed": false, "group_by": "gender",
      "questions": [
        { "question_id": 51, "type": "linear_scale", "text": "How useful was the program?", "answered": 9, "skipped": 0,
          "chart": "scale", "min": 1, "max": 5, "average": 4.22,
          "options": [{ "value": 1, "count": 0, "percent": 0.0 }, { "value": 5, "count": 4, "percent": 44.4 }] },
        { "question_id": 52, "type": "short_answer", "text": "One thing to change?", "answered": 6, "skipped": 3,
          "chart": "text", "answers": ["More field visits", "…"] }
      ],
      "groups": [
        { "key": "female", "label": "female", "responses": 5, "suppressed": false, "questions": [ "…" ] },
        { "key": "male", "label": "male", "responses": 4, "suppressed": false, "questions": [ "…" ] }
      ]
    }
  }
}
```

Each question has `answered`, `skipped` and a `chart`:

| `chart` | Types | Data |
|---|---|---|
| `bar` | single choice, yes/no, true/false, checkboxes (`multiple: true`), time (by hour), location (top 20) | `options: [{ value, count, percent }]` |
| `ranking` | ranking | `options: [{ value, count, average_rank, first }]`, best first |
| `scale` | rating, linear scale | `min`, `max`, `average`, `options` per point |
| `number` | number, currency, percentage | `stats: { average, min, max, median, total }` |
| `timeline` | date, date and time | `options: [{ value: "YYYY-MM", count }]` |
| `matrix` | matrix | `rows: [{ row, columns: [{ value, count }] }]` |
| `text` | text types | `answers` (up to 100; shuffled on an anonymous survey; none inside groups) |

**Anonymous surveys:** `min_group` is 5. With fewer than 5 responses shown, `suppressed` is true and `questions` is
empty. A group with `suppressed: true` has no `questions`. `responses` counts what is shown; `waiting` (0 to 4) the
newest responses not shown yet: they are added when there are 5. Filters are ignored.

### GET /surveys/{survey}/outcomes

Results grouped by the respondent's program result (the application's status: `approved`, `awarded`, `in_monitoring`,
`completed`, …), using only identified responses whose respondent gave consent. `consenting` is their number. A survey
that is anonymous or not linked to outcomes answers `422 not_linked`.

### GET /surveys/{survey}/responses

Identified surveys only (`403 anonymous` otherwise). 25 a page, newest first: `{ id, respondent: { id, name },
submitted_on, language, consent_given, cohort, session_id, answers: { "<question id>": value } }`.

### GET /surveys/{survey}/export

A CSV file (UTF-8). Identified: response, day, respondent, email, language, consent, program, cohort, session, then one
column per question. Anonymous: the question columns only, rows in random order, and only once 5 responses can be shown
(`422 too_few_responses`). Cells that a spreadsheet would run as a formula start with `'`. Every export is in the audit
log (`survey_exported`: format, rows, anonymous), never its content.
