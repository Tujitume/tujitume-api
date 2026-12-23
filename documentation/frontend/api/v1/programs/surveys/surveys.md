## Surveys and templates

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/surveys` | `surveys.view` |
| GET | `/surveys/options` | `surveys.view` |
| GET | `/surveys/audience/people?q=` | `surveys.edit` |
| GET | `/surveys/{survey}` | `surveys.view` on the survey |
| POST | `/surveys` | `surveys.create` (on the program, if one is given) |
| PATCH | `/surveys/{survey}` | `surveys.edit` on the survey |
| PUT | `/surveys/{survey}/questions` | `surveys.edit` on the survey |
| PUT | `/surveys/{survey}/targets` | `surveys.edit` on the survey |
| POST | `/surveys/{survey}/duplicate` | `surveys.view` on the source and `surveys.create` |
| POST | `/surveys/{survey}/publish` | `surveys.publish` on the survey |
| POST | `/surveys/{survey}/close` | `surveys.publish` on the survey |
| POST | `/surveys/{survey}/reopen` | `surveys.publish` on the survey |
| POST | `/surveys/{survey}/archive` | `surveys.publish` on the survey |
| POST | `/surveys/{survey}/remind` | `surveys.publish` on the survey |
| DELETE | `/surveys/{survey}` | `surveys.delete` on the survey |

Changes are limited to 60 a minute per person (`429`).

### The survey object

| Field | Type | Notes |
|---|---|---|
| `id` | integer | |
| `title`, `description` | string, string or null | English (the base language) |
| `is_template` | boolean | a template is never sent; make a survey from it (duplicate) |
| `template_id` | integer or null | the template it was made from |
| `status` | string | `draft`, `scheduled`, `open`, `closed` or `archived` |
| `status_meta` | object | `{ value, label, color }` |
| `program` | object or null | `{ id, title }`; null: an organization-wide survey |
| `trigger` | object | `{ type, session_id, follow_up_months, anchor_date, anchor_day, anchor_cohort_id }` (below) |
| `opens_at`, `closes_at` | string or null | ISO moments (UTC); null `opens_at`: opens when published |
| `respond_within_days` | integer or null | each person's own deadline after being asked (the closing time wins when sooner) |
| `anonymous` | boolean | see [anonymous surveys](README.md#anonymous-surveys) |
| `participation` | string | `required` or `optional` |
| `consent_required` | boolean | people must tick the consent statement to answer |
| `link_outcomes` | boolean | consenting answers are linked to the person's program result (identified surveys only) |
| `languages` | array | the languages people may answer in, e.g. `["en","sw"]` |
| `reminder_days` | array | days after being asked to remind people who have not answered, e.g. `[3,7]` (at most 5) |
| `questions_count`, `responses_count`, `asked_count` | integer | |
| `created_by` | object or null | `{ id, name }` |
| `published_at`, `opened_at`, `closed_at`, `archived_at`, `created_at`, `updated_at` | string or null | reader's date format |
| `can` | object | `edit`, `publish`, `delete`, `export` for the signed-in person |

The detail (`GET /surveys/{survey}`) and every change also return `translations`, `consent_text`, `questions`,
`targets` and (`GET` only) `problems`: what still stops a draft from being published, by field (empty when ready).

`anchor_day` is `anchor_date` as `YYYY-MM-DD` for edit forms (`anchor_date` comes in the reader's date format).

### Triggers

| `trigger_type` | Opens | Needs |
|---|---|---|
| `manual` | when published, or at `opens_at` | |
| `before_program` | when published, or at `opens_at` (pick a date before the program starts) | |
| `mid_program` | at `opens_at` (pick a date in the program), or when published | |
| `after_mentorship` | when published, or at `opens_at` | |
| `after_session` | as each session completes (Calendar): the session's attendees are asked, one answer per session | `trigger_session_id`, or a program (every session of the program); no audience needed |
| `program_completion` | when the program, or the `anchor_cohort_id` cohort, is completed; or at `opens_at` | a program or a cohort |
| `follow_up` | `follow_up_months` (3, 6 or 12) after `anchor_date`, else after the anchor cohort's end date | `follow_up_months` and an anchor |

A published survey whose opening time is in the future is `scheduled`; the scheduler opens it (and asks its audience).

### GET /surveys

| Query | Notes |
|---|---|
| `kind` | `survey` or `template` |
| `status` | one of the statuses |
| `program_id` | one program |
| `q` | words of the title |

Answers `items` (survey objects, newest change first, at most 500) and `stats`: the number of surveys (not templates) at
each status.

### GET /surveys/options

What the builder offers: `question_types` (`{ value, en, sw, aliases, group }`), `identifying_types` (refused on
anonymous surveys), `triggers`, `follow_up_months`, `participation`, `languages`, `target_types`, `program_audiences`,
`dimensions` (comparison groups), `min_group` (5), and the reader's `programs`, `cohorts` and access `roles`.

### GET /surveys/audience/people?q=

Up to 20 people connected to the organization (team, applicants, cohort members, round reviewers, linked service
providers) whose name or email matches `q` (2 or more characters): `{ id, name, email, user_type_id }`.

### POST /surveys

| Parameter | Type | Rules |
|---|---|---|
| `title` | string | Required, up to 200 |
| `description` | string | Optional, up to 5000 |
| `is_template` | boolean | Optional; a template has no audience and is never published |
| `program_id` | integer | Optional. A program of your organization; without it, needs `surveys.create` for the whole organization (or `own`) |
| `translations` | object | Optional. `{ "sw": { "title", "description", "consent_text" } }` |
| `languages` | array | Optional. `en`, `sw`; English is always offered |
| `trigger_type` | string | Optional, default `manual` |
| `trigger_session_id`, `follow_up_months`, `anchor_date`, `anchor_cohort_id` | | Optional, see Triggers |
| `opens_at`, `closes_at` | string | Optional dates; the close after the open |
| `respond_within_days` | integer | Optional, 1 to 365 |
| `anonymous` | boolean | Optional, default false (identified) |
| `participation` | string | Optional, `required` or `optional` (default) |
| `consent_text`, `consent_required`, `link_outcomes` | | Optional. Linking to outcomes needs a consent statement |
| `reminder_days` | array | Optional, up to 5 numbers from 1 to 90 |
| `questions` | array | Optional, as in `PUT …/questions` |

Returns `201` with the survey.

### PATCH /surveys/{survey}

Any field of `POST` except `questions`. After the first response, `anonymous`, `link_outcomes`, `program_id` and
`trigger_type` are fixed (`422 has_responses`); `anonymous` is fixed once published (`422 published`). An archived
survey cannot change (`422 archived`).

### PUT /surveys/{survey}/questions

The whole list, in order (at most 100). Each question:

| Field | Notes |
|---|---|
| `id` | an existing question of this survey (omit for a new one) |
| `bank_question_id` | copy a question bank entry (new questions only); any other field sent replaces that part of the copy |
| `question_type` | a type from `options.question_types` (aliases accepted) |
| `question_text` | required, up to 500 |
| `help_text` | optional, up to 1000 |
| `options` | choices (`multiple_choice`, `dropdown`, `checkbox`, `ranking`: 2 to 50, all different); a matrix: `"row:…"` and `"col:…"` (1+ rows, 2+ columns); a scale: `"min:N"`, `"max:N"` (0 to 10) |
| `translations` | `{ "sw": { "text", "help", "options": [same order] } }` |
| `is_required` | boolean |

A question left out is removed. After the first response only the wording (text, help, translations) can change.

```json
{
  "questions": [
    { "question_type": "linear_scale", "question_text": "How useful was the program?", "options": ["min:1", "max:5"], "is_required": true,
      "translations": { "sw": { "text": "Programu ilikuwa na manufaa kiasi gani?" } } },
    { "question_type": "multiple_choice", "question_text": "Best part?", "options": ["Training", "Mentoring", "Funding"],
      "translations": { "sw": { "text": "Sehemu bora?", "options": ["Mafunzo", "Ushauri", "Ufadhili"] } } },
    { "bank_question_id": 4 }
  ]
}
```

### PUT /surveys/{survey}/targets

Who the survey is for (at most 200; replaces the list). A template has no audience (`422 template`).

| Target | Reaches |
|---|---|
| `{ "type": "program", "id": 7, "audience": "participants" }` | applicants approved, awarded, in monitoring or completed (default) |
| `{ "type": "program", "id": 7, "audience": "applicants" }` | everyone who applied |
| `{ "type": "cohort", "id": 4 }` | the cohort's current members (Cohort Management) |
| `{ "type": "role", "id": 15 }` | the organization's holders of that access role |
| `{ "type": "user", "id": 88 }` | one person connected to the organization |

A program survey can be sent only to its own program and its cohorts. You need `surveys.edit` on every program
targeted. While a survey is open, changing the audience asks the new people at once and stops asking people who left
(unless they already answered).

### POST /surveys/{survey}/duplicate

`{ "title"?, "as_template"?, "program_id"? }`. From a template: a new draft survey. From a survey: a copy (or, with
`as_template: true`, a template). Questions, settings and translations are copied, and the audience too for a survey copied within its own program; answers never are.
Returns `201`.

### POST /surveys/{survey}/publish

A ready draft becomes `open` (the audience is asked now) or `scheduled`. Not ready: `422 not_ready` with each problem
under its field (same as `problems`).

### POST /surveys/{survey}/close, /reopen, /archive

Close: no more answers (drafts are kept but cannot be sent). Reopen: `{ "closes_at"? }`, a new closing time in the future (needed when the old one has passed).
Archive: a closed or draft survey leaves the lists; its results stay readable.

### POST /surveys/{survey}/remind

A reminder now to everyone who has not answered and was not reminded in the last 24 hours. Answers `{ "sent": 3 }`.
Only while open (`422 invalid_status`).

### DELETE /surveys/{survey}

Super Admins and Admins. Close it first (`422 close_first`). The survey and its answers leave every list.
