# Phase 8 design: program surveys

Module key `surveys` (catalog module `surveys`), folder `app/Modules/Surveys`, migrations `2026_12_23_7000xx`, frontend
namespace `surveys`. Guide section 9 and the to-do "survey for participants after the program". Q-06 (anonymity,
consent, audited exports), Q-16 (system roles), Q-17 (no uploads until virus scanning).

## 1. Switch

`SURVEYS_MODULE_ENABLED` (default off) + the access engine on for the organization + the organization switched on
(`Modules::on('surveys', $org)`). Off: every route answers 404, no listener or scheduled run touches anything.

## 2. Tables (all new)

| Table | What it holds |
|---|---|
| `surveys` | organization, optional program, title, description, `translations` (sw...), `is_template`, `status` (draft, scheduled, open, closed, archived), trigger (`trigger_type`, `trigger_session_id`, `follow_up_months`, `anchor_date`, `anchor_cohort_id`), `opens_at`, `closes_at`, `respond_within_days`, `anonymous`, `participation` (required/optional), `consent_text`, `link_outcomes`, `languages`, `reminder_days`, counters for the anonymous audit. Soft deleted. |
| `survey_questions` | one survey's questions: type (the round question types), text, help, options, `translations`, required, order, the bank question it came from. |
| `survey_bank_questions` | the organization's reusable questions (question bank), same fields + category. Soft deleted. |
| `survey_targets` | who it is for: `program` (participants or applicants), `cohort`, `role` (access role id), `user` (a person). One row each (D-007). |
| `survey_participants` | the respondent's **identity**: who was asked, why (source), status (pending, in_progress, completed, removed), language, due date, reminders sent, the saved draft (encrypted, wiped at submission). One row per person (and per session for session feedback): duplicate prevention. |
| `survey_responses` | the **answers' envelope**: language, consent, submission day, the segment used for comparisons (program, cohort, session, gender, age band, sector, stage, location). `user_id` and `application_id` only when identified. Random UUID key, no timestamps: an anonymous response cannot be ordered or timed against the participants. |
| `survey_answers` | one row per answer (`response_id`, `question_id`, value). Composite key, no auto id. |

## 3. Question types (the existing engine)

The type list is `config('options.question_types')` (the 27 round types, with their aliases and labels in en/sw), read,
not copied. Surveys use every type except `knockout` (application eligibility), `file_upload` (Q-17) and `signature` (a
drawn image). Anonymous surveys also refuse `email` and `phone` (they identify the person). The required check is the
engine's `RoundMatchScore::answerIsProvided`. The browser renders each question with the existing `IInput` and edits it
with the round editor's `QuestionFieldsEditor`.

## 4. Routes and permissions

Staff (`api/v1/surveys`, `program.module:surveys`, `access.gate`; writes `throttle:surveys-changes`):

| Route | Permission |
|---|---|
| `GET surveys`, `GET surveys/{survey}`, `GET surveys/options`, `GET surveys/{survey}/participants`, `GET surveys/{survey}/results`, `GET surveys/{survey}/responses`, `GET surveys/{survey}/outcomes` | `surveys.view` |
| `POST surveys`, `POST surveys/{survey}/duplicate` (a template → a survey, or a copy) | `surveys.create` |
| `PATCH surveys/{survey}`, `PUT surveys/{survey}/questions`, `PUT surveys/{survey}/targets`, `GET surveys/audience/people` | `surveys.edit` |
| `POST surveys/{survey}/publish`, `/close`, `/reopen`, `/archive`, `/remind` | `surveys.publish` |
| `DELETE surveys/{survey}` | `surveys.delete` |
| `GET surveys/{survey}/export` | `surveys.export` |
| `GET surveys/bank`, `POST surveys/bank`, `PATCH|DELETE surveys/bank/{question}` | view / create / edit / delete |

Respondents (`api/v1/my/surveys`, `program.module:surveys,audience`, `@personal`): `GET my/surveys?status=open|due|completed`,
`GET my/surveys/{participation}?lang=sw`, `PUT my/surveys/{participation}/draft`, `POST my/surveys/{participation}/submit`.
Only participations of organizations where the module is on; someone else's participation is 404.

