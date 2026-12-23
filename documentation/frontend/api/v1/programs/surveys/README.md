# Program surveys API v1

**Base URL:** `/api/v1/surveys` (the organization's staff) and `/api/v1/my/surveys` (the people a survey was sent to)

Surveys ask a program's people questions: before a program, after a training session, in the middle, after
mentorship, at the end, and 3, 6 or 12 months later. They use the same question types as round questions, can be
sent in English and Swahili, and can be anonymous.

The module is **off by default**. It works for an organization only when:
1. `SURVEYS_MODULE_ENABLED=true` (the platform switch);
2. the [access engine](../access/README.md) is on for the organization;
3. a Tujitume admin switched Program surveys on for it (Admin › Access engine), or `PROGRAM_MODULES_ALL_ORGANIZATIONS=true`.

While it is off, every route on these pages answers `404` (`errors.code: module_off`).

| Area | Reference |
|---|---|
| Surveys and templates: list, build, questions, audience, schedule, publish, close, remind | [Surveys](surveys.md) |
| The organization's question bank | [Question bank](question-bank.md) |
| Response rate, results, comparisons, outcomes, single responses, export | [Results](results.md) |
| The respondent's side: list, answer, save and resume, submit | [My surveys](my-surveys.md) |

## Who may do what

| Permission | Super Admin, Admin | Editor | Viewer | Business Coach |
|---|---|---|---|---|
| `surveys.view` (lists, details, results, participants) | yes | yes | yes | no |
| `surveys.export` | yes | yes | yes | no |
| `surveys.create` (new surveys, templates, bank questions) | yes | yes | no | no |
| `surveys.edit` (questions, audience, schedule) | yes | yes | no | no |
| `surveys.publish` (publish, close, reopen, archive, remind) | yes | yes | no | no |
| `surveys.delete` | yes | no | no | no |

Custom roles can hold these for the whole organization, for some programs, or for the surveys the person created
(`own`). A survey with no program (an organization-wide survey) needs the permission for the whole organization or
`own`. Templates and bank questions are visible to anyone with `surveys.view` or `surveys.create`.

Answering a survey needs no permission: only being in its audience (`/my/surveys`, any signed-in user type).

## Rules

| Rule | Error `code` | Status |
|---|---|---|
| A survey, question, person or participation of another organization | `not_found` | 404 |
| A survey you can see but may not change | `forbidden` | 403 |
| Publishing a survey that is not ready (no questions, no audience, a missing translation, …) | `not_ready` (each problem under its field) | 422 |
| Only a draft is published; only an open or scheduled survey is closed; only a closed one reopened | `invalid_status` | 422 |
| Archive or delete an open or scheduled survey | `close_first` | 422 |
| After the first response: no new or removed questions, no type or option changes, anonymity, outcome link, program and trigger are fixed | `has_responses` | 422 |
| Anonymity cannot change once the survey has gone out | `published` | 422 |
| An anonymous survey cannot ask for an email address or phone number, nor be linked to program results | `not_ready` | 422 |
| One answer per person per survey (per session for "after a session") | `already_submitted` | 409 |
| Answering a closed, not yet open or past-due survey | `closed`, `not_open`, `past_due` | 422 |
| Required questions without an answer | `missing_answers` (each under `answers.{question id}`) | 422 |
| Consent required and not given | `consent_required` | 422 |
| Single responses of an anonymous survey | `anonymous` | 403 |
| An anonymous export with fewer than 5 responses | `too_few_responses` | 422 |

Question types: the round engine's 27 types except `knockout`, `file_upload` and `signature` (uploads stay off until
a virus scanner is set up). `GET /surveys/options` lists them.

## Anonymous surveys

An anonymous survey keeps who answered apart from what was answered:
- a response has a random id, the day only (no time), no person and no application;
- results show only when 5 or more responses can be shown; any group of fewer than 5 is hidden, and while the hidden
  groups together hold fewer than 5, the smallest shown group is hidden too, so no group can be worked out by
  subtraction;
- new responses join the results and exports **5 at a time** (`waiting` says how many are not shown yet), so comparing
  the results before and after one person answers never shows that person's answers;
- filters (cohort, dates, language) are ignored; no single responses; the export has no names, dates or groups;
- the audit log has no entry per response: the scheduled run writes only the count, with no person.

Staff still see who has answered (for reminders and the response rate), never which answers are theirs.

## Errors

```json
{
  "success": false,
  "message": "The survey is not ready to send.",
  "errors": {
    "code": "not_ready",
    "questions": ["Add at least one question."],
    "translations.sw.title": ["Translate the title."]
  }
}
```

## Events, notices and the scheduler

- `surveys:run` runs every 15 minutes (on one server): opens scheduled surveys when their date comes (or when the
  program or cohort is completed), closes surveys after their closing time, asks newcomers (new program participants,
  new role holders), sends the reminders that are due and logs anonymous response counts. Running it twice does
  nothing twice.
- `CohortMembershipChanged` (Cohort Management): a person who joins a targeted cohort is asked; one who leaves before
  answering is no longer asked.
- `SessionCompleted` (Calendar): surveys "after a session" ask the session's attendees.
- People asked get an in-app notice (and an email when the survey is required). Reminders go in-app and by email.
  Notice, email and Pending-task links open the person's My surveys page with `?survey=@<participation id>` (the
  frontend encodes the id): `dashboard.entrepreneur.surveys`, `dashboard.serviceProvider.surveys`,
  `dashboard.businessCoach.surveys` (Business Coaches) or `dashboard.programOrg.mySurveys` (team members).
- Audit actions: `survey_created`, `survey_updated`, `survey_published`, `survey_closed`, `survey_archived`,
  `survey_deleted`, `survey_exported`, `survey_reminder_sent` (counts only), `survey_response_submitted` (identified
  surveys; anonymous surveys log the count only). Subject types `survey`, `survey_bank_question`. Answers are never in
  the audit log.

## Easy example

Amina runs *Youth Agri Fund 2027*.
1. `POST /surveys/12/duplicate` `{"program_id":7}` makes a draft from the template *End of program feedback*.
2. `PUT /surveys/31/targets` `{"targets":[{"type":"program","id":7,"audience":"participants"}]}`, then
   `PATCH /surveys/31` `{"trigger_type":"follow_up","follow_up_months":6,"anchor_date":"2027-06-30","anonymous":true,"reminder_days":[3,7]}`.
3. `POST /surveys/31/publish`: the survey is `scheduled` and opens on 30 December 2027 (6 months after 30 June).
4. That day the twelve participants see it under **My surveys**. Grace answers half, saves (`PUT …/draft`), finishes
   the next morning (`POST …/submit`).
5. Amina opens `GET /surveys/31/results` once 5 have answered and sees the charts; she never sees whose answers are whose.
