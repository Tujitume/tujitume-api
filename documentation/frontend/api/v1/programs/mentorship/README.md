# Mentorship milestones (Phase 10C)

A mentorship milestone gives an awardee sessions with a Business Coach instead of money. It sits in the same plan as funding milestones ("Funding and Mentorship Setup"), in order. It has no amount, budget, suppliers or funding checks, and it never moves money.

**Switch:** module `mentorship` (`MENTORSHIP_MODULE_ENABLED`, per organization). Booking sessions also needs the `meetings` module. With the switch off, every route below answers `404`, the milestone template routes refuse `milestone_type: "mentorship"`, and every other answer is the same as before.

All routes need Sanctum. Another organization's record answers `404`.

## 1. Making mentorship milestones (Milestone Setup)

They use the existing template routes ([Milestone templates](../milestones/templates.md)) with `milestone_type: "mentorship"`.

`POST /api/v1/programs/applications/{application}/milestones/templates` (permission `mentorship.create`)

| Field | Required | Type / values |
|---|---|---|
| `milestone_type` | Yes | `mentorship` (`funding` or empty makes a funding milestone, as before; anything else `422`) |
| `title` | Yes | string, max 255 |
| `description` | Yes | string, max 1000 |
| `expected_outcomes` | Yes | string, max 5000 |
| `coach_user_id` | Yes | a Business Coach who accepted one of the program's rounds (internal or external). Service providers are refused. |
| `sessions_required` | Yes | 1 to 50 |
| `session_minutes` | Yes | 30, 60, 90 or 120 |
| `session_format` | Yes | `one_to_one`, `group` |
| `session_place` | Yes | `online`, `in_person` |
| `session_address` | When in person | string, max 500 |
| `topics` | No | string, max 2000 |
| `estimated_completion_date` or `target_completion_date` | No | date; not before the target date of the milestone before it |
| `document` | No | PDF, DOC/DOCX, PPT/PPTX, max 10 MB (multipart) |
| `completion_questions` | No | up to 20 `{question, type: short_answer|long_answer, required}`; each gets an `id` (`q1`, `q2`...) |
| `allowed_edits` | No | hybrid plans only: `title`, `description`, `expected_outcomes`, `document`, `estimated_completion_date` |
| `coach_fee_per_session` | No | number; the coach is paid this for each session attended |
| `sequence_order` | No | integer; next free place when left out |

Funding fields are refused with `422` and `errors.code: "not_for_mentorship"` (and `errors.<field>`): `amount` above 0, `purpose_type`, suppliers, budget, `mprv_required` / `mid_milestone_required` / `final_approval_required`, their notes, `verification_questions`.

`PATCH /api/v1/programs/milestones/templates/{milestone}` edits it (owner: same fields, `mentorship.edit`; applicant: only `allowed_edits` in hybrid plans while the plan is with them). `DELETE` needs `mentorship.delete`.

A mentorship milestone in any milestone answer has `milestone_type: "mentorship"` and the fields above. A funding milestone never shows these fields; its only new field is `start_date`.

### Funding milestones: a period

