# Phase 8 report: Program surveys

Module key `surveys`, catalog module `surveys`, code in `app/Modules/Surveys`, routes `routes/api/surveys.php`
(loaded by the module's provider), migration `2026_12_23_700001_create_surveys_tables.php` (tables `surveys`,
`survey_questions`, `survey_bank_questions`, `survey_targets`, `survey_participants`, `survey_responses`,
`survey_answers`), email views `resources/views/surveys/`, frontend namespace `surveys`. Design: `PHASE8_DESIGN.md`.
Decisions: D-068 to D-075 in `DECISIONS.md`. API docs: `documentation/frontend/api/v1/programs/surveys/`.

While the module is off (`SURVEYS_MODULE_ENABLED`, the access engine, and the per-organization switch), every survey
route answers 404 `module_off`, `surveys:run` and the listeners do nothing for that organization, the sidebar items are
hidden and the pages say "not available". Nothing else in the app changes.

## What was built, and how it works

### 1. Surveys, templates and the question bank
- A survey belongs to the organization, or to one program. It has a title and description (with Kiswahili
  translations), questions, who it is for, when it is sent, and privacy settings.
- Statuses: draft, scheduled, open, closed, archived. Draft → Publish → Scheduled (future opening time) or Open.
  Open → Close → Closed → Open again or Archive. Archived never changes again. Delete is a soft delete, refused while
  the survey is open or scheduled ("close it first").
- A **template** is a survey that is never sent. "Make a survey from it" copies the questions and settings.
  "Make a copy" of a survey also copies who it is for, when both stay in the same program.
- The **question bank** holds the organization's reusable questions by category. A survey keeps its own copy, so
  editing or deleting a bank question never changes a survey. Wording the builder changes on a fresh copy wins
  over the bank's text.
- Example: Brian makes "Mid-program check-in" in Youth Agri Fund from the "Workshop feedback" template, adds the
  bank question "How likely are you to recommend the program?" and rewords it to "...to a friend?".

### 2. Question types
- The 27 types of the existing round question engine (`config('options.question_types')`), read, not copied, minus
  `knockout`, `file_upload` (no virus scanner yet, Q-17) and `signature`. Anonymous surveys also refuse `email` and
  `phone`.
- The browser edits questions with the round editor (`QuestionFieldsEditor`) and shows them with the app's `IInput`,
  so a survey looks like every other form in the app.
- Once anyone has answered, only the wording can change: questions cannot be added, removed or retyped.

### 3. Who it is for
- A program's participants (approved, awarded, in monitoring or completed) or everyone who applied, a cohort, everyone
  with an access role, or people by name (search limited to people connected to the organization).
- The audience is worked out when the survey opens and kept current while it is open: cohort changes apply at once,
  everything else is refreshed every 15 minutes. Someone who joins is asked; someone who leaves, and has not answered
  yet, is no longer asked (their draft goes too).
- Example: "Mid-program check-in" goes to the cohort "Nakuru 2027". Mary joins that cohort on Tuesday; she is asked
  at once.

### 4. When it is sent (triggers)
- When I publish it, Before the program, In the middle of the program, After mentorship: opens at publish, or at the
  opening time set.
