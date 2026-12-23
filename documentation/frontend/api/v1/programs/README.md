# Programs API v1

**Base URL:** `/api/v1/programs`

Unless a route explicitly permits public access, authenticate with Sanctum. Program owners must be authorized for the program; applicants may only submit and view their own applications.

## Endpoint index

| Area | Reference |
|---|---|
| Program creation and score settings | [Programs](programs.md) |
| Round questions and match-score configuration | [Custom fields / round questions](custom-fields.md) |
| Application payload, preview, and responses | [Applications](applications.md) |
| Scoring matrix, rules, and lifecycle | [Match-score engine](match-score-engine.md) |
| Frontend migration checklist | [Migration notes](migration-notes.md) |
| Full create/apply/score walkthrough | [How program application match score works](how-program-application-matchScore-works.md) |
| Round setup and review | [Rounds](rounds/rounds.md), [Questions and answers](rounds/questions-answers.md) |
| Wallet and payments | [Wallet](wallet.md), [Payments](../payments/README.md) |
| Roles, permissions, team structure, offboarding, ownership transfer | [Access](access/README.md) |
| Approval templates, approval requests and decisions, funding release approval | [Approvals](approvals/README.md) |
| Uploads, virus scan statuses, signed file links (Library, Group messaging) | [Secure files](files/README.md) |
| Cohort Management: cohorts, participants, cohort staff, a participant's cohorts | [Cohorts](cohorts/README.md) |
| Round activities and calendar: activity types, sessions, conflicts, invitations (.ics), reminders, QR and guest check-in, attendance, reports, completion | [Calendar](calendar/README.md) |
| Trainers and facilitators: internal and external trainers, assignments, availability, materials, deliverables, contracts, ratings, the trainer's own side | [Trainers](trainers/README.md) |
| Program Library: documents, videos, links, FAQs; folders, versions, audiences, required reading, acknowledgements, analytics, every dashboard's Library page | [Library](library/README.md) |
| Group messaging: private groups, program and cohort channels, threads, mentions, pins, read receipts, files, retention | [Groups](groups/README.md) |
| Program surveys: templates, question bank, triggers and follow-ups, audiences, anonymity, reminders, results, comparisons, export, My surveys | [Surveys](surveys/README.md) |
| Delegation and handover: temporary delegation, permanent transfer, accept, reclaim | [Delegation](delegation/README.md) |
| Audit and governance: acting for, sessions, audit report and export, retention, coverage | [Governance](governance/README.md) |
| Mentorship milestones: coach sessions instead of money, the awardee's choice, booking, completion answers, coach payment | [Mentorship](mentorship/README.md) |
| Shared meetings: length, place, deal room link, change, attendance, calendar file, chat card, reminders, team levels | [Meetings](meetings/README.md) |
| Site visits in person or online: visit type, time, the visit's meeting, reschedule, cancel, the officer's meeting link | [Site visits in person or online](site-visits/README.md) |

## Match-score architecture

The score is configured on the program with `use_match_score` and `match_score_limit`, but individual scored questions belong to Round 1 in `round_custom_questions`. There is no program-level custom-field scoring endpoint or `custom_fields` create payload. Round 2 and later use reviewer rubric scores only.

Applicant-facing question resources omit `match_points` and `match_answers`; program-owner question-management responses include them. See the [match-score engine](match-score-engine.md) for all scoring and visibility rules.

## User types

| ID | Role | Program permissions |
|---:|---|---|
| 1 | business_owner | Apply, submit evidence, edit permitted plans |
| 2 | investor | No program-owner operations |
| 3 | service_provider | No program-owner operations |
| 4 | organization | Own and operate programs |
| 5 | admin | Administrative access where configured |
| 6 | external_reviewer | Score assigned rounds and site visits |