Scope: a list shows the organization's surveys for an organization-wide role, the surveys of its programs for a
program-scoped role (`programIds`), its own surveys for `own`. A survey with no program needs an organization-wide (or
own) scope. Q-16: Editors create, edit, publish, export (not delete); Viewers view and export (D-014); Business Coaches
nothing (they answer as respondents).

## 5. Triggers

| Trigger | Opens |
|---|---|
| `manual` | when published (or at `opens_at`) |
| `before_program`, `mid_program`, `after_mentorship` | at `opens_at` (a date; published without one opens at once) |
| `after_session` | published = waiting; each `SessionCompleted` (Calendar, guarded with `class_exists`) adds that session's attendees (of the session named, or any session of the survey's program) with their own due date (`respond_within_days`) |
| `program_completion` | at `opens_at`, or when the anchor cohort is `completed` or the program is `completed` |
| `follow_up` | `follow_up_months` (3, 6 or 12) after `anchor_date` or the anchor cohort's end date |

`surveys:run` (every 15 minutes, `withoutOverlapping`, idempotent): opens due surveys, closes surveys past `closes_at`,
refreshes audiences of open surveys, sends due reminders, writes the anonymous response counts to the audit log.
Cohort joins and leaves (`CohortMembershipChanged`) add or remove (only unanswered) participants at once.

## 6. Rules and safeguards

- Publish needs: at least one question; every question translated into every offered language; a consent text when
  `link_outcomes`; anonymous surveys never link outcomes and refuse identifying types; targets (except session
  feedback); `closes_at` after `opens_at`. Templates are never published.
- Questions and anonymity cannot change once a survey has responses (`has_responses`); text edits are allowed.
- One response per participation (`already_submitted`, row locked); answers only while answerable (`not_open`,
  `closed`, `past_due`); required questions answered (`missing_answers`); each value checked against its type and
  options (422 with the question's field).
- Consent: when `link_outcomes`, the respondent ticks consent; only consenting identified responses are linked to the
  person's application (outcomes). A survey can make consent a condition of taking part (`consent_required`).
- Anonymous (Q-06): no `user_id` or `application_id` in responses; no submission time (day only), random id; results
  and every group shown only with 5 or more responses (`min_group` 5, else `suppressed`); new responses join results
  and exports 5 at a time (`released`; the rest are `waiting`), so before/after comparisons reveal no one; open text
  answers shuffled;
  the export has no names, no segments, and needs 5 responses; no per-response list; no audit entry per response (the
  scheduled run logs only the count, with no actor or IP).
- Drafts (save and resume) are encrypted and deleted at submission. Answers never go to logs or audit values.
- Another organization's survey, question, person or participation: 404.

## 7. Notifications

- A participant added to an open survey (or a survey opening): in-app notice (`dashboard.<area>.surveys`, by account
  type) and an email for required surveys.
- Reminders to non-responders: on `reminder_days` (days after being asked), each sent once (`reminders_sent`, updated
  with a compare-and-set), in-app and email.
- Pending-task inbox: required surveys waiting for the person (`Scenarios/Surveys/SurveysToAnswer`).

## 8. Audit actions

`survey_created`, `survey_updated`, `survey_published`, `survey_closed`, `survey_archived`, `survey_deleted`,
`survey_exported` (format and row count), `survey_reminder_sent` (counts only), `survey_response_submitted`
(identified: the respondent is the actor; anonymous: the count only, from the scheduled run). Subject types `survey`,
`survey_bank_question`. Old and new values for every change; question and target changes are logged as counts and
types, never answers.

## 9. What stays the same

No existing table, route, response or test changes. The round question engine is read, not changed. With the module
off nothing runs. Shared files: `config/app.php` (provider), `config/status.php` (`survey`, `survey_participant`),
`documentation/.../programs/README.md` (one row), `DECISIONS.md` (Phase 8 rows), a new pending scenario file.

## 10. Integration

- Cohorts: `CohortDirectory` (members, cohort lookup, program cohorts) and `CohortMembershipChanged`.
- Calendar: `App\Modules\Calendar\Events\SessionCompleted` (organizationId, programId, sessionId, cohortIds,
  attendeeUserIds), listened only when the class exists.
- Access: `AccessEngine` (`can`, `scopeOf`, `programIds`), access roles for role targets, `AccessAudit`.
- Mentorship is not built: "after mentorship" is a dated or manual trigger.
