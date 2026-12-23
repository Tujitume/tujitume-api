# Phase 10 report: the updated guide (sections 1, 10, 11 and 13)

The updated guide is about 80% the same as the first one. Phases 1 to 9 already covered sections 1 to 10 and 12.
This phase builds what was new or changed. The plan is in [PHASE10_DESIGN.md](PHASE10_DESIGN.md); each part has its
own report with more detail and an example:

| Part | Guide | Report | Switch (off by default) |
|---|---|---|---|
| 10A Access additions + calendar cohort filter | 1, 10 | [PHASE10A_REPORT.md](PHASE10A_REPORT.md) | access engine; `calendar` |
| 10B Shared meetings + chat card | 13 | [PHASE10B_REPORT.md](PHASE10B_REPORT.md) | `meetings` (`MEETINGS_MODULE_ENABLED`) |
| 10C Funding and Mentorship Setup | 11, 13 | [PHASE10C_REPORT.md](PHASE10C_REPORT.md) | `mentorship` (`MENTORSHIP_MODULE_ENABLED`) |
| 10D Site visits in person or online | 13 | [PHASE10D_REPORT.md](PHASE10D_REPORT.md) | `meetings` |

With every switch off, the app behaves and answers exactly as before (each part's tests check this).

## The whole thing in one example

Amina runs the Youth Agri Fund.

1. **Team (10A).** She gives her trainers' role a profile field "Topics"; each trainer fills in a biography,
   expertise tags and topics. At the end of the season she switches the role off: it gives nothing until she switches
   it back on.
2. **Milestones (10C).** For awardee Kioko she adds a funding milestone "Buy tools" (KES 50,000, 1 Feb to 30 Apr) and
   a mentorship milestone "Bookkeeping coaching" (coach Peter, 4 sessions of 60 minutes, online, KES 1,500 a session,
   one completion question), and sets **The awardee chooses**.
3. **Choice.** Kioko picks **Mentorship** when agreeing to the plan. "Buy tools" is set aside; no money is involved.
4. **Sessions (10B + 10C).** Kioko books 4 sessions inside Peter's Office Hours. Each is a meeting linked to the
   milestone, with Join, Add to calendar and Cancel in both people's Meetings. Peter marks them Attended (one Missed,
   which Kioko books again): "4 of 4 sessions done".
5. **Completion.** Kioko answers the question; the program manager approves (through an approval template if one
   covers `mentorship.approve`). The next milestone opens, and Peter gets a coach payment order of KES 6,000 in Orders
   and Payments.
6. **Chat (10B).** In Messages, Amina presses **Schedule meeting** with Kioko; a meeting card appears in the chat and
   Kioko accepts it from the card.
7. **Site visit (10D).** Amina assigns Kioko's month-3 visit as **Online** at 10:00. A meeting links the officer and
   Kioko; the officer adds the call link; Amina moves the visit to another day and the meeting moves with it. The
   officer's report skips the GPS check.

## What changed for people

- **Roles** can be active or inactive. **Profiles** have a biography, expertise and the role's own fields.
- **Configure** and **Duplicate** are their own permissions (11 routes moved; system roles answer exactly as before).
- **Calendar** can be filtered by cohort.
- **Meetings** have a length (30/60/90/120 minutes), a place (online link or in-person address/pin), a link to a
  mentorship milestone, site visit or deal room, per-person attendance, reminders (24 hours and 1 hour), change and
  cancel notices and emails, a real calendar file, and a chat card.
- **Funding and Mentorship Setup** has Add Funding Milestone and Add Mentorship Milestone; funding milestones have a
  period (start and end date); the awardee can choose a kind; mentorship runs on coach sessions instead of money;
  the coach has a Mentorship page; imports, lists, exports and M&E show sessions done/planned.
- **Site visits** are in person or online, with a time and a linked meeting that moves and cancels with the visit.

## Permissions

New actions `configure` and `duplicate`; new modules `meetings` (view, create = book, edit = change or cancel) and
`mentorship` (view, create, edit, delete, approve, reject, export, assign). 147 permissions (was 130). System roles get
them where they held the old ones (Editor: all but delete; Viewer: view; Business Coach: their own meetings and the
mentorship milestones they coach).

## Database (20 new migrations in all phases; 5 in this phase)

| Migration | What it adds |
|---|---|
| `2026_12_23_900001_add_role_status_and_member_profiles` | `access_roles.status`; `member_profiles`, `access_role_profile_fields`, `member_profile_values` |
| `2026_12_23_910001_add_phase10_meeting_columns` | meetings: group_key (old rows filled), length, place, link to a record, attendance, cancel details, reminders, sequence; `schedules.meeting_link`; `messages.type`, `messages.meeting_id` |
| `2026_12_23_920001_add_mentorship_milestone_columns` | mentorship columns and `start_date` on `program_milestones`; `award_option` / `award_choice` on `program_applications`; `answers` on `milestone_completion_submissions` |
| `2026_12_23_920002_add_mentorship_to_reviewer_order_types` | adds `mentorship` to `reviewer_orders.order_type` (MySQL `MODIFY ... ENUM`; rolling back refuses while mentorship orders exist) |
| `2026_12_23_930001_add_visit_type_to_site_visits` | `visit_type`, `start_time`, `timezone`, `duration_minutes`, `meeting_link`, `meeting_group_key`, cancel details on `m_e_site_visits` |

