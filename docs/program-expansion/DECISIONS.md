# Program Module Expansion — Decisions Log

Status values:
- `assumed`: a small, low-risk, reversible default I took. Say so if you disagree and I will change it.
- `approved`: confirmed by the requester (filled in after Gate 1).
- `open`: waiting for an answer in [QUESTIONS.md](QUESTIONS.md).

## Assumed during discovery (2026-12-22)

| ID | Status | Decision |
|---|---|---|
| D-001 | assumed | Working notes for this expansion live in `docs/program-expansion/` (DISCOVERY, QUESTIONS, DECISIONS, one report per phase), like `docs/commercial/` and `docs/qa/`. |
| D-002 | assumed | API reference docs go in the **existing** folder `documentation/frontend/api/v1/programs/` (one sub-folder per module), not a new `Programs/` folder. The brief says `Programs/`. On Windows both names are the same folder; on the Linux server and in CI they would be two folders and split the docs. |
| D-003 | assumed | New PHP code stays PHP 8.1 compatible, because the production server runs PHP 8.1 without bcmath (CI uses 8.2, local machines 8.5). So: no readonly classes, no DNF types, no standalone `true`/`false`/`null` types, no constants in traits, no `bc*` functions. |
| D-004 | assumed | The word "grant" is not used in any new code, route, doc, test or UI string. Old occurrences (the `G R A N T   R O U N D S` comment in `routes/api/v1/programs.php`, `routes/api.php.backup`) are not new code and are left alone. |
| D-005 | assumed | Section 11 (mentorship) is not built. "Funding Setup" becomes "Funding and Mentorship Setup" in visible text only (i18n values in English and Swahili, docs, Amari knowledge). Routes, i18n keys, tables and API fields keep their names. |
| D-006 | assumed | `documentation/` is a separate git repository with uncommitted edits made before this work (README.md, programs/*.md). I only add new files there and never edit those files unless a phase needs it, and then I say so in the phase report. |
| D-007 | assumed | Tests follow the existing suite: Pest on SQLite in memory, `Tests\Feature\Programs\ProgramTestCase` as the fixture. New SQL must run on both SQLite (tests) and MySQL 8 (server): no MySQL-only JSON functions in queries; scope lists are stored in plain rows, not queried inside JSON. |
| D-008 | assumed | Nothing is committed, pushed or migrated on a server by me. Each phase ends with the exact commands for you to run. |
| D-009 | assumed | Every phase ends with the whole API suite (every test file, run as in D-010), the flow suite (`-c phpunit.flow.xml`) and every frontend deploy check from `tujitume-frontend/.github/workflows/deploy.yml`, run on a clean copy, before I call it ready. |
| D-010 | assumed | Baseline before any change: the full API suite was run once on the untouched code, so later failures can be told apart from old ones. On this Windows machine it cannot run in one process: `php artisan test` ignores `-d memory_limit` and stops at 128 MB, and jobs call `set_time_limit(120)`, which Windows counts in wall-clock time for the whole run. So every test file runs in its own process (`php -d memory_limit=-1 vendor/bin/pest <file>`), the same files as `phpunit.xml`. **Result (2026-12-22): 275 files, 1,328 passed, 5 skipped, 0 failed, 12,750 assertions.** 5 files have all their tests commented out (3 KYC files, `ProgramRouteCoverageTest`, `PublicProgramShareMessageTest`). Flow suite (`-c phpunit.flow.xml`): 111 tests, 0 failed; its report shows 879 steps passed, 0 failed, 86 marked as known. |
| D-011 | assumed | Permissions are named `module.action` (for example `funding.pay`) and given with a scope: organization, programs, cohorts, assigned or own. The catalog is in [PERMISSION_MATRIX.md](PERMISSION_MATRIX.md): 24 modules (the document's 14, mentorship among them but not built, plus 10 new), 15 actions (the guide's 10 plus score, pay, deposit, transfer, withdraw), 130 permissions. |
| D-012 | assumed | The organization wallet is its own module (`wallet`), apart from program `funding`. Today only the owner and Super Admins move organization money, while Editors work on program funding; one module could not copy both rules. |
| D-013 | assumed | Phase 1 copies today's route check and role-name checks exactly into locked system roles. The per-record checks ("program creator only", "the assigned person", "the applicant") stay in the controllers unchanged until each flow moves to the approval engine (Q-08). |
| D-014 | assumed | Exports follow view for the system roles, as they do today (any list a role can see, it can export). Custom roles can split them. |
| D-015 | assumed | The route-to-permission map in [ROUTE_PERMISSIONS.md](ROUTE_PERMISSIONS.md) was generated from the live route list and the real `OrganizationPermission::abilityFor`. Its "record check" column was then cross-checked against every controller method by two more scripts; the 51 rows where they disagreed were read by hand and corrected (mostly "same organization" checks that let Business Coaches in, finding S-25). In Phase 1 the map becomes code, with a test that fails when a staff route has no permission. |

## Gate 1 answers (2026-12-22)

| ID | Status | Decision |
|---|---|---|
| D-016 | approved | All 24 questions in [QUESTIONS.md](QUESTIONS.md) are answered with the recommended defaults, except the notes in D-017 and D-018. Work starts with the security batch (Q-22), then Phase 1. |
| D-017 | approved | Q-03: trainers are internal or external. Internal trainers are team members with the Trainer role. External trainers work like service providers: their own account, and they can offer services. No new user type (Q-05): an external trainer uses the existing service provider account type. Both kinds get their access only through roles in the access engine, so each trainer can be given exactly the modules, actions and scope their role needs (for example `calendar.edit` on their own sessions, `library.create`, `surveys.view`). |
| D-018 | approved | Q-20: every existing name containing "grant" that a flow depends on (i18n namespace, route names, layout, Amari role id) stays. New code uses the `program` names. |


## Security batch (2026-12-22)

| ID | Status | Decision |
|---|---|---|
| D-019 | assumed | S-25: "on the team" means the organization's owner, or a member whose membership has not ended (not revoked or declined), the same people the route check (`OrganizationPermission`) lets through. Pending invitees count, but they cannot sign in before accepting (their account has no password until then), so in practice it is "active members". External Business Coaches are linked to the organization without a membership, so they are not on the team: they keep only what their rounds give them. Internal coaches are members, so their limits come with Phase 1 (Q-14, L6). |
| D-020 | assumed | S-08: changing an event (`event-update`, `PATCH/PUT events/{event}`, activate, deactivate) is for the person who created it, the same rule as deleting it and as the "My events" list. A missing event answers 404. While there: the event form's validation mistakes now answer 422 with the fields to fix; a catch-all used to turn them into a 500 "Something went wrong". |
| D-021 | assumed | S-02: a "platform admin" is someone signed in to the admin panel (`admin` guard) or an app account of user type 7, the rule `MiscController` already used for the error log. It now lives in one helper, `App\Service\Account\PlatformAdmin`. |
| D-022 | assumed | The PHP 8.1 check uses XAMPP's PHP 8.1.25 with only the server's extensions (no mbstring; bcmath functions disabled, as bcmath is built into that PHP), on every test file of the changed areas. |

## Phase 1 (2026-12-22)

| ID | Status | Decision |
|---|---|---|
| D-023 | assumed | Admin (Q-09) is only ever an extra role, never a base role in `organization_user_roles`. The old route check reads a role named `admin` as Super Admin, so storing it there would make Admins Super Admins whenever the engine is off. |
| D-024 | assumed | Ownership transfer (Q-13) moves what is keyed by the owner's account and belongs to the organization: `organizations.owner_user_id`, the plan (`business_subscriptions.investor_id`), the organization verification (`kyc_verifications` of type `organization`), the organization's settings (theme, logo, colours, currency, time zone, date and time format, languages, custom, subscription status, copied in `user_settings`), the programs the owner created (with their applications' `program_owner_id` and pending service proposals), and a sales lead's missing `organization_id`. Personal money and personal verification stay. The receiver must have no plan and no organization verification of their own (support moves those), and trial organizations cannot transfer. The old owner becomes an active Super Admin. |
| D-025 | assumed | For Business Coaches the engine is switched by the program's organization (`ProgramAccess::engineFor`), not by the coach's account: external coaches (type 6) have no organization of their own, and Q-14 (b) must hold for them too. |
| D-026 | assumed | "Last login" is read from the audit log's `signed_in` entries (written at every sign-in since the security work), so no new column. |
| D-027 | assumed | Organization structure is one table, `organization_units`, with a `kind` (`department`, `division`, `office`), instead of `organization_departments`. The guide lists departments, divisions or teams, and offices or locations. A member profile has one unit of each kind. |
| D-028 | assumed | `POST lipr-disbursement-status-bulk` is mapped `@other`: it has no role check today and the controller allows only the program's creator, so a permission at the route would refuse people who pass today. |
| D-029 | assumed | Offboarding (Q-12) sends the person's unscored open reviews back to "waiting for a Business Coach", with the same steps as taking an application back from a coach. Scored reviews stay, as history. |
| D-030 | assumed | A refusal from the engine answers the common error envelope with `errors.code` (the reason) and any field messages under `errors.<field>`, where a validation error puts them, so the app shows both the same way. |
| D-031 | assumed | Giving access back (activate a deactivated member, or re-invite them) follows the rules for giving their roles: an Admin cannot bring back a Super Admin, and nobody brings back permissions they do not hold. It clears the profile's offboarded mark; the offboarding reason is kept in the audit entry. |
| D-032 | assumed | The browser's copy of a person's access (`access` on `users/me`, and `access/me`) gains `programs`: for permissions given for some programs only, which programs. The app needs it to show a button on those programs only. |
| D-033 | assumed | Q-15 L7 is kept as it is: every member may poll a subscription payment and ask for full access during a trial (those routes map to `billing.view`, which every system role holds). |
| D-034 | assumed | In the access tests the owner also has an active Super Admin membership, as every real owner has (`RegisterService`, `OrganizationController`). The older program tests' fixture does not have one; that does not change anything there. |
| D-035 | assumed | From Phase 1 on, the full API suite runs 4 test files at a time, each worker with its own `TEST_TOKEN` so faked disks never collide. Checked against the one-at-a-time run on the same code: the same 276 files, 1,350 passed, 5 skipped, 12,872 assertions, in 12 minutes instead of about 40. |

## Phases 2 to 9: how they are built (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-036 | approved | The user asked for maximum speed with full quality (2026-12-23): phases 2 to 9 are approved up front, so there is no wait between phases. Each phase still gets its design note and its report, and changes to existing behavior (Gate 3) are still listed in its report. The modules are built at the same time by separate engineers, each in its own folders, following [MODULE_CONVENTIONS.md](MODULE_CONVENTIONS.md). |
| D-037 | assumed | One switch for every new module: a server flag per module (`config/program_modules.php`), the access engine on for the organization, and a per-organization switch in `organization_features` (the same table as the engine's own switch, Admin › Access engine). The `program.module` middleware answers 404 while a module is off and refuses any of its routes missing from the route permission map (fail closed). Modules add their route permissions (`RouteMap::extend`) and audit actions (`AccessAudit::register`) from their own folders, so no module edits another's files. |
| D-038 | assumed | The cohort tables and models (`cohorts`, `cohort_members`, `CohortDirectory`, the `CohortMembershipChanged` event) were written first, before the other modules, because the calendar, trainers, library, groups, surveys and delegation all target cohorts. |

## Shared: secure files (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-039 | assumed | Secure files use the app's private disk (`s3`, the same as application files; `SECURE_FILES_DISK` to change it), objects written private: `secure-files/quarantine/{organization}/{uuid}` until the scan passes, then `secure-files/clean/{organization}/{module}/{uuid}`. Paths hold only ids, never the person's file name. On a local machine without a bucket the `s3` disk is `public/local-s3`, as for every other upload there. |
| D-040 | assumed | `FILE_SCANNER=fake` (EICAR = infected, anything else clean) works only in tests and on local machines; anywhere else it counts as `none`, so a wrong `.env` can never let unscanned files through. |
| D-041 | assumed | The scanner's own limit caps every module's size limit: clamd refuses streams over its `StreamMaxLength` (25 MB by default, `CLAMD_MAX_BYTES`), so such a file is refused at upload (`file_too_large`) instead of being taken and then failing. Bigger videos need a higher `StreamMaxLength` (SECURE_FILES.md). |
| D-042 | assumed | Inline PDFs get no `Content-Security-Policy: sandbox`: browsers refuse to show a PDF in a sandboxed document. Their bytes are checked to be a PDF, and `nosniff` is sent. Every other response (inline images, video, audio, and all downloads) carries the sandbox policy. |
| D-043 | assumed | A failed scan keeps the quarantined copy (never served) so `secure-files:rescan --failed` can check it again after clamd is back; an infected copy is deleted at once. A file uploaded while no scanner is set up cannot exist (uploads are refused), and a file whose scan job was lost stays `pending_scan` until the rescan, which the module schedules itself every 15 minutes (no change to `app/Console/Kernel.php`). |
| D-044 | assumed | Error codes beyond the three asked for: `file_invalid` (422, the upload did not arrive completely), `file_not_saved` (503, storage unreachable), `not_found` (404, a deleted file or missing bytes). Signed links last at most 120 minutes; the `inline` flag is part of the signature. |
| D-045 | assumed | Office files: when finfo calls a .docx/.xlsx/.pptx/.odt/.ods/.odp a plain zip, it passes only if the container really is that office format; an OOXML file holding macros (`vbaProject.bin`) is refused, and macro-enabled extensions (`docm`, `xlsm`...) are blocked. SVG passes only without scripts, event handlers, `javascript:` links, embedded documents or entities. |
| D-046 | assumed | `file_infected` audit entries name the uploader as the actor (so the trail shows who sent it), with the signature name and the module; never any of the file's content. |

## Phase 3: Cohort Management (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-047 | assumed | Who can join a cohort: an application of the cohort's program that is selected (`approved`) or in the deal room (`awarded`, `in_monitoring`, `completed`). An application is a current member of at most one cohort of its program; Move changes it. |
| D-048 | assumed | `archived` is final: every current member leaves (reason "Cohort archived") and only delete is left. `completed` keeps its members as history and can be reopened. Staff keep their role on an archived cohort (to read it); deleting a cohort takes the roles given for it. |
| D-049 | assumed | Cohort staff are custom roles given with scope `cohorts` (system roles stay organization-wide). The cohort page needs `cohorts.assign`, which Editors hold (Q-16); every engine safeguard applies, so an Editor gives only permissions they hold for that cohort. |
| D-050 | assumed | A cohort-scoped role reaches the cohort, its member rows, the members' applications and their records, and the cohort's program for `*.view` only. Program-wide lists (`programIds`, `teamProgramIds`, `onTeamOf`) do not gain the program. The deal room workspace opens through `ProgramAccess::canViewApplication`, checked with the current route's permission on the member's application. |
| D-051 | assumed | While Cohort Management is off for an organization, cohort-scoped assignments stay stored but reach nothing (`can`, `holds`, `scopeOf`, the browser copy), and new ones cannot be given. |
| D-052 | assumed | The rename "Program Dealroom" → "Cohort Management" (Swahili "Usimamizi wa Makundi") is for the organization's tool. The participant's own "Programs Deal Room" (entrepreneur dashboard) is their workspace and keeps its name. |
| D-053 | assumed | A removal reason is kept for the organization (member row, audit log) and never shown to the participant. Notices are in English, as the API's other notices. |

## Phase 5: Trainers and facilitators (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-054 | decided (integrator, Q-16) | A trainer record never gives access (D-017). Staff pages use the catalog module `providers`; Viewers and Editors keep read access (list, profiles) through `providers.view`, and only `providers.edit` (Super Admin, Admin, custom roles) sees contracts. SystemRoles are unchanged (`providers.view` still serves the existing provider routes), but a person whose only role is the Business Coach system role (not the owner) gets 403 on every trainers staff route: list, profiles, work, performance and exports (`TrainerStaff`, middleware `TrainerStaffOnly`). A coach who also holds another role is judged by that role; the sidebar item is hidden for internal Business Coaches. Ratings comments are anonymous and shown only from 3 ratings up. |
| D-055 | accepted (integrator) | An external trainer is invited by email (staff only, rate limited). An existing service provider account gets an in-app notice and an email; an email without an account asks the person to create a service provider account with it. Acceptance (emailed token, 14 days, stored hashed; or from the trainer page when the signed-in account has the invited email) adds them to the existing provider list (`organization_providers`). An email of another account type is refused (`not_a_provider`), so staff learn that such an account exists. |
| D-056 | assumed | Assignments, deliverables and contracts wait until an invited trainer accepts (`not_active`). Removing a trainer soft deletes the record and ends its assignments; the provider link and the account stay. Adding the same person again restores the record with its history. |
| D-057 | assumed | The participant's rating is checked against the Calendar module: the trainer must be the session's facilitator (`SessionDirectory::forFacilitator`) and the participant must have attended (`attendanceOf`: present or late; excused people are not counted). Reading one session for the rating form uses the Calendar's `CalendarSession` model read only, as `SessionDirectory` has no single-session lookup. |
| D-058 | assumed | Performance counts a session as delivered when the Calendar marks it completed, or when it has ended and was not cancelled. Draft sessions are not shown to trainers. A deliverable is on time when it was submitted by the end of its due date. |
| D-059 | assumed | A contract's currency defaults to the program's, else the organization owner's currency setting, else `app.currency`. Amounts are in the audit log (old and new) and never in error logs or notices. |

## Phase 7: Group messaging and file sharing (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-060 | assumed | Participants cannot create groups. Every group belongs to the organization, so staff with `messaging.create` create them; channels are made by the system. The to-do note "people can create a group" is met for staff, coaches and trainers through staff (a proposal for participant-made groups is in PHASE7_REPORT.md). |
| D-061 | assumed | Staff read a group's messages only as its members. `messaging.view` shows names, settings and members. A staff member with `messaging.edit` who must moderate adds themselves (audited, visible to members): no silent reading of participants' conversations. |
| D-062 | assumed | Owners are staff; moderators are staff, coaches or trainers; participants are members only. Staff owners and moderators manage their own group's members without `messaging.edit` (route mapped `@team`, checked in the controller). |
| D-063 | assumed | A program channel holds the current members of the program's cohorts (participants come through cohorts, not through applications). A program's end, for retention, is the last end date of its cohorts; a cohort without an end date keeps the program running; a group without a program counts from each message's posting. |
| D-064 | assumed | Removing a message is a soft delete: the text is hidden at once ("message removed") and wiped 30 days later (moderation window); deleted groups are purged after 30 days; uploads never sent are deleted after a day. |
| D-065 | decided | Group messages hide phone numbers and email addresses with the same rule as one-to-one messages (one shared helper, `ContactMasker`), plus bad words, so participants cannot collect each other's contacts. Only staff-only groups (everyone in them is the organization's team) keep them; opening a staff-only group to others masks its history first (the audit keeps only the count). |
| D-066 | assumed | Live events carry ids only (no text); the app reads messages through the API, which checks membership. A removed member's open socket can still receive ids until it reconnects, never content. |
| D-067 | assumed | Mentions notify even when a group is muted (and email when email notifications are on); muting silences announcement and reply notices. Ordinary messages give no notice (unread counts and live events instead), so a busy group does not flood people. |
| D-067a | decided | A group is never left without an owner. When its last owner loses access (offboarded, deactivated), the longest-serving staff moderator becomes owner, else the organization's owner (added as a member). Audited as `group_role_changed` (reason `owner_left`) and notified; the nightly channel sync repairs any group missed. Removing or demoting the last owner by hand is still refused. |

## Phase 8: Program surveys (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-068 | assumed | Surveys reuse the round question engine's 27 types from `config('options.question_types')` but refuse `knockout` (a pass/fail screen, not a survey answer), `file_upload` (uploads stay off until a scanner is wired in, Q-17) and `signature`. Email and phone questions are refused on anonymous surveys, because they identify the person. |
| D-069 | assumed | A program target reaches the program's participants: applicants whose application is approved, awarded, in monitoring or completed. A second audience, "applicants", reaches everyone who applied. Cohort targets come from the cohort directory; role targets reach the organization's holders of that access role; individuals must be connected to the organization (team, applicant, cohort member, round reviewer or linked provider). |
| D-070 | assumed | Anonymous surveys keep identity and answers in separate tables. The response row has a random id, no timestamps, only the submit date, and no person or application id. The participant row only says "completed" (no date), so nobody can match the two by time. The audit has no per-response row; the scheduler logs only counts, with no actor. |
| D-071 | assumed | Anonymous results show only when 5 or more people answered, and any group under 5 is hidden. While the hidden groups together still hold fewer than 5 responses, the smallest shown group is hidden too, so no one can work out a hidden group by subtracting the others from the total. New anonymous responses join the results and exports 5 at a time, so comparing results before and after one person answers shows nothing about that person; up to 4 of the newest responses wait (shown as `waiting`). Anonymous exports have no names, dates or groups and need 5 rows; rows are shuffled. |
| D-072 | assumed | An unsent draft (save and resume) is stored encrypted on the participant row, so it is linked to the person until they submit, even on an anonymous survey. On submit the draft is wiped and the answers move to the unlinked response. The respondent page says this. |
| D-073 | assumed | The staff participants list shows who has completed an anonymous survey (needed for reminders and response rates) but never which answers are theirs. |
| D-074 | assumed | Coaches answer surveys in the coach dashboard the app already has, `dashboard.businessCoach.surveys` (`/dashboard/:org/business-coach/surveys`; internal coaches too). At integration all coach pages (Library, Groups, Surveys) were aligned on `dashboard.businessCoach.*`, so no new route name contains the banned word. The scheduler (`surveys:run`, every 15 minutes, one server) is registered by the module's provider, so `app/Console/Kernel.php` is unchanged. |
| D-075 | assumed | The mentorship trigger is manual or dated (no mentorship-completed event exists yet). Follow-ups open 3, 6 or 12 months after the anchor: a date staff pick, or else the anchor cohort's end date. |

## Phase 6: Program Library (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-076 | assumed | The `participants` audience reaches accepted participants: an application approved, awarded, in monitoring or completed (the same rule as D-069). Applicants still under review are reached only by name (`user`). A program target of null means every program of the organization. |
| D-077 | assumed | The `trainers` audience is organization-wide: the Trainers module's active trainers (`TrainerDirectory`), or the organization's linked service providers while that module's tables are missing. `TrainerDirectory` has no per-program list, so trainers of one program are reached through a cohort, a role or by name. |
| D-078 | assumed | A selected individual must be known to the organization: staff, an applicant with a submitted application, a Business Coach invited to one of its rounds, a linked provider or trainer, or a cohort member. Anyone else is refused (`unknown_person`), so the picker never becomes a way to look up platform accounts. |
| D-079 | assumed | A view is counted when a person opens an item's page or shows its file; a download is counted and audited (`library_downloaded`). Staff previews are not counted in the analytics; staff downloads are audited. Acknowledging needs a view first (`not_opened`). A new version can ask everyone to acknowledge again (`ask_again`, stored as `ack_from_version`). |
| D-080 | assumed | While an item waits for approval, edits, new versions, new audiences and archiving wait (`pending_approval`). Taking access away (removing an audience, revoking a person) is always allowed; it voids the open approval, because the approver saw another audience, and the item returns to draft. An item marked as waiting whose request is no longer open goes back to draft by itself. |
| D-081 | decided | A change to a published (or scheduled) item's material content waits for approval while an approval template covers `library.publish` for it (`ApprovalGate::requires(org, 'library.publish', programId)`): a new file or link version (also a restored one), a new title or FAQ text, new audiences, and a revoked person given back their access. The change is saved as pending (`library_changes`, the version as `pending_approval`) and submitted through ApprovalGate with the change as the subject; the live content keeps being served to the audience until it is approved. Approved: it goes live (the version becomes current). Rejected or returned: the live content stays and the change (and its version) is marked `rejected` or `returned`; the maker is told and makes a new change. The maker can withdraw it; a file that fails its scan cancels it. One change waits per item at a time (`change_pending`). Taking access away never waits (D-080). Other fields (description, dates, flags, folder) save at once. With no template, changes go live at once as before. Both steps are audited (`library_change_submitted`, `library_change_decided`). Integrator's decision, 2026-12-23. |
| D-082 | assumed | Categories and organization-level folders are changed only with the permission across the organization; program folders follow the program scope. Folders go 6 levels deep, and only an empty folder can be deleted (`folder_not_empty`). |
| D-083 | assumed | A team member whose membership ended is refused by the access gate before the library is asked (403), the same as every other route; their sign-ins are cut at the same moment (A5). |
| D-083a | decided | Views count once per person and item every 5 minutes (`view_window_minutes`): opening the page and showing its file, or a refresh, is one view. Downloads always count. Giving a revoked person their access back widens the audience, so it waits while the item is pending approval, and is audited as `library_shared`. Library notices for type-4 users (team members, internal Business Coaches included) open the organization dashboard's My library; the business-coach area is only for external coaches. |

## Phase 2: Approval templates (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-084 | assumed | A checkpoint step can approve or return, never reject (`checkpoint_no_reject`). A signature is the approver's typed full name matching their account name (case and spaces ignored), stored with the time and IP. |
| D-085 | assumed | A condition whose field the request does not carry counts as met, so the step applies (fail closed). A step is skipped only when a rule it names is clearly false. |
| D-086 | assumed | Who decides a step: its role holders and named people who are active team members (the owner, or an `active` membership; pending invitees excluded) and hold the module's view on the record. When a step has nobody: its escalation target, then the organization owner. Submit is refused (`no_approvers`) if a step is still empty. |
| D-087 | assumed | Rejecting: rule `one` → the first decision decides; `all` → one reject rejects; `quorum` → rejected once N approvals can no longer be reached. A return by any approver sends the request back at once. Approvers are checked again when they decide, and an approver who lost the role or access loses the seat. |
| D-088 | assumed | A submitter holding a bypass role is approved at once and the action runs (audited `approval_bypassed`). No self-approval is on by default (`prevent_self_approval`): the submitter cannot decide, not even as someone's delegate. |
| D-089 | assumed | Templates cannot cover the approvals, roles, team, delegation or audit modules (a template could lock the organization out of fixing itself). |
| D-090 | assumed | Switching the module off freezes open requests: the funding release works as before, nothing is voided, and requests carry on where they were when it is switched back on. |
| D-091 | assumed | A material change voids an approval: the subject's snapshot (for funding: milestone, amount, route, supplier and a hash of the payee's payment details, never the details) is compared at each decision and before the action runs. |
| D-092 | assumed | The funding release needs approval only on the wallet path. The card paths (Stripe) charge a single-use token at once and cannot wait, so while a template covers the release they answer `409 approval_required`. After the last approval the release runs once, as the submitter, with every check run again; a failure keeps the approvals (`action_status: failed`) and the submitter retries. |
| D-093 | assumed | Reminders are sent at most 3 times per step (every `reminder_hours`); overdue is told once; escalation happens once per step and adds the target as an approver (audited). The sweep runs every 15 minutes. |

## Phase 9: Delegation and handover, audit governance

| ID | Status | Decision |
|---|---|---|
| D-094 | assumed | Temporary delegation works through a "role source" on the access engine (`AccessEngine::addRoleSource`): the delegated roles are added at computation time while the delegation is effective, and no `access_role_assignments` row is written (its unique org/user/role index would break when the recipient already holds the role). Only the delegator's direct assignments count, so delegations never chain. |
| D-095 | assumed | A Super Admin role is never delegated or handed over; an Admin cannot delegate to a Super Admin; the owner cannot receive a delegation. |
| D-096 | assumed | A temporary delegation lasts at most 365 days (`delegation_module.max_days`); a person has at most 20 open delegations. An unanswered request ends by itself at its end date (temporary) or after 14 days (permanent). |
| D-097 | assumed | Audit retention is 1 to 10 years (default 7, Q-06); a shorter retention needs `confirm: true`. The purge runs daily, once per organization per day, and records every run. |
| D-098 | assumed | Audit entries are protected against change and deletion only while the governance module is on for their organization (an existing test and caller edit a row while it is off). Mass query-builder updates and deletes are not blocked. |
| D-099 | assumed | The audit `session_id` is `token:<id>` for an API token, or `web:` plus 16 characters of the session id's SHA-256; never the raw session id. The device is read from the stored user agent, not stored again. |

## Phase 4: Round activities, calendar and attendance (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-100 | assumed | A guest invitee (no account) gets a personal check-in link (`g<attendee id>.<HMAC>`), sent only in their own email. It shows the session's title, time and venue and checks in that one guest during the check-in window; nothing else. The session QR (`s<session id>.<HMAC>` with a rotatable nonce) needs a signed-in invitee. Tokens are never logged or audited. |
| D-101 | assumed | QR self check-in follows the session's `checkin_method` (`qr` or `both`); staff and the facilitator can mark attendance by hand whatever the method, from the moment the check-in window opens (60 minutes before the start), including after completion to correct a mark. |
| D-102 | assumed | Capacity is a hard limit on invited people (`over_capacity`, 422). A cohort member who joins later and does not fit is not added; the session's creator is told. |
| D-103 | assumed | On a scheduled session, any time change through `PATCH` is refused (`use_reschedule`), so attendees always get the update email with a new `.ics` sequence. A completed session takes only materials and completion notes. |
| D-104 | assumed | Library items and surveys are read through `LibraryLookup` / `SurveyLookup`; the shipped `TableLookup` reads their tables read-only while the module is on for the organization, and refuses (`not_available`) otherwise. The other modules can bind their own lookup. |
| D-105 | assumed | Session emails are queued; with a sync queue they are sent after the response (`dispatchAfterResponse`), except in tests, where they are sent at once (terminating callbacks run again on every test request). |
| D-106 | assumed | The check-in QR is drawn in the browser by an in-app encoder (byte mode, ECC M, versions 1 to 40), checked against a reference encoder; no external QR service sees the token. |
| D-107 | assumed | The session editor adds materials as links only; library items and feedback surveys can be attached through the API (and checked by the lookups) once those modules are on, and the editor will offer pickers later. |
| D-108 | decided | G3-4.2 (Q-16): `SystemRoles` is not changed (the Business Coach's `calendar.view` and `calendar.export` serve today's events routes). On the calendar's staff routes, a person whose only role with a calendar permission is Business Coach (not the owner) is treated like an invitee (`Calendar\Support\CoachLimit`): the published sessions they lead or are invited to, the register only of sessions they lead, no report, export, completion or facilitator list (403). Any other role holding a `calendar.*` permission keeps full staff access. |

## Phase 10: the updated guide (sections 1, 10, 11 and 13) (2026-12-23)

| ID | Status | Decision |
|---|---|---|
| D-109 | decided | Mentorship: "Awardee chooses". The owner can offer funding and mentorship milestones; with the award option "choice" the awardee picks one kind when agreeing to the plan, and the other kind is set aside (kept, left out of everything). Plans that mix both run in order (the guide's default). |
| D-110 | decided | Coach pay for mentorship is like coach review fees: an optional fee per session; on approval a `reviewer_orders` entry (order_type `mentorship`, fee × attended sessions) is paid through today's Orders and Payments from the organization wallet. No fee, no order (internal coaches). |
| D-111 | decided | Every team member's profile has Biography and Expertise; each role can define extra profile fields that its holders fill in. Values are plain rows (`member_profile_values`), never JSON queries. |
| D-112 | assumed | New actions `configure` and `duplicate`; routes move to them only where the same system roles held the old permission, so no system role's answer changes. New modules `meetings` (view, create = book, edit = change or cancel) and `mentorship` (view, create, edit, delete, approve, reject, export, assign; a program and team module). 147 permissions. |
| D-113 | assumed | New switches `meetings` and `mentorship` (off). Meetings' personal features follow the platform switch; meetings linked to an organization's record follow that organization's switch. Online site visits are part of `meetings`; mentorship needs `meetings` to book sessions. |
| D-114 | assumed | There is no meeting-link generator today: an online meeting's link is entered by the host (a coach's default link comes from their Office Hours; a site visit's from the officer, possibly later). |
| D-115 | assumed | Phase 10C: a mentorship milestone is changed directly after activation only by the program owner: the program's creator, the organization owner or Super Admin (`MentorshipModule::isProgramOwner`); an Admin is not. Others need an approval template for `mentorship.edit` (`403 owner_approval_required` without one). |
| D-116 | assumed | Phase 10C: a funding milestone's `start_date` is accepted by the API whatever the switch (it is a funding-period field, null unless set, and a funding milestone's answer carries it); the form shows the start date only while the mentorship module is on, so the screens stay as today with the switch off. |
| D-117 | assumed | Phase 10C: set-aside milestones (`not_chosen_at`) are left out by a global scope on `ProgramMilestone`; adding or deleting a milestone clears the awardee's choice so they choose again. A mentorship-only plan has `awarded_amount` 0, no allocation or budget check and no escrow. |
| D-118 | assumed | Phase 10C: a session counts when its host coach marks it attended; only the host marks it, only after it starts, and not once answers are sent. The awardee's answers are never shown to the coach. Session format "group" is information only (each awardee books their own sessions). |
| D-119 | assumed | Phase 10C: the late notice is sent once per milestone (`late_notified_at`); the "no Office Hours" reminder at most once a day per coach (cache). Imported mentorship coaches must be on one of the program's rounds and not have declined (pending counts). |
