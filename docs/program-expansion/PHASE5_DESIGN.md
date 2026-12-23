# Phase 5 design: trainers and facilitators

Module key `trainers` (switch `TRAINERS_MODULE_ENABLED`, then per organization). Staff permissions come from the
catalog module `providers` (`providers.view/create/edit/delete/export/invite/assign`). Code in `app/Modules/Trainers`,
routes in `routes/api/trainers.php`, migrations `2026_12_23_4000xx`. Answers used: Q-03 (b), Q-05, Q-16, Q-17, D-017.

## 1. What a trainer is

A trainer is a **record of the organization about a person**, never a source of access (D-017).

| Kind | Who | How they are added | Their access |
|---|---|---|---|
| `internal` | A team member (or the owner) | Staff pick a member | Only their roles in the access engine (for example a custom "Trainer" role with `calendar.edit`, `library.create`). The trainer record adds nothing. |
| `external` | A service provider account (user type 3, no new type, Q-05) | Staff pick a provider already linked to the organization, or invite by email | The audience routes `my/trainer...` only: their own profile, assignments, sessions, deliverables and contracts. On acceptance they are linked in `organization_providers` (the existing provider list), so they keep offering services. |

An invitation by email: if the email has a service provider account it gets an in-app notice and an email; otherwise
an email asks them to create a service provider account with that address. They accept with the emailed link (a
token, stored hashed, 14 days) or from their trainer page when the signed-in account has the invited email. An email
of another account type is refused (`not_a_provider`).

## 2. Tables (all new, additive, reversible)

| Table | Holds |
|---|---|
| `trainers` | organization, kind, user (null while invited), invite email + name, headline, biography, time zone, status (`invited`, `active`, `inactive`, `declined`), invitation token hash and expiry, created_by. Soft deleted (removed). Unique per organization and person. |
| `trainer_topics` | One row per expertise area or topic (`type`: `expertise`, `topic`), so lists filter in SQL (D-007). |
| `trainer_assignments` | Trainer × program (× cohort, optional), role (`lead`, `co_facilitator`, `guest`), dates, note, who assigned. |
| `trainer_availability_slots` | Weekly slots: weekday 1-7 (Monday 1), start and end `HH:MM`, in the trainer's time zone. |
| `trainer_availability_exceptions` | Dates: unavailable all day, or available only between two times, with a reason. |
| `trainer_materials` | Link, Library reference (`library_item` id) or secure file; optional program and cohort. |
| `trainer_deliverables` | Title, description, due date, status (`pending`, `submitted`, `accepted`, `returned`), submission link/note/file, review comment, reviewer, reminder mark. |
| `trainer_contracts` | Title, fee amount + currency (the program's, else the organization's, else `app.currency`), basis (`per_session`, `per_day`, `fixed`), period, status (`draft`, `active`, `completed`, `cancelled`), document (link or secure file). |
| `trainer_ratings` | Session id (Calendar), trainer, participant, 1-5, optional comment. Unique per participant, session and trainer. |

## 3. Routes and permissions

Staff, `api/v1/trainers` (`program.module:trainers`, `access.gate`; writes `throttle:trainers-changes`):

| Route | Permission |
|---|---|
| `GET trainers`, `GET trainers/{t}`, `.../sessions`, `.../materials`, `.../materials/{m}/download`, `.../deliverables`, `.../deliverables/{d}/download`, `.../ratings`, `.../performance` | `providers.view` |
| `GET trainers/export` | `providers.export` |
| `GET trainers/candidates`, `POST trainers` | `providers.create` |
| `POST trainers/invite`, `POST trainers/{t}/resend-invite` | `providers.invite` |
| `PATCH trainers/{t}`, `PUT trainers/{t}/availability`, `POST/DELETE .../materials`, `POST/PATCH .../deliverables`, `POST .../deliverables/{d}/review` | `providers.edit` |
| `GET/POST/PATCH .../contracts`, `GET .../contracts/{c}/download` | `providers.edit` (contracts are visible only with it) |
| `DELETE trainers/{t}`, `DELETE .../deliverables/{d}`, `DELETE .../contracts/{c}` | `providers.delete` |
| `POST/DELETE .../assignments` | `providers.assign` |

