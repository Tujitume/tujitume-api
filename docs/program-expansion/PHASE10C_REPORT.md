# Phase 10C report: Funding and Mentorship Setup

One module behind one switch: **module key `mentorship`** (`MENTORSHIP_MODULE_ENABLED`, needs the access engine on;
booking sessions also needs `meetings`). The code is in `app/Modules/Mentorship`. The design is in
[PHASE10_DESIGN.md](PHASE10_DESIGN.md) (10C), the API docs are in
`documentation/frontend/api/v1/programs/mentorship/README.md`.

While the switch is off nothing changes: the new routes answer 404, the milestone template routes refuse
`milestone_type: "mentorship"`, a funding milestone answers as before (its only new field is `start_date`), the plan
list has no new summary keys, and Milestone Setup offers funding milestones only. The new Program Import columns and
the start date field show only while the module is on.

## What people get

- **Two kinds of milestone in one plan.** "Funding and Mentorship Setup" has **Add Funding Milestone** and **Add
  Mentorship Milestone**. A mentorship milestone gives the awardee sessions with a Business Coach instead of money: a
  coach (a Business Coach who accepted one of the program's rounds, internal or external; never a service provider),
  a number of sessions (1 to 50), a length (30, 60, 90 or 120 minutes), one to one or group, online or in person
  (address), topics, a target date, questions to answer at the end and an optional coach fee per session. It has no
  amount, budget, suppliers, MPRV or fund release, and it never moves money.
- **Funding period.** A funding milestone has a start date and a target date.
- **Funding or mentorship.** With both kinds in the plan the owner can set **"The awardee chooses"**. The awardee picks
  one kind when the plan is with them (also in a locked plan); the other kind is set aside: kept, but left out of
  lists, totals, order, payments and reports. Adding or deleting a milestone asks them to choose again.
- **In order.** Milestones run in order. A funding milestone after a mentorship milestone waits until the mentorship
  milestone is approved.
- **Booking.** When it is the mentorship milestone's turn, the awardee books sessions at the coach's free times (their
  Office Hours, in the awardee's time zone). A booking is a shared meeting (10B) linked to the milestone, accepted at
  once, hosted by the coach, at the coach's default link (online) or the milestone's address. Booked plus attended
  never goes above the number of sessions; a missed session frees a place. If the coach has no Office Hours the
  awardee reads "Your coach has no free times yet" and the coach is reminded (at most once a day).
- **Coach area.** The Business Coach sidebar has **Mentorship**: the milestones they lead, "2 of 4 sessions done", and
  Attended / Missed on each session after it starts. The coach never sees the awardee's answers.
- **Answers and approval.** When every session is attended the awardee sends the answers. The team approves or sends
  them back with a reason. With an approval template for `mentorship.approve` the answers go to the approvers and the
  milestone is approved after the last approval (a rejection sends them back with the approver's comment). Nobody
  approves their own answers.
- **Coach pay.** With a coach fee, approval makes a Business Coach payment order (`reviewer_orders`, order type
  `mentorship`, fee × the sessions that coach led and were attended), paid from the program wallet like coach review
  fees, and listed in Orders & Payments. If it cannot be paid (for example no payout wallet) it waits as unpaid and
  **Pay the coach again** retries. No fee, no order.
- **Changes after activation.** Only the program owner (creator, organization owner or Super Admin) changes the coach
  or the number of sessions directly; others need an approval template for `mentorship.edit`. A new coach takes over:
  attended sessions still count, the old coach's future sessions are cancelled (never counted against the awardee).
- **Late.** After the target date an unfinished mentorship milestone shows **Late**; the awardee and the team are told
  once (`mentorship:daily`, 07:15).
- **Notices and emails**: milestone open, all sessions done, answers sent, approved or sent back, coach or sessions
  changed, choose your award, choice made, coach without Office Hours, late, coach payment sent.
- **Program Import**: the Milestones sheet gets Type, Coach email, Number of sessions, Session length and Session format.
- **Lists**: the plan lists, the awardee's overview and its export show "sessions done / planned" instead of an amount;
  the report and analytics label mentorship orders "Mentorship sessions".

### Worked example

Amina wins training instead of money. The owner of the Youth Agri Fund adds a funding milestone "Buy tools" (KES 50,000)
and a mentorship milestone "Bookkeeping coaching": coach Peter, 4 sessions of 60 minutes, online, KES 1,500 per
session, one question "What did you change in your books?". The owner sets **The awardee chooses** and sends the plan.
Amina opens her Funding plan, clicks **Take the mentorship** and confirms; "Buy tools" is set aside and the plan goes
back to the owner, who activates it (no escrow: nothing to pay). Peter set his Office Hours, so Amina books 4 sessions
at his free times. After each session Peter marks it Attended; one week Amina misses a session, Peter marks it Missed
and she books another. At "4 of 4 sessions done" Amina answers the question and sends it. The program manager reads
the answer and clicks **Approve**. The milestone is approved, Amina is told, and Peter gets an order of KES 6,000 in
Orders & Payments, paid from the program wallet.

## Team levels

The module's permissions (D-112): adding needs `mentorship.create`, editing `mentorship.edit`, deleting
`mentorship.delete`, approving `mentorship.approve`, sending back `mentorship.reject`, the detail and coach picker
`mentorship.view`. Editor has everything but delete; Viewer views. The awardee's and the coach's routes are personal
(`@personal`, `@assignee`): the awardee opens only their own milestones once the plan is with them, the coach only the
milestones they lead or sessions they led. Another organization's milestone answers 404.

## Files

API: `app/Modules/Mentorship/*` (service provider, services, approvals, controllers, linkable, daily command,
route permissions), `routes/api/mentorship.php`, two migrations `2026_12_23_920001_…`, `2026_12_23_920002_…`, the
milestone, application and completion models, `ProgramMilestoneController`, `MilestoneVerificationController`,
`DealRoomProgress`, the M-Pesa, Stripe, disbursement and first-release paths (refuse or skip mentorship), analytics,
reports, `ReviewerPaymentService`, `OwnerOrderList`, `ProgramDeliveryAnalytics`, `ProgramImportRunner`,
`config/status.php`, `config/app.php`, `app/Console/Kernel.php`, `resources/views/mentorship/notice.blade.php`.
Tests: `tests/Feature/Mentorship/*` (26 tests).

Frontend: `src/api/mentorship`, `src/components/programs/mentorship/*`, the Business Coach page
`src/pages/dashboard/shared/coach-mentorship`, the funding setup page, the funding milestone create and edit pages
(start date), the awardee's funding plan and overview, `dealroomProgress.js`, Program Import (schema, template,
checks), routes (`dashboard.businessCoach.mentorship`, `.officeHours`, `.orders`), both Business Coach sidebars,
`modules/mentorship.json` (en, sw), app.json (audit actions, order type), import.json, three Amari sections,
`tests/flows/mentorship.test.jsx`.

## Gate 3

1. With the switch off, add a funding milestone and check the screen and answers are as before.
2. Switch on, add a mentorship milestone with a coach who has Office Hours, set "The awardee chooses", send, choose as
   the awardee, activate, book, mark attended as the coach, send answers, approve; check the coach order.
3. Approval template for `mentorship.approve`: approve goes to the approvers; a rejection sends the answers back.
4. A team member who is not the owner changes the coach after activation: refused without a `mentorship.edit` template.
5. A coach with no Office Hours: the awardee's message and the coach's reminder (once a day).
6. Program Import with a Type Mentorship row.

## Open questions (built the safest reading)

- "Program owner" for direct changes is the program's creator, the organization owner or Super Admin; an Admin is
  not. Say if Admins should change directly.
- The start date field on funding milestones shows only while mentorship is on (the API always accepts it, and a funding
  milestone's answer now carries `start_date`, empty unless set). Say if every organization should see it.
- Imported coaches are accepted when they are on a round and have not declined (pending counts).
- Pending tasks still send the team to the deal room's MPRV tab for mentorship milestones (no task of their own).
- "Group" is information only: each awardee books their own sessions.

These are written down in `DECISIONS.md` as D-115 to D-119.
