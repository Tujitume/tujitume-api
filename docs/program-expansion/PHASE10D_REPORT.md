# Phase 10D report: Site visits in person or online

A site visit can now be **in person** or **online**, has a start time and a length, and gets a real meeting (from
the shared meetings of 10B) between the visit officer and the business. It runs only while the **meetings module**
(`MEETINGS_MODULE_ENABLED`, needs the access engine on) is on for the program's organization. The design is in
[PHASE10_DESIGN.md](PHASE10_DESIGN.md) (10D); the API docs are in
`documentation/frontend/api/v1/programs/site-visits/README.md`.

While the switch is off nothing changes: assign, show, accept, decline, submit and the emails behave as today, the
visit resource has no new keys, the new columns are hidden, and the three new routes answer 404.

## What people get

- **Owner, when assigning**: In person or Online, the start time, the length (30, 60, 90, 120 minutes), the time
  zone, and for online a meeting link (or leave it for the officer).
- **A meeting**, booked when the checkpoint is sent: online always invites the business; in person meets at the
  visit location (only when the business is told about the visit). It shows in both Meetings pages, linked to the
  visit.
- **Owner**: Reschedule and Cancel visit on the Visit meeting card (checkpoint card and Site visit page).
- **Officer**: Set link / Change link for an online visit; an online report skips the location (GPS) check.
- **Business**: the Visit meeting card on the checkpoint (time, Join link or address, Open in Meetings), and the
  planned email with the date, time, time zone, length and the link or the address.

*Example:* Amina (program manager) assigns Kioko's month-3 visit to Otieno as **Online**, 12 January at 10:00
(Africa/Nairobi), 1 hour, and sends the checkpoint. Kioko gets an email with the time and "the officer will add the
link soon"; both see the meeting in Meetings. Otieno opens the visit, presses **Set link** and pastes the call link;
Kioko is told and gets a **Join meeting** button. The farm floods, so Amina presses **Reschedule** and moves it to
14 January; both are told. Otieno joins the call and hands in the report without a GPS point.

## Rules decided

- Nothing reaches the officer or the business before the checkpoint is sent (as today); the meeting is booked at send.
  A clash or a past time at assign (sent checkpoint) refuses the assignment and saves nothing; at send it never stops
  the send.
- An in-person visit the business is not told about (unannounced) gets no meeting. An in-person visit with no
  location or pin gets no meeting either (the meeting would have no place); the assignment still saves.
- **After acceptance**: Reschedule and Cancel stay allowed until the report is handed in; the officer does not accept
  again. Changing the officer stays the assign route (blocked after acceptance, as before).
- **Cancel** ends the officer's order (`rejected`), cancels the meeting and tells the officer (with the reason); the
  business hears through the meeting's own "cancelled" notice (or a site visit notice when there was no meeting). The
  officer can then not accept, decline or propose a fee. The visit can be assigned again.
- The officer declining, giving the visit to another officer, and deleting the checkpoint cancel (or move) the meeting.
- Online submissions drop `gps_lat` / `gps_lng`, so the project location stays. (The API never required GPS; the
  form did.)

## Routes and permissions

| Route | Permission | Who |
|---|---|---|
| `PATCH /api/v1/programs/monitoring/site-visits/{visit}/schedule` | `monitoring.assign` | Program team (Editor) |
| `POST /api/v1/programs/monitoring/site-visits/{visit}/cancel` | `monitoring.assign` | Program team (Editor) |
| `PATCH /api/v1/programs/monitoring/site-visits/{visit}/meeting-link` | `@assignee` | The assigned officer |

Another organization's visit answers 404. Added to `config/access_routes.php`, `tests/Feature/Access/fixtures/route_today.php`,
`OrganizationPermission::PERSONAL_ROUTES` (meeting-link) and `ROUTE_PERMISSIONS.md`.

## Database

`2026_12_23_930001_add_visit_type_to_site_visits` (additive, reversible) on `m_e_site_visits`: `visit_type`
(default `in_person`), `start_time`, `timezone`, `duration_minutes` (default 60), `meeting_link`, `meeting_group_key`
(index `mesv_meeting_group_idx`), and `cancelled_at`, `cancelled_by`, `cancel_reason` (added beyond the brief, so an
owner cancel is told apart from an officer decline).

## Notices, emails, audit

- New events `site_visit.changed` (officer, when a move changes no meeting) and `site_visit.cancelled` (officer;
  business only when there was no meeting). Emails `programs.site_visit_changed`, `programs.site_visit_cancelled`,
  and the planned email's new details block (`programs.partials.site_visit_details`).
- Audit: `site_visit_rescheduled`, `site_visit_cancelled`, `site_visit_link_set` with old and new values; a link is
  kept as its site only (links can carry passcodes).

## Files

- API: `app/Service/Program/SiteVisitMeetings.php`, `SiteVisitNotices.php`,
  `app/Http/Controllers/Program/SiteVisitMeetingController.php`, `app/Modules/Meetings/Linkables/SiteVisitLinkable.php`,
  `app/Providers/SiteVisitMeetingsServiceProvider.php`; changes in `SiteVisitController`, `MEController`
  (send / delete checkpoint), `MESiteVisit`, `MESiteVisitResource`, `ProgramNotificationService`.
- Frontend: `src/components/programs/siteVisits/` (VisitTypeFields, SiteVisitMeetingCard, SiteVisitMeetingModals,
  visitMeeting), wired into the assignment drawer, the owner's checkpoint card and Site visit page, the officer's
  report (`SiteVisitReport.jsx`) and the business's checkpoint (`CheckpointDetailsCard.jsx`); strings in
  `modules/siteVisits.json` (en, sw); route names `dashboard.businessCoach.meetings` and
  `dashboard.businessCoach.siteVisitDetail`; Amari sections `site-visit-meetings.js` (program-org, service-provider,
  entrepreneur).

## Tests

- API: `tests/Feature/Programs/Monitoring/SiteVisitMeetingsTest.php` (17 tests).
- Frontend: `tests/flows/siteVisits.test.jsx` (9 tests).

## Open questions

- If a checkpoint is sent before its visit is assigned, the business can get two "site visit planned" emails (the
  general one at send, the detailed one at assign).
- Unannounced in-person visits get no meeting (read from "should notify applicant: no"). Confirm this is wanted.
- The meeting's linked-record route for a service provider uses the `visitId` parameter (the frontend encodes only
  `id`, and that page takes the raw id, as the existing pending task links do).
