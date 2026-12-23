## Question bank

The organization's own questions, ready to add to any survey or template (`bank_question_id` in
[`PUT …/questions`](surveys.md#put-surveyssurveyquestions)). A survey keeps its own copy: changing or deleting a bank
question never changes a survey.

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/surveys/bank` | `surveys.view` |
| POST | `/surveys/bank` | `surveys.create` |
| PATCH | `/surveys/bank/{question}` | `surveys.edit` on the question |
| DELETE | `/surveys/bank/{question}` | `surveys.delete` on the question |

### The bank question object

| Field | Type | Notes |
|---|---|---|
| `id` | integer | |
| `question_type` | string | a survey question type |
| `question_text`, `help_text` | string, string or null | English |
| `options` | array | as for survey questions |
| `translations` | object | `{ "sw": { "text", "help", "options" } }` |
| `is_required` | boolean | the default when added to a survey |
| `category` | string or null | up to 80, e.g. "Satisfaction" |
| `times_used` | integer | how many times it was added to a survey |
| `created_at`, `updated_at` | string | reader's date format |

### GET /surveys/bank

| Query | Notes |
|---|---|
| `q` | words of the question |
| `category` | one category |
| `type` | one question type |

Answers `items` (by category, then text; at most 500) and `categories` (every category in use).

### POST /surveys/bank, PATCH /surveys/bank/{question}

The fields of a survey question (`question_type`, `question_text`, `help_text`, `options`, `translations`,
`is_required`) and `category`. `PATCH` changes only what is sent. Field errors come under `question.<field>`, for
example `question.options`. Returns `201` (create) or `200` with the question.

### DELETE /surveys/bank/{question}

Super Admins and Admins. Surveys that used it keep their copy.