Funding milestones take `start_date` (date) with the end date `target_completion_date` (create) / `estimated_completion_date` (column). The end date cannot be before the start (`422` on `target_completion_date`). Editing now accepts both `target_completion_date` and `estimated_completion_date` (the edit form's date used to be dropped).

### The plan list

`GET /api/v1/programs/applications/{application}/milestones/templates`: each mentorship milestone also has `mentorship` (see [Progress](#progress)). While mentorship is on or used, `summary` also has:

```json
{
  "award_option": "all",            // or "choice"
  "award_choice": null,             // "funding" | "mentorship" once the awardee chose
  "not_chosen": [ { "id": 7, "title": "Tools", "milestone_type": "funding", "sequence_order": 1, "amount": 5000, "not_chosen_at": "..." } ],
  "mentorship": { "on": true, "booking_on": true, "has_funding": true, "has_mentorship": true }
}
```

The applicant never sees `coach_fee_per_session`, `coach_order_id` or the coach payment.

### Activation

`POST .../milestones/activate` refuses with `422`:

| `errors.code` | When |
|---|---|
| `award_choice_required` | award option is `choice` and the awardee has not chosen |
| `mentorship_off` | the plan has mentorship milestones and the module is off |
| `coach_not_available` | a milestone's coach no longer coaches the program (`errors.milestone_id`) |

A plan of mentorship milestones only has no allocation or budget check (`dealroom_progress.funding_setup` marks `allocation` and `budget` done) and its `awarded_amount` is 0. A mentorship milestone's release stays `locked`. A funding milestone after a mentorship milestone waits until the mentorship milestone is approved (it opens then, as after a finished funding milestone).

## 2. Funding or mentorship: the awardee chooses

`PATCH /api/v1/mentorship/applications/{application}/award-option` (`mentorship.edit`)

```json
{ "award_option": "choice" }   // "all" (every milestone in order, the default) or "choice"
```

Answers `{ award_option, award_choice, not_chosen }`. `409 plan_active` after activation. Going back to `all` clears the choice.

The owner then sends the plan (`POST .../submit-plan`; this works in locked mode too). The applicant is asked to choose.

`POST /api/v1/my/mentorship/applications/{application}/award-choice` (the applicant)

```json
{ "choice": "mentorship" }   // or "funding"
```

Answers `{ award_option, award_choice, funding_setup_status, not_chosen }`. The other kind of milestone is set aside (`not_chosen_at`): kept, but left out of lists, totals, order, payments and reports. In a locked plan the plan goes back to the owner (`awaiting_owner_review`); in a hybrid plan the applicant still sends it back (`submit-plan` refuses with `422 award_choice_required` until they chose). Errors: `422 no_choice` (option is `all`), `422 plan_not_with_you`, `422` on `choice` when the plan has no milestone of that kind. Adding or deleting a milestone clears the choice (they choose again).

## 3. Progress

Every mentorship answer carries `progress` (in the plan list it is the milestone's `mentorship` field):

| Field | Meaning |
|---|---|
| `status` | `{value, label, color}`; `not_chosen`, `planned` (plan not active), `waiting` (an earlier milestone), `in_progress`, `ready_to_submit`, `submitted`, `pending_approval`, `sent_back`, `completed` |
| `sessions_required`, `sessions_attended` | "2 of 4 sessions done" |
| `sessions_booked`, `sessions_upcoming`, `sessions_missed`, `sessions_left_to_book` | booked = live and not marked yet |
| `is_current` | its turn: plan active, earlier milestones finished |
| `is_late` | past its target date and not approved |
| `booking_available`, `can_book`, `can_submit` | what the applicant can do now |
| `coach` | `{id, name, email, type: internal|external}` |
| `coach_has_office_hours` | `false`: show "Your coach has no free times yet" |
| `completion` | latest answers `{id, attempt, decision, submitted_at, decided_at, decision_notes, answers}` (`answers` only for the applicant and the team) |
| `approval` | `{id, status}` while an approval template decides (team only) |
| `coach_payment` | `{order_id, fee_amount, currency, payment_status}` (team only) |

## 4. The applicant

| Method | Route | Purpose |
|---|---|---|
| GET | `/api/v1/my/mentorship/milestones/{milestone}` | `{milestone, progress, sessions, submissions}` (only once the plan is with the applicant) |
| GET | `/api/v1/my/mentorship/milestones/{milestone}/slots?from=Y-m-d&to=Y-m-d&timezone=` | the coach's free times: `{coach, has_office_hours, timezone, range_from, range_to, minutes, slots: [{date, time, starts_at}]}`; default 14 days, at most 62 |
| POST | `/api/v1/my/mentorship/milestones/{milestone}/sessions` | book one session: `{starts_at}` (from a slot) or `{date, time, timezone}`, `note?` |
| POST | `/api/v1/my/mentorship/milestones/{milestone}/completion` | send the answers: `{answers: [{id: "q1", answer: "..."}]}` |

Booking is accepted at once, hosted by the coach, at the coach's Office Hours link (online) or the milestone's address (in person), with the milestone's length. Refusals (`errors.code`): `booking_off` (meetings off), `not_current`, `already_submitted`, `already_complete`, `all_booked` (booked + attended reached the number of sessions; a missed session frees a place), `no_coach`, `no_office_hours` (the coach is reminded at most once a day), and from Meetings: `outside_office_hours`, `clash`, `in_past`. A booked session is a shared meeting (`linkable_type: "mentorship_milestone"`, see `GET /api/v1/meetings/linked/mentorship_milestone/{id}`).

Answers are accepted once `sessions_attended >= sessions_required` (`422 sessions_not_done`); required questions must be answered (`422` on `answers.q1`); short answers up to 500 characters, long answers 5000. `409 already_submitted` while waiting; `409 change_pending` while a change waits for approval. After a send-back the applicant sends again (attempt 2).

## 5. The program team

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/api/v1/mentorship/programs/{program}/coaches` | `mentorship.view` | the coach picker: `{items: [{id, name, email, type}]}` |
| GET | `/api/v1/mentorship/milestones/{milestone}` | `mentorship.view` | `{milestone, progress, sessions, submissions, coach_orders, can_change}` |
| POST | `/api/v1/mentorship/milestones/{milestone}/approve` | `mentorship.approve` | `{note?}`: approve the answers |
| POST | `/api/v1/mentorship/milestones/{milestone}/send-back` | `mentorship.reject` | `{reason}` (required) |
| POST | `/api/v1/mentorship/milestones/{milestone}/change` | `mentorship.edit` | after activation: `{coach_user_id?, sessions_required?, reason?}` |
| POST | `/api/v1/mentorship/milestones/{milestone}/coach-payment` | `mentorship.approve` | pay the coach's unpaid or failed order again |

**Approve.** When an approval template covers `mentorship.approve` for the program, the answer is `202 {status: "pending_approval", approval_request_id}` and the milestone is approved after the last approver (a rejection sends the answers back with the approver's comment). Otherwise it is approved at once (`200 {status: "approved"}`). Nobody approves their own answers. `422 nothing_to_decide` when no answers wait. Approval finishes the milestone (`completion_approved`), opens the next one and, with a coach fee, makes a Business Coach payment order.

**Coach payment.** With `coach_fee_per_session`, each coach who led attended sessions gets an order in Orders & Payments: `order_type: "mentorship"`, `fee_amount` = fee × their attended sessions, work already approved, paid from the program wallet like coach review fees (started at once; if it cannot be paid, for example no payout wallet, it waits as `unpaid` and `coach-payment` tries again). No fee: no order.

**Change after activation.** Only the program owner (creator, organization owner or Super Admin) changes it directly; others get `403 owner_approval_required`. With an approval template for `mentorship.edit`, anyone holding `mentorship.edit` asks and it is changed after the last approval (`202`). Sessions cannot go below the sessions attended. A new coach takes over: attended sessions stay counted, the old coach's future sessions are cancelled (by the host side, so they never count against the applicant), and the applicant books again. `422 use_edit` before activation, `422 not_changeable` once answers are sent or approved, `422 no_change`.

The old routes `PATCH /api/v1/programs/completions/{id}/approve|reject` refuse a mentorship milestone (`422 use_mentorship_routes`).

## 6. The coach

| Method | Route | Purpose |
|---|---|---|
| GET | `/api/v1/my/mentorship/coaching?status=current|completed|all` | the mentorship milestones they lead (active plans): `{items: [card]}` |
| GET | `/api/v1/my/mentorship/coaching/{milestone}` | one card with `sessions` (each with `can_mark`) |
| POST | `/api/v1/my/mentorship/coaching/{milestone}/sessions/{meeting}/attendance` | `{attendance: attended|missed, note?}` on a session they hosted, after it started |

A card: `id, title, description, expected_outcomes, topics, sequence_order, session_minutes, session_format, session_place, session_address, estimated_completion_date, coach_fee_per_session, is_my_milestone, program {id, title}, application_id, business_name, applicant_name, progress`. A coach who handed a milestone over still opens it to mark the sessions they led. The answers are never shown to the coach. Service providers get `403`. Attendance cannot change once answers are sent (`422 attendance_locked`).

## 7. Notices and the daily run

In-app and email: milestone open (applicant, coach), all sessions done (applicant), answers sent (team with `mentorship.approve`), approved / sent back, coach or sessions changed (applicant, old and new coach), choose your award (applicant), choice made (team), coach without Office Hours (once a day), late (applicant and team, once), coach payment sent. `php artisan mentorship:daily` (scheduled 07:15) sends the late notices and the Office Hours reminders.

## 8. Program Import

A milestone row with `type: "mentorship"` takes `coach` (email of a Business Coach of the program's rounds), `sessions` (1-50), `session_minutes` (30/60/90/120, default 60), `format` (`one_to_one` default, `group`), `progress: "completed"` for a finished one; no amount or supplier. Refused when the module is off.

## 9. Audit

`mentorship_award_option_changed`, `mentorship_award_chosen`, `mentorship_completion_submitted`, `mentorship_completion_approved`, `mentorship_completion_sent_back`, `mentorship_changed`, `mentorship_coach_order_created` (old and new values; never the answers). Bookings and attendance are written by Meetings (`meeting_set`, `meeting_attendance_marked`). Milestone rows are written by the usual row log.