Each controller checks the permission again on the record (`AccessEngine::can`), lists filter with `scopeOf`
(organization, or `own`: trainers the person added). Another organization's trainer: 404.

Audience, `api/v1/my/trainer...` (`program.module:trainers,audience`; the controller shows only records whose
organization has the module on, and only the person's own):

| Route | Map |
|---|---|
| `GET my/trainer`, `POST my/trainer/invitations/accept`, `POST my/trainer/invitations/{t}/decline`, `GET/PATCH my/trainer/{t}`, `PUT my/trainer/{t}/availability`, `GET my/trainer/{t}/contracts`, `.../contracts/{c}/download`, `.../materials/{m}/download` | `@personal` |
| `GET my/trainer/{t}/deliverables`, `POST .../deliverables/{d}/submit`, `GET .../deliverables/{d}/download` | `@assignee` |
| `GET my/trainer-ratings?session_id=`, `POST my/trainer-ratings` (participants) | `@personal` |

## 4. Rules and safeguards

- Tenant: every query is limited to the organization; another organization's trainer, assignment, material,
  deliverable or contract answers 404.
- Internal trainers must be active team members (or the owner); external ones a service provider account.
- One trainer record per person per organization; removing a trainer soft deletes it and its assignments end; adding
  the person again restores it. Removing never touches their account or the provider link.
- Assignments: the program must be the organization's; the cohort the program's; no duplicate.
- Deliverables: only the trainer submits; staff accept or return (a comment is required to return). No
  self-approval: a staff member who is the trainer cannot accept or return their own deliverable.
- Contracts: visible and changed only with `providers.edit`; the trainer sees their own non-draft contracts.
  Amounts are audited, never written to error logs. Currency: three letters, default as above (no hard-coded KES).
- Ratings: only participants who attended the session (Calendar attendance), for a trainer who facilitated it, once
  per session and trainer (a second post updates it). Staff see the count always; the average and the comments
  only from 3 ratings up, and comments never with names.
- Files: through `App\Modules\SecureFiles` (typed from bytes, virus scanned, authorized download). While it is
  missing or no scanner is configured (Q-17), uploads answer 422 `uploads_off`; links still work.
- Writes are rate limited (30 a minute per person).

## 5. Reads from other modules (all optional: missing classes give empty answers)

- Calendar: `App\Modules\Calendar\Support\SessionDirectory::forFacilitator($userId, $orgId)` (session schedule) and
  `::attendanceOf($sessionId)` (attendance records), through `Support\TrainerSessions` (one adapter, replaceable in
  tests).
- Cohorts: `CohortDirectory::find($orgId, $cohortId)` for assignments and materials.
- Library: a material may reference `{ type: 'library_item', id }`; checked against `library_items` when that table
  exists.
- Exposed: `App\Modules\Trainers\Support\TrainerDirectory::isTrainer($userId, $orgId)` and `::trainersOf($orgId)`
  (Calendar uses it to pick facilitators).

## 6. Audit actions

`trainer_added`, `trainer_invited`, `trainer_invite_accepted`, `trainer_invite_declined`, `trainer_updated`,
`trainer_removed`, `trainer_assigned`, `trainer_unassigned`, `trainer_availability_updated`, `trainer_material_added`,
`trainer_material_removed`, `trainer_deliverable_created`, `trainer_deliverable_updated`,
`trainer_deliverable_submitted`, `trainer_deliverable_accepted`, `trainer_deliverable_returned`,
`trainer_deliverable_deleted`, `trainer_contract_created`, `trainer_contract_updated`, `trainer_contract_deleted`,
`trainer_rated` (rating value only, never the comment). Subject types: `trainer`, `trainer_assignment`,
`trainer_material`, `trainer_deliverable`, `trainer_contract`, `trainer_rating`.

## 7. Notifications

In-app (and email where marked) to the trainer: invited (email), assigned, deliverable added, deliverable accepted or
returned, contract added or activated (no amount in the text). To staff: a deliverable submitted (its creator). A
daily command `trainers:deliverable-reminders` reminds trainers two days before a due date (once per deliverable).

## 8. What stays the same

Module off (the default): every new route answers 404, nothing else changes. The existing provider list
(`organizations/providers`), service provider accounts, registration and user types are untouched; the module only
adds rows to `organization_providers` when an external trainer accepts.
