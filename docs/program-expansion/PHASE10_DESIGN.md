# Phase 10 design: the updated guide (sections 1, 10, 11 and 13)

The updated guide (`tujitume-new-implementation-guide_updated.md`) is about 80% the same as the first one. What is
new or changed, and what this phase builds:

| Guide section | State before this phase | This phase |
|---|---|---|
| 1. Org access management | Built (Phase 1) | **10A**: role status, profile biography and expertise, custom profile fields per role, `configure` and `duplicate` actions |
| 5. Trainers | Built (Phase 5); wording only | nothing |
| 10. Calendar and attendance | Built (Phase 4) | **10A**: the calendar page gets the cohort filter the API already has |
| 11. Funding and Mentorship Setup | Not built (the first guide said "label change only") | **10C**: the rename (done), funding period (start to end), mentorship milestones |
| 12. Audit and governance | Built (Phase 9); unchanged | the org audit also records meetings (10B) |
| 13. Meetings and mentorship milestones | New | **10B** shared Meetings, **10C** mentorship milestones, **10D** online site visits |

Phases 1 to 9 stay as they are. Everything here is additive, and each part is behind a switch that is off by default.

## Decisions (user, 2026-12-23)

- **Who picks mentorship.** "Awardee chooses": the owner can offer both kinds, and the awardee picks funding or
  mentorship when agreeing to the plan. Plans that mix both, run in order (the guide's default), also work.
- **Coach pay.** "Like coach review fees": an optional fee per session on the mentorship milestone. On approval a
  Business Coach payment order is made (fee × sessions attended) and paid the way coach review fees are paid today
  (`reviewer_orders`, Orders and Payments, from the organization wallet). An internal coach can have no fee.
- **Role fields.** "Bio on profile, fields per role": every team member's profile gets Biography and Expertise; each
  role can define extra profile fields (Trainer: "Expertise topics", a list), which the people holding it fill in.
- From the guide: mentorship approval follows approval templates; a funding milestone after a mentorship milestone
  waits for it; sessions and coach can change after activation with the program owner's approval (the coach's
  responsibility moves); an online site visit makes a meeting with what the app can do today, and the officer enters
  the link.

## Switches

| Part | Switch | Off means |
|---|---|---|
| 10A role status, profile, role fields, configure/duplicate | the access engine (`ACCESS_ENGINE_ENABLED`, per organization) | today's team page and route checks |
| 10A calendar cohort filter | `calendar` module | nothing changes |
| 10B Meetings upgrades | new module `meetings` (`MEETINGS_MODULE_ENABLED`) | Meetings work exactly as today (30 minutes, online, no attendance, no chat card) |
| 10C Mentorship milestones | new module `mentorship` (`MENTORSHIP_MODULE_ENABLED`) | Milestone Setup offers funding milestones only, as today |
| 10C funding period (start and end date) | none: a funding milestone gains an optional start date | the start date is empty and nothing changes |
| 10D Online site visits | `meetings` module | site visits work as today |

Personal features of Meetings (duration, place, attendance, chat card) are not tied to one organization: they follow
the platform switch (`Modules::platformOn('meetings')`). Meetings linked to an organization's record follow that
organization's switch (`Modules::on('meetings', $orgId)`), like every other module. The mentorship module needs the
meetings module on to book sessions.

## Permissions (done in the catalog now, so every part builds against the same names)

- New actions `configure` and `duplicate`.
- `programs.configure`, `programs.duplicate`, `rounds.configure`, `funding.configure`, `surveys.duplicate`,
  `roles.duplicate`.
- New module `meetings`: `view`, `create` (book), `edit` (change or cancel). Organization-wide.
- New module `mentorship` (was "not built"): `view`, `create`, `edit`, `delete`, `approve`, `reject`, `export`,
  `assign`. A program module and a team module (like `funding`).
- System roles: Admin and Super Admin get everything as before. Editor: meetings view/create/edit; mentorship
  everything but delete; every new configure/duplicate the old permission gave. Viewer: meetings.view,
  mentorship.view (and export). Business Coach: meetings view/create/edit (their own meetings only, see 10B);
  mentorship view/export for the milestones they coach (scope "assigned").
- The catalog now has 147 permissions (was 130).

Routes move to the new actions only where the same people held the old one, so no system role's answer changes
(RouteRegressionTest stays the proof):

| Route | Before | After |
|---|---|---|
| `POST programs/{program}/duplicate`, `POST programs/programs/{program}/duplicate` | programs.create | programs.duplicate |
| `POST access/roles/{role}/clone` | roles.create | roles.duplicate |
| `POST surveys/{survey}/duplicate` | surveys.create | surveys.duplicate |
| `POST programs/rounds/{round}/configuration-steps`, google-form question import, round activity settings | rounds.edit | rounds.configure |
| program email templates and language (write routes) | programs.edit | programs.configure |
| application planning mode | funding.edit | funding.configure |

