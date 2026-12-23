## My surveys (the people asked)

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/my/surveys?status=` | signed in |
| GET | `/my/surveys/{participation}?lang=` | the participation is yours |
| PUT | `/my/surveys/{participation}/draft` | yours, and the survey can be answered |
| POST | `/my/surveys/{participation}/submit` | yours, and the survey can be answered |

Any user type (business owners, service providers, coaches, the organization's staff) sees the surveys they were
asked to answer, in organizations where surveys are on. Someone else's participation answers `404`. Saving and
sending are limited to 60 a minute (`429`).

### The participation summary

| Field | Type | Notes |
|---|---|---|
| `id` | integer | the participation (use it in the other routes) |
| `survey_id` | integer | |
| `title` | string | in the person's language |
| `organization` | string | who is asking |
| `state` | string | `open` (can be answered), `completed` or `missed` (closed or past due before answering) |
| `due_soon` | boolean | open, and due within 7 days |
| `participation` | string | `required` or `optional` |
| `anonymous` | boolean | |
| `questions_count` | integer | |
| `due_at` | string or null | the person's own deadline, else the survey's closing time |
| `started` | boolean | a draft is saved |
| `completed_on` | string, true or null | the day answered; `true` on an anonymous survey (no date is kept) |
| `session_id` | integer or null | the session it follows ("after a session" surveys) |

### GET /my/surveys

`status`: `open`, `due` (open and due soon), `completed` or `missed`. Answers `items` (summaries) and `counts`
(`open`, `due`, `completed`, `missed`).

### GET /my/surveys/{participation}?lang=sw

The summary and the form, in `lang` if the survey offers it (else the language last used, else English):
`description`, `consent_text`, `consent_required`, `link_outcomes`, `languages`, `language`, `can_answer`,
`blocked_reason` (`already_submitted`, `closed`, `not_open`, `past_due` or null), `questions` and `draft`.

Each question: `{ id, type, text, help, required, options: [{ value, label }] }`, plus `scale: { min, max }` (rating,
linear scale) and `matrix: { rows: [{ value, label }], columns: [{ value, label }] }`. Send `value`s (the English
options); show `label`s.

`draft`: `{ answers: { "<question id>": value }, consent, saved_at }` or null.

### Answer values

| Type | Value |
|---|---|
| `multiple_choice`, `dropdown` | one option `value` |
| `checkbox` | a list of option values |
| `ranking` | every option value, in order (first is best) |
| `yes_no` | `"yes"` or `"no"` |
| `true_false` | `true` or `false` |
| `rating`, `linear_scale` | a whole number within the scale |
| `number`, `currency`, `percentage` | a number (percentage 0 to 100) |
| `date`, `time`, `datetime` | `YYYY-MM-DD`, `HH:MM`, an ISO date and time |
| `matrix` | `{ "<row>": "<column>" }` |
| `location` | `{ region?, country?, location?, specific_location? }` |
| `email`, `phone`, `url`, `video_link` | a valid address, number or `https://` link |
| text types | a string, up to 5000 characters |

### PUT /my/surveys/{participation}/draft

`{ "answers": { "<question id>": value }, "language"?: "sw", "consent"?: true }`. Saves the answers so far (only
checked for size, up to 200 KB) and returns the form. The draft is encrypted and linked to the person until it is sent,
also on an anonymous survey.

### POST /my/surveys/{participation}/submit

The same body. Every answer is checked against its question (`422` under `answers.<question id>`), required questions
must be answered (`missing_answers`) and, when asked, consent given (`consent_required`). One submission only (`409
already_submitted`). The draft is deleted; on an anonymous survey the answers are stored with no link to the person.
Returns the summary (`state: completed`).

**Example.** Grace opens **My surveys**: *Six months on* from Green Future Foundation, open, due in 2 days. She picks
Kiswahili, answers four of six questions and saves. The next day she opens it again, her answers are there, she ticks
the consent box and sends it.