- After each training session: when the calendar marks a session completed, its attendees are asked, once per session.
- When the program ends: opens when the program, or the chosen cohort, is marked completed.
- Follow-up: opens 3, 6 or 12 months after a date the staff give, or after the chosen cohort's end date.
- Closing time, days each person has to answer, and reminder days (only to people who have not answered, never twice
  in 24 hours). `surveys:run` runs every 15 minutes (registered by the module's provider).
- Example: a 6-month follow-up anchored on the cohort ending 30 June 2027 opens on 30 December 2027.

### 5. Required or optional, notices and Pending tasks
- Required: in-app notice plus email, and an item in Pending tasks until answered. Optional: in-app notice only.
- Every notice, email and pending item opens My surveys with the survey already open (`?survey=@id`). Links follow the
  person's dashboard: participant, service provider, Business Coach or team member.

### 6. Answering (My surveys)
- On every dashboard: To answer, Due soon (deadline within 7 days), Answered, Missed.
- Language: English or Kiswahili when the survey offers it. "Save and finish later" keeps a draft (up to 200 KB,
  encrypted on the person's row). Required questions and a required consent box are checked when sending.
- One answer per person (per session for session feedback). After the deadline or once closed: Missed, read only.
- Example: Mary saves two answers on Monday, comes back on Wednesday from the reminder email, ticks consent and sends.

### 7. Anonymity
- Identity (`survey_participants`) and answers (`survey_responses`, `survey_answers`) are in separate tables. A
  response has a random id, no timestamps, only the day, and no person id. A draft is linked to the person until
  sent, and is wiped at that moment. Staff see who has answered (for reminders) but never which answers are whose.
- Results show only once 5 or more people answered. A comparison group under 5 is hidden, and while the hidden
  groups together are under 5 the next smallest group is hidden too (so nobody can subtract).
- New anonymous answers are added **5 at a time** (`released`). Up to 4 can be waiting; the page says so. This
  stops anyone comparing results before and after one person answers.
- No single answers, no cohort filter, no names in the export, and export needs 5 answers.
- Example: 9 women, 5 men and 1 non-binary person answer. Compared by gender, "Female" shows; "Male" (5) is hidden
  together with "Other" (1), otherwise "Other" could be worked out from the total. The 16th answer waits for 4 more.

### 8. Results, comparisons and export
- Asked, answered, started, past deadline, answer rate, answers per day, rate per cohort.
- Per question: bars for choices, average and spread for scales, average place for rankings, statistics for numbers,
  dates over time, matrix tables, recent text answers.
- Compare by cohort, program, session, gender, age group, sector, business stage, location, language.
- "By program result" (identified surveys that link answers, only for people who consented; groups under 5 hidden).
- Identified surveys list each person's answers. CSV export (`surveys.export`), audited with the row count.

### 9. Permissions and audit
- `surveys.view`, `create`, `edit`, `publish`, `export`, `delete`. Q-16 system roles: Editor view, create, edit,
  publish, export; Viewer view and export; Business Coach none. Another organization's survey or bank question: 404.
- Audit actions with old/new values: survey_created, survey_updated, survey_published, survey_closed, survey_archived,
  survey_deleted, survey_exported, survey_reminder_sent, survey_response_submitted. Answers are never logged. An
  identified submission names the person; anonymous submissions are never logged one by one: the scheduled run logs
  only the count.

### 10. Frontend
- Team: Surveys → Manage surveys (Surveys, Templates, Question bank tabs) and the survey page (Questions, Who it is
  for, Settings, Results, People asked). Every dashboard: My surveys.
- English and Kiswahili strings (`modules/surveys.json`), audit labels in `app.json`, three Amari sections
  (`program-org/surveys-manager.js`, `program-org/survey-results.js`, `shared/my-surveys.js`).

## Tests

| Where | File | Result |
|---|---|---|
| API | tests/Feature/Surveys/SurveyBuilderTest.php | 15 passed (188 assertions) |
| API | tests/Feature/Surveys/SurveyRespondTest.php | 11 passed (179) |
| API | tests/Feature/Surveys/SurveyResultsTest.php | 6 passed (129) |
| API | tests/Feature/Surveys/SurveyScheduleTest.php | 8 passed (95) |
| API, PHP 8.1 | the four files above | 40 passed (591) |
| API, shared | Access/RouteRegressionTest 4 (1065), Pending/PendingScenariosTest 8 (234), Access/ModulesTest 4 (28), StatusColoursTest 3 (88) | all passed |
| API, full suite | 319 files, one process per file, 4 at a time | 1,742 passed, 5 skipped, 0 failed (18,434 assertions) |
| Frontend | tests/flows/surveys.test.jsx | 8 passed |
| Frontend | tests/flows/surveysRespond.test.jsx | 5 passed |

Frontend checks on the changed files: eslint, i18n (0 findings), locale parity, architecture, design system, URL
state, navigation state, import boundaries, pure, behavior, hard-coded text and currency, links, notification links:
all pass. The full vitest run: 165 of 166 passed; the one failure was a calendar test timing out under load, which
passes alone (6/6).

## Shared files changed

API: `config/app.php` (provider), `config/status.php` (survey, survey_participant), new
`app/Service/Pending/Scenarios/Surveys/SurveysToAnswer.php`, `docs/program-expansion/DECISIONS.md` (D-068 to D-075),
`docs/program-expansion/DISCOVERY.md` (two section 7 proposals), `documentation/frontend/api/v1/programs/README.md`
(one row).

Frontend: `src/routes/paths.js`, `src/routes/r.js`, `src/routes/pages/programOrg.js`, `src/routes/index.jsx`, the
sidebars `program`, `entrepreneur`, `service-provider`, `reviewer-grant`, `reviewer-program`,
`src/i18n/locales/{en,sw}/app.json` (audit labels), `src/i18n/locales/{en,sw}/modules/surveys.json`,
`scripts/notification-link-routes.json` (4 names).

## Gate 3

None. No existing table, route, response or behavior changes.

## Open items

- `npm run amari:index` and `amari:review` for the three new sections are left to the integrator (not run here).
- File upload and signature questions wait for a virus scanner (Q-17); proposed in DISCOVERY.md section 7.
- "After mentorship" is manual or dated until a mentorship-completed event exists (D-075).
- "After each training session" needs a session or the survey's program; it listens to the calendar's
  `SessionCompleted` only when that class exists.
- Route names: aligned at integration. The coach pages of the Library, Groups and Surveys all use
  `dashboard.businessCoach.*` (D-074).

## Needs a decision

- Anonymous answers are shown 5 at a time (up to 4 waiting) to block before/after comparison (D-071). If the
  organization prefers live counts, the safe alternative is to hide the comparison table until the survey closes.