10A scans the routes for other configure/duplicate style actions and lists what it moved in its report.

## 10A. Access additions

### Role status

`access_roles.status` (`active`, `inactive`; default `active`). An inactive custom role gives nothing (the engine
skips it, and its version bump clears caches at once), cannot be newly given, and shows "Inactive" in the lists.
People keep their assignment, so switching it back on restores access. System roles are always active. Changes are
audited (old and new) and the holders are told. Route: `PATCH access/roles/{role}/status` (`roles.edit`).

### Member profile: biography and expertise

Every team member's organization profile gets `biography` (text, up to 2,000 characters) and `expertise` (list of
short tags, up to 20). Stored per organization and person in a new `member_profiles` table (organization_id,
user_id, biography, expertise as plain rows in `member_profile_values`, see below). The person edits their own; people
with `team.edit` edit anyone's. Shown in the member drawer and on the Team list as a short line.

### Custom profile fields per role

A role (custom, or a system role through the organization's settings) can define profile fields:
`access_role_profile_fields` (organization_id, access_role_id, key, label, type `text` | `long_text` | `list` |
`select`, options, required, sort). The people holding the role fill them in on their profile; values are rows in
`member_profile_values` (organization_id, user_id, access_role_id nullable for biography/expertise, field_key, value,
sort), one row per list item, so nothing needs JSON queries (D-007). A required field shows as "to complete" but never
blocks access. Removing a field keeps old values hidden (they come back if the key comes back).

### Calendar cohort filter

The calendar page gets a cohort picker (the cohorts the person can see) that sends `cohort_id` to
`GET calendar/sessions`.

## 10B. Meetings (shared, guide section 13)

### Today

`meetings` has one row per invited person (host_id, client_id, names, date, time, timezone, starts_at UTC, title,
description, link NOT NULL, status pending/accepted/declined/cancelled). Rows of one meeting are grouped by
host + title + link + date + time + created_at. Office Hours are in `schedules`. Everything is personal (`@personal`
routes) and 30 minutes is fixed in the app.

### Columns added to `meetings` (additive, reversible)

`group_key` (uuid, filled for old rows from today's grouping), `duration_minutes` (30, 60, 90, 120; default 30),
`place_type` (`online` default, `in_person`), `location_address`, `location_lat`, `location_lng` (link stays NOT
NULL: in person stores ''), `linkable_type` / `linkable_id` (`mentorship_milestone`, `site_visit`, `deal_room`, or
null), `organization_id`, `program_id`, `application_id` (set for linked meetings), `booked_by` (who booked it: a
mentee books in the coach's hours, the coach is still the host), `attendance` (`attended`, `missed`, null),
`attendance_note`, `attendance_marked_at`, `attendance_marked_by`, `cancelled_by`, `cancelled_at`,
`cancel_reason`, `reminders_sent` (bit flags: 24 hours, 1 hour), `sequence` (raised on every change, for calendar
files). `schedules` gains `meeting_link` (the host's default link for sessions booked in their hours).

### The service (the contract 10C and 10D build on)

`App\Modules\Meetings\Services\MeetingService` (bound as a singleton):

```php
/**
 * Books one meeting: one row per invitee, sharing a group_key. Checks the duration (30/60/90/120), the place, the
 * host's clashes with their other live meetings, and, with $data['within_office_hours'] true, that the time is inside
 * the host's Office Hours. Linked meetings get organization/program/application from the linkable.
 * $data: host (User), invitees (list<User>), booked_by (User), date (Y-m-d), time (H:i), timezone, duration_minutes,
 *        title, description?, place_type, link?, location_address?, location_lat?, location_lng?,
 *        linkable_type?, linkable_id?, status? ('pending' default; 'accepted' for linked bookings),
 *        within_office_hours? (bool), notify? (bool, default true)
 * @return \Illuminate\Support\Collection<int, Meeting>
 * @throws MeetingException  code: invalid_duration | outside_office_hours | clash | in_past | not_allowed
 */
public function book(array $data): Collection;

/** Moves or edits every row of the meeting (date, time, timezone, duration, title, description, place, link);
 *  raises sequence, re-checks clashes (and hours when asked), resets reminders, notifies "changed". */
public function change(Meeting $meeting, array $changes, User $by, bool $withinOfficeHours = false): Collection;

/** Cancels every row (or one invitee's row with $onlyRow). Records who and why; notifies "cancelled". A cancel by
 *  the host never counts against the other person. */
public function cancel(Meeting $meeting, User $by, ?string $reason = null, bool $onlyRow = false): Collection;

/** The host marks one person's row Attended or Missed, after the start time; notifies "marked missed". */
public function markAttendance(Meeting $meeting, User $by, string $attendance, ?string $note = null): Meeting;

/** The rows linked to a record (newest first), for "this record lists its meetings". */
public function forLinkable(string $type, int $id): Collection;

/** Free start times of a host between two days for a length, from their Office Hours minus their live meetings. */
public function freeSlots(User $host, string $fromDate, string $toDate, int $minutes, string $timezone): array;

/** Does the host have any Office Hours at all? */
public function hasOfficeHours(User $host): bool;
```

`App\Modules\Meetings\Support\Linkables::register($type, LinkableResolver)` lets a module say, for its record: which
organization/program/application it belongs to, who may view its meetings, a short summary and the app route to open
it. 10C registers `mentorship_milestone`, 10D `site_visit`, 10B itself `deal_room` (a program application's deal room).
Linkable rules (who may book against the record) live in the owning module, which calls `book()`.

The existing controller keeps its routes and answers; it calls the service so old and new paths behave the same.

### Routes (added; old ones unchanged)

`GET meetings/{meeting}` (one meeting with its group, linked record summary and the viewer's actions),
`PATCH meetings/{meeting}` (change), `POST meetings/{meeting}/attendance` (host only), `GET meetings/{meeting}/ics`
(a real calendar file with the right length, place and sequence), `GET meetings/linked/{type}/{id}` (a record's
meetings, for people allowed to see the record), `POST meetings/{meeting}/share` (post the chat card). Booking
(`create_meeting`) also accepts `duration_minutes`, `place_type`, location fields, and `linkable_type`/`linkable_id`
(only `deal_room` here; mentorship and site visits book through their own modules).

### Who may book, change and cancel

- Participants: the host changes and cancels the whole meeting; an invitee accepts, declines, or cancels their own row
  (as today). Only the host marks attendance.
- Team access levels (Gate 3 item): when a meeting is linked to an organization's record, or the request names the
  organization (`organization_id`, which the program organization's dashboard sends), a team member of that
  organization who is not its owner needs `meetings.create` to book and `meetings.edit` to change or cancel (engine on).
  With the engine off, the legacy Viewer level cannot book, change or cancel there. Applicants, coaches and service
  providers outside a team are not affected. The app hides the buttons with `useCan`.

### Attendance, reminders, notices

- After the start time the host marks each person Attended or Missed with a note. A cancelled row has no attendance.
- `meetings:send-reminders` (every 5 minutes) sends the 24-hour and 1-hour reminders once each.
- Notices and emails for booked, reminder, changed, cancelled and marked missed (one email view, new kinds).
- The org audit records meetings set, changed and cancelled for linked meetings (organization_id set).

### Chat card

`messages` gains `type` (`text` default, `meeting`) and `meeting_id`. A card stores the meeting id only (the text is a
short fallback, so ContactMasker never touches a link). The chat shows title, date, time, place and Join; the invitee
accepts or declines from the card (the same respond route). "Schedule meeting" in a chat's header books with that
person (their Office Hours, as the profile booking does) and posts the card; "Share in chat" on a meeting posts it to
the other participant. Only participants of the meeting can share it or read it through a card.

## 10C. Funding and Mentorship Setup (sections 11 and 13)

### Milestone types

`program_milestones` gains: `milestone_type` (`funding` default, `mentorship`), `start_date` (funding period start;
`estimated_completion_date` stays the end, shown as "period"), and for mentorship: `coach_user_id`,
`sessions_required`, `session_minutes` (30/60/90/120), `session_format` (`one_to_one`, `group`), `session_place`
(`online`, `in_person`), `session_address`, `topics` (text), `completion_questions` (JSON list, read only by PHP),
`coach_fee_per_session` (decimal, nullable), `coach_order_id`, `late_notified_at`, `not_chosen_at`.
Amount, purpose, budget items, suppliers, MPRV, mid/final verification and fund release do not apply to a mentorship
milestone: its amount is 0, `fund_release_status` stays `locked`, and every money path skips it.

The existing bug where editing a milestone loses the target date (`updateTemplate` reads only
`estimated_completion_date`) is fixed: both names are accepted.

### Award option

`program_applications` gains `award_option` (`all` default: every milestone runs in order; `choice`: the awardee picks
one kind) and `award_choice` (`funding`, `mentorship`, null). With `choice`, the applicant picks when agreeing to the
plan (also in locked planning mode); the milestones of the other kind are set aside (`not_chosen_at`), kept for the
record and left out of everything. A mentorship-only plan skips the money checks, escrow and allocation; the award
amount is the funding milestones' total (0 for mentorship only).

### Flow

1. The owner adds milestones in order with **Add Funding Milestone** and **Add Mentorship Milestone** (mentorship needs
   the module on). Coach: a coach of the program (an accepted Business Coach of one of its rounds, internal or
   external); never a service provider. Target date: not before the previous milestone's.
2. The applicant agrees to the plan (and picks, with `choice`).
3. When the mentorship milestone is current (the ones before it are finished), the applicant books sessions as
   meetings linked to it, inside the coach's Office Hours (`MeetingService::book`, auto-accepted, the coach is host, the
   length is the session length, the link is the coach's default link, which the coach can change). Booked plus
   attended never exceeds the sessions required. No Office Hours: the applicant sees "Your coach has no free times yet"
   and the coach gets a reminder (once a day at most).
4. The coach marks each session Attended or Missed: "2 of 4 sessions done". A missed session can be booked again.
5. When all sessions are attended, the applicant answers the completion questions
   (`milestone_completion_submissions` gains `answers`, read by PHP only).
6. It is approved or sent back. With the Approvals module on and a template for `mentorship.approve`, it goes through
   the template (`ApprovalGate`); otherwise people with `mentorship.approve` on the program decide (never the person
   who submitted). Approval finishes the milestone, the next one opens, no money moves, and with a coach fee a Business
   Coach payment order is made (`reviewer_orders`, order_type `mentorship`, fee × attended sessions).
7. After the target date an unfinished mentorship milestone shows **Late** (and the owner and applicant are told once).

Sequencing becomes kind-aware: a mentorship milestone is finished when its completion is approved; a funding milestone
after it waits for it (decision 3). `canReleaseInSequence`, `isFinished`, `waitingFor`, `unlockNextWhenFinished` and
`DealRoomProgress` learn the kind.

### Changes after activation

Changing the coach or the number of sessions after the plan is active needs the program owner: with an approval
template for `mentorship.edit` it goes through approval; otherwise only the program's owner (organization owner,
Super Admin, or the program's creator) can do it directly, and others get `owner_approval_required`. A new coach takes
over: attended sessions stay counted, future sessions with the old coach are cancelled by the host side (never counted
against the applicant) and the applicant books again. Audited and notified.

### Coach area, imports, lists

- The Business Coach area gets a **Mentorship** page: the milestones they coach, sessions done/planned, and marking
  attendance. Service providers never open the coach area.
- Program Import: the milestones sheet gets `Type` (Funding/Mentorship), `Coach` (email) and `Number of sessions`
  (`Session length`, `Format` optional).
- Lists, PDF exports and M&E show "sessions done / planned" instead of an amount for mentorship milestones.

## 10D. Online site visits (section 13)

`m_e_site_visits` gains `visit_type` (`in_person` default, `online`), `start_time` (H:i), `timezone`,
`duration_minutes`, `meeting_link`, `meeting_group_key`. Assigning a visit with a time makes a meeting linked to it
(officer = host, applicant invited, accepted): online with the link the officer enters (it can be added later), in
person at the visit location, so it shows in both people's Meetings and calendars. Changing the date or time moves the
meeting; cancelling the visit (new owner routes to reschedule and cancel), or the officer declining, cancels it. The
applicant's email gives the date, time, place or link. The report form is unchanged, but online visits skip the
location/GPS checks.

## Gate 3 items (changes to existing behavior or authorization)

1. Meetings: team members of an organization need `meetings.create`/`meetings.edit` (legacy Viewer: no) to book,
   change or cancel meetings linked to the organization or booked from its dashboard. Only with the meetings module on.
2. Routes move from programs.create/edit, rounds.edit, funding.edit, surveys.create and roles.create to the new
   configure/duplicate actions. System roles answer the same; a custom role made before keeps working only if it is
   given the new action (none exist yet: nothing is deployed).
3. Milestone sequencing and completion learn the mentorship kind; funding milestones behave as before.
4. Site visits get owner reschedule and cancel routes, and online visits skip the GPS check.

## Build split

| Part | Folder | Migrations |
|---|---|---|
| 10A | `app/Modules/Access` (+ frontend access pages, calendar page) | `2026_12_23_900001_…` |
| 10B | `app/Modules/Meetings` (+ ScheduleMeetingController, MessageController) | `2026_12_23_910001_…` |
| 10C | `app/Modules/Mentorship` (+ milestone controllers, import) | `2026_12_23_920001_…` |
| 10D | `app/Modules/Meetings/Linkables/SiteVisit…` + SiteVisitController | `2026_12_23_930001_…` |

API docs: `documentation/frontend/api/v1/programs/{access,meetings,mentorship,site-visits}/`. Reports per part in
`PHASE10_REPORT.md`.