All are additive and reversible. They migrate, roll back and migrate again on SQLite, and compile for MySQL with no
name over 64 characters and no default on a TEXT/JSON column.

## Gate 3 items (changes to existing behavior or authorization, all only with their switch on)

1. **Meetings team levels (10B):** a team member who books for the organization, or changes or cancels its meeting,
   needs `meetings.create` / `meetings.edit` (engine on) or, with the engine off for the organization, is not a Viewer.
   Invitees, applicants and outside people are never limited.
2. **Route moves (10A):** 11 routes now check configure/duplicate. System roles answer the same; a custom role needs
   the new action. Someone with `roles.create` but not `roles.duplicate` no longer sees Clone.
3. **Inactive roles (10A):** refused in assignment, delegation and handover; a role a Super Admin holds is switched
   only by the owner or a Super Admin. With the engine on, a member is told when someone else edits their profile.
4. **Milestones (10C):** sequencing and completion know the mentorship kind; a funding milestone after a mentorship
   milestone waits for it; set-aside milestones are left out everywhere (a model scope plus the raw list queries);
   changes to the coach or sessions after activation need the program owner (creator, organization owner or Super
   Admin) or an approval template.
5. **Site visits (10D):** new owner routes to reschedule and cancel (`monitoring.assign`), officer route to set the
   link; reschedule and cancel stay allowed after the officer accepts, until the report is in; cancel sets the
   officer's order to rejected; online reports drop the GPS point; deleting a checkpoint or an officer declining
   cancels the meeting.
6. **Coach orders (10C):** `reviewer_orders.order_type` gains `mentorship`; approval with a fee creates the order.

## Fixed along the way (existing bugs)

- Editing a milestone lost its target date (`updateTemplate` read only `estimated_completion_date`): both names work.
- Messages page used `Textarea` without importing it.

## Open questions for you (each built the safest way; nothing blocks)

1. Should an **Admin** also change a mentorship coach or sessions after activation directly? (Today: program creator,
   organization owner or Super Admin; others go through approval.)
2. Should the funding milestone's **start date** show for every organization, or only where mentorship is on? (Today:
   the API always accepts it; the form shows it while mentorship is on.)
3. An **in-person site visit** with no location, or one the business is not told about, gets no meeting. OK?
4. Should a **pending** meeting invitation block the invitee's time? (Today only accepted ones do.)
5. Set-up screens without a configure permission (calendar requirements, governance settings, wallet set-up): add
   their own `configure` later?
6. Found, not changed (existing): the team branch of the old meetings list checks user type 2 (organizations are 4),
   so it never runs; M&E checkpoints ignore `meeting_required`/`meeting_id` on update; `POST /messages` without text
   answers 500 instead of 422.

## Fixed at integration (by the lead, after the four parts)

- Mentorship pending tasks opened the MPRV tab; they now open Funding and Mentorship Setup (test added).
- Set-aside milestones (the kind the awardee did not choose) still counted in the owner's deal room list filters and in
  pending tasks (raw queries skip the model scope); now left out (test added).
- Editing a role's permissions now pushes the refresh to people holding it through a delegation too.
- The mentorship screens called the API directly; they now go through a store (`src/store/mentorship`), as the
  architecture check requires. The profile tag remove control uses the app's Button (design-system check).
- A code comment in the meetings contract was read as a notification link by the link check; reworded.
- Amari's generated index (`generated/qa/program-org.js` and `shared.js`) was rebuilt after the last section edits.

## Verification

| Check | Result |
|---|---|
| API suite (every file, one process each) | 334 files: 1,850 passed, 5 skipped, 0 failed (20,030 assertions); the 5 files without a Tests line print none by design |
| Flow suite (`phpunit.flow.xml`) | exit 0: 879 pass, 0 fail, 86 known, 0 blocked, 14 not applicable (same as before this phase) |
| PHP 8.1 (the server's version) | 34 files (all new and touched access, delegation, governance, calendar, surveys, meetings, mentorship, site visit and pending tests): 283 passed, 0 failed |
| Migrations | all 20 new migrations migrate, roll back and migrate again on SQLite |
| MySQL | the migrations compile for MySQL with no problems (403 statements); the order-type change was checked by hand |
| Frontend deploy checks on a clean copy | all 16 steps pass (lint, foundation, i18n, translations, currency, links, notification links, URL state, navigation, pure, behavior, imports, Amari knowledge, Amari tests, Amari answers, build:deploy); `dist/index.html` and `dist/sw.js` are not empty |
| Frontend flow tests (vitest) | 28 files: 221 passed, 0 failed (exit 0) |
| Amari | index, guides, coverage (no gaps, every section under 6,144 bytes), review receipts recorded for every changed section |
| The word "grant" | not in any new code, route, test, document or UI string (existing names kept) |
