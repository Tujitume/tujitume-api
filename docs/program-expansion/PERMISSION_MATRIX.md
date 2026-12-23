# Permission matrix: program module and the new modules

Status: proposal for Gate 1. Nothing here is built yet. Building it changes core authorization code, so it needs Gate 2 and
Gate 3 approval first (see QUESTIONS.md).

The per-route table is in [ROUTE_PERMISSIONS.md](ROUTE_PERMISSIONS.md).

## 1. Summary

- I read every route the program organization uses: **400 routes**, the program module and everything around it (team,
  events, wallet, billing, messages, notifications, KYC).
- **Every route now has a permission or a stated reason it needs none.** 268 are staff routes that need a permission.
  The others are for the person's own account (47), the applicant (16), the person the work is assigned to (17), public
  pages (11), shared lists (5), test tools (6), dead routes (27), and 3 that are not part of the program module.
- The document's matrix lacked **10 modules and 5 actions** that the existing code already needs. They are added below
  and marked "new".
- The four roles in use today become locked **system roles** whose permissions copy today's access exactly. I checked
  this with the real `OrganizationPermission` class against every route. 7 oddities do not copy cleanly; they are
  listed in section 7 for you to decide. The biggest is L5: Business Coaches see far more than their assigned work.
- I found **security problems that already exist** in the program module, one of them critical: an endpoint that releases
  money with no permission check. Another lets every Business Coach, external ones included, open all of the
  organization's applications and funding data. They are listed in section 8. The eight worst were fixed in a separate
  batch after your approval (Q-22, [SECURITY_FIXES.md](SECURITY_FIXES.md)); the rest go in with the phase that touches
  them.

## 2. How access works today

There are two layers. Both have to say yes.

1. **Route check** (`OrganizationPermission`, run by the `program`, `org.role` and `capital` middleware). It reads the
   HTTP method and address and turns them into an ability. The ability decides by role:

   | Ability (how the address is read) | Owner | Super Admin | Editor | Viewer | Business Coach |
   |---|---|---|---|---|---|
   | view (GET) | yes | yes | yes | yes | yes |
   | create, edit (POST, PATCH, PUT) | yes | yes | yes | no | no |
   | review (scoring, AI findings, coach work) | yes | yes | yes | no | yes |
   | delete (DELETE, or an address ending in "delete") | yes | yes | no | no | no |
   | manage team, manage organization | yes | yes | no | no | no |
   | personal (own account, assigned work) | yes | yes | yes | yes | yes |

   People who are not on an organization team skip this layer. A deactivated member is refused on every checked route,
   and their sign-in tokens are deleted when they are deactivated.

2. **Record check** inside each controller. It is written separately in each controller, and the styles differ:
   - "program team" (`ProgramAccess::owns`, 94 places): owner, Super Admin, Editor or Viewer of the program's organization.
     Business Coaches are left out.
   - "same organization" (the `ProgramAccess` helpers such as `authorizeApplication`, on 20 read routes: applications,
     funding data, program wallets, deal room pages, overviews): anyone whose account is linked to the organization,
     whatever their role. Business Coaches pass, and so do external Business Coaches, who are not on the team and so
     also skip the route check (finding S-25). The organization wallet's view check works the same way.
   - "program creator only" (about 30 places): only the person who created the program, whatever their role. For example,
     today a Super Admin **cannot** approve a milestone check or release funds on a program an Editor created.
   - "owner or Super Admin" (`isAdmin`, `canManage`, `canRead`): team, wallet money, audit trail, providers.
   - "the assigned person": the coach, inspector, auditor or provider the work was given to.
   - "the applicant": the participant, on their own application.
   - "organization KYC": only the owner, or a member whose role lists the `kyc` access type. No seeded role lists it, so
     today only the owner can verify the organization; Super Admins cannot.

The `roles.access_types` column (`all`, `create`, `edit`, `view`, `review`) is shown in the app. Apart from the KYC
check above, it is not used to decide access.

## 3. The catalog

A permission is written `module.action`, for example `funding.pay`. A role gives a permission together with a scope.

### 3.1 Actions

| Action | Meaning | In the document? |
|---|---|---|
| view | See the records and open their files | yes |
| create | Add new records | yes |
| edit | Change records | yes |
| delete | Remove records | yes |
| approve | Accept a submitted thing: a selection, a milestone check, a plan, coach work | yes |
| reject | Turn it down or send it back for changes | yes |
| export | Download a list as a file | yes |
| invite | Invite people from outside (members, coaches, providers, participants) | yes |
| assign | Give work or access to someone (coach to a round, inspector to a visit, member to a role) | yes |
| publish | Make something visible to others (program, round, checkpoint, library item, survey) | yes |
| **score** | Score an application as a reviewer | **new** |
| **pay** | Send money out: release funds to participants and suppliers, pay coaches, inspectors and auditors | **new** |
| **deposit** | Put money into a wallet | **new** |
| **transfer** | Move money between the organization wallet and a program wallet | **new** |
| **withdraw** | Take money out of the organization wallet | **new** |
| **configure** | Set up how a program, round or funding plan works: email templates and their language, round set-up steps, question import, the round's activity type, the funding planning mode (Phase 10A) | **new (guide v2)** |
| **duplicate** | Copy a program, a survey or a role (Phase 10A) | **new (guide v2)** |

Why the 5 new actions are needed:

- **score** is not "edit". A Business Coach scores, but must not change the application.
- **pay, deposit, transfer, withdraw** are money actions. With only "edit", anyone who can change a funding plan could
  also move money. Keeping them apart lets a Program Manager prepare a plan while only the Finance Manager pays.

### 3.2 Modules

| Module key | Name in the app | What it covers | In the document? | Built in |
|---|---|---|---|---|
| `programs` | Programs | Program records, cover and video, visibility, email templates, duplicating | yes | exists |
| `rounds` | Rounds and activities | Rounds, round set-up, questions, required documents, activity types (meeting, training, interview...), publishing | **new** | exists, extended in Phase 4 |
| `applications` | Applications | Lists, answers and files, selection (advance, reject, finalize, award), document checks, bookmarks | yes | exists |
| `reviews` | Reviews | Business Coaches on rounds, assigning applications, scoring, AI review, coach work orders | yes | exists |
| `cohorts` | Cohort Management | Awardees, the cohort workspace and its documents, cohort membership | yes | exists as Program Dealroom, extended in Phase 3 |
| `funding` | Funding | Funding plan, agreements, milestone checks, completion reports, releases, program wallets, fees to providers | yes | exists |
| `wallet` | Organization wallet | Balance, deposits, withdrawals, moving money to and from programs | **new** | exists |
| `monitoring` | Monitoring and Evaluation | Checkpoints, submissions, site visits, analytics, closing monitoring | yes | exists |
| `imports` | Bulk upload | Importing programs, applicants, suppliers and coaches from files | **new** | exists |
| `suppliers` | Supplier directory | Suppliers that can be paid for milestone work | **new** | exists |
| `providers` | Service providers and trainers | Linked service providers; trainers and facilitators | **new** | exists, extended in Phase 5 |
| `calendar` | Calendar and attendance | Events, sessions, invitations, attendance, check-in | **new** | events exist; the rest is Phase 4 |
| `library` | Library | Documents, videos, links and other resources shared with chosen people | yes | Phase 6 |
| `messaging` | Group messaging | Program and cohort channels, private groups, attachments, moderation | yes | Phase 7 (one-to-one messages stay personal) |
| `surveys` | Surveys | Survey templates, distribution, responses, reports | yes | Phase 8 |
| `approvals` | Approval templates | Reusable approval steps for any module | **new** | Phase 2 |
| `delegation` | Delegation and handover | Handing work to someone for a time or for good | **new** | Phase 9 |
| `reports` | Reports | Dashboards and analytics | yes | exists |
| `team` | Team | Members, invitations, deactivation, offboarding, departments and job titles | yes | exists, extended in Phase 1 |
| `roles` | Roles and permissions | Custom roles and what they allow | **new** | Phase 1 |
| `audit` | Audit trail | The organization's change history | yes | exists |
| `settings` | Organization settings | Profile, verification, defaults | yes | exists |
| `billing` | Billing and plan | Plan, invoices, AI credits, payments to Tujitume | **new** | exists |
| `meetings` | Meetings | Meetings booked in the organization's work: book (create), change or cancel (edit); length, place, links to records, attendance | **new (guide v2)** | exists as personal meetings, extended in Phase 10B |
| `mentorship` | Mentorship | Mentorship milestones: coach sessions instead of money, completion answers, approval, coach pay | yes | Phase 10C (guide v2 section 13) |

`roles` is kept apart from `team` on purpose. Inviting people and changing what roles allow are different powers, and
the document's safeguards (no self-escalation, Super Admin protection) apply to `roles`.

### 3.3 Scopes

| Scope | The role works on | Example |
|---|---|---|
| organization | Everything in the organization | Finance Manager for the whole organization |
| programs | Only the chosen programs | Program Manager for "Youth Agribusiness 2027" |
| cohorts | Only the chosen cohorts | Cohort Manager for "Cohort A" |
| assigned | Only work given to the person by name | A Business Coach sees the applications assigned to them |
| own | Only records the person created | An Editor who may only change the programs they made |

A member can hold several roles, each with its own scope. Example: Finance Manager for the organization and Program
Manager for one program.

### 3.4 The grid

`x` = the action exists today. `n` = the action comes with the new work. Blank = does not apply.

| Module | view | create | edit | delete | approve | reject | export | invite | assign | publish | score | pay | deposit | transfer | withdraw |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| programs | x | x | x | x | | | x | | | x | | | | | |
| rounds | x | x | x | x | | | | | n | x | | | | | |
| applications | x | | x | | x | x | x | | | | | | | | |
| reviews | x | | x | x | x | x | x | x | x | | x | | | | |
| cohorts | x | n | x | n | | | x | n | n | | | | | | |
| funding | x | | x | x | x | x | x | | x | | | x | x | | |
| wallet | x | | | | | | n | | | | | | x | x | x |
| monitoring | x | x | x | x | x | x | n | | x | x | | | | | |
| imports | x | x | x | x | | | | | | | | | | | |
| suppliers | x | x | x | x | | | x | n | | | | | | | |
| providers | x | x | n | x | | | n | n | n | | | | | | |
| calendar | x | x | x | x | | | x | n | n | x | | | | | |
| library | n | n | n | n | n | n | n | | n | n | | | | | |
| messaging | n | n | n | n | | | n | | | | | | | | |
| surveys | n | n | n | n | | | n | | | n | | | | | |
| approvals | n | n | n | n | | | | | | | | | | | |
| delegation | n | n | n | n | | | | | | | | | | | |
| reports | x | | | | | | n | | | | | | | | |
| team | x | | x | x | | | x | x | x | | | | | | |
| roles | n | n | n | n | | | | | | | | | | | |
| audit | x | | | | | | x | | | | | | | | |
| settings | x | | x | | | | | | | | | | | | |
| billing | x | | x | | x | x | | | | | | x | | | |

That is **130 permissions**: 83 that today's routes or list exports already use, and 47 for the new work.

**Phase 10 (guide v2).** The catalog grew to **147 permissions**: the meetings and mentorship modules, and six new
permissions for the actions `configure` and `duplicate`: `programs.configure`, `programs.duplicate`,
`rounds.configure`, `funding.configure`, `surveys.duplicate` and `roles.duplicate`. Each system role holds them
wherever it held the permission the routes used before (Editors: all but `roles.duplicate`; Super Admins and Admins:
all six), so system roles keep exactly the same access. The routes that moved are listed in
[ROUTE_PERMISSIONS.md](ROUTE_PERMISSIONS.md#phase-10a-configure-and-duplicate).

**Role status (Phase 10A).** A custom role can be switched off (`inactive`). It then gives nothing, through an
assignment or a delegation, and cannot be given, delegated or handed over. System roles are always active.

What some of them do, in plain words:

- `applications.approve`: advance an applicant, finalize a round, award, accept a required document.
- `funding.approve`: approve the funding plan, an agreement, a milestone check or a completion report.
- `funding.pay`: release a milestone payment, mark a payout done or failed, reverse it, pay a coach, inspector or auditor fee.
- `wallet.transfer`: move organization money into a program wallet, or move unused money back.
- `team.assign`: change a member's role, programs or cohorts.
- `cohorts.assign`: put participants and staff into a cohort.

## 4. System roles (exact copies of today)

The fixed roles become locked system roles. Their access was computed from the real route check plus the role-name
and same-organization checks in the controllers. Record checks (creator only, assigned only) stay in the code in Phase 1, so they keep working
exactly as they do now.

The **owner** is not a role. The owner always has everything and cannot be removed.

| Permission | Super Admin | Editor | Viewer | Business Coach |
|---|---|---|---|---|
| programs: view, export | org | org | org | org (list and overview, see L5) |
| programs: create, edit, publish | org | org (see L4) | | |
| programs: delete | org | | | |
| rounds: view | org | org | org (see L1) | org (round list only, see L5) |
| rounds: create, edit, publish | org | org (see L2) | | |
| rounds: delete | org | | | |
| applications: view, export | org | org | org | org (see L5) |
| applications: edit, approve, reject | org | org | | |
| reviews: view, export | org | org | org | assigned |
| reviews: score | org | org | | assigned |
| reviews: edit, assign, approve, reject | org | org | | |
| reviews: invite | org | (see L3) | | |
| reviews: delete | org | | | |
| cohorts: view, export | org | org | org | org (deal room page only, see L5) |
| cohorts: edit | org | org | | |
| funding: view, export | org | org | org | org (most of it, see L5) |
| funding: edit, approve, reject, assign, pay, deposit | org | org | | |
| funding: delete | org | | | |
| wallet: view, export | org | org | org | org (see L5) |
| wallet: deposit, transfer, withdraw | org | | | |
| monitoring: view, export | org | org | org | assigned |
| monitoring: create, edit, approve, reject, assign, publish | org | org | | |
| monitoring: delete | org | | | |
| imports: view | org | org | org | org (see L5) |
| imports: create, edit | org | org | | |
| imports: delete | org | | | |
| suppliers: view, export | org | org | org | org |
| suppliers: create, edit | org | org | | |
| suppliers: delete | org | | | |
| providers: view | org | org | org | org |
| providers: create, delete | org | | | |
| calendar: view | org | org | org | org |
| calendar: create, edit, publish | org | org | | |
| calendar: delete | org | | | |
| reports: view, export | org | org | org | org |
| team: view, invite, edit, delete, assign, export | org | | | |
| audit: view, export | org | | | |
| settings: view | org | org | org | org |
| settings: edit | org | | | |
| billing: view | org | org | org | org |
| billing: edit, approve, reject, pay | org | (see L7) | (see L7) | (see L7) |
| roles, approvals, delegation, library, messaging, surveys: all | org | (Q-16) | (Q-16) | (Q-16) |

Notes:

- "org" for an Editor still passes through the record checks that stay in the code. For example, an Editor holds
  `funding.pay` for the organization, but today's "program creator only" check still lets them release milestone money
  only on programs they created. Section 6.4 explains what happens to those checks later.
- Exports follow view today (any list that can be seen can be exported), so every system role that can view can export.
- The supplier directory is per person today: each person sees only suppliers they added. That stays as it is
  unless you choose otherwise (Q-24).
- Organization KYC stays owner-only in Phase 1 (the check in `KycService` is kept). Letting Super Admins do it is a
  change you can ask for.

## 5. Example custom roles from the document

These are suggestions you could offer as templates ("start from Finance Manager"). They are not created unless you say
so.

| Role | Permissions | Usual scope |
|---|---|---|
| Finance Manager | funding: all except delete; wallet: view, export, deposit, transfer; reports: view, export; billing: view | organization |
| Finance Approver | funding: view, approve, reject; wallet: view; approval steps for money | organization |
| Executive Director | view and export on every module; funding: approve, reject; approval steps | organization |
| Program Manager | programs: view, edit, publish; rounds: all; applications: view, approve, reject, export; reviews: all except delete; cohorts, monitoring, calendar, library, surveys, messaging: all except delete; reports: view | selected programs |
| Evaluator | applications: view; reviews: view, score | assigned |
| Monitoring and Evaluation Officer | monitoring: all except delete; cohorts: view; applications: view; reports: view, export | selected programs |
| Cohort Manager | cohorts: all; calendar: all; monitoring: view, create, edit; messaging: all; library: view, publish | selected cohorts |
| Trainer | calendar: view, edit (their sessions and attendance); library: create; surveys: view | assigned |
| Communications Officer | messaging: all; library: create, edit, publish; surveys: create, edit, publish; calendar: view | organization |
| Safeguarding Officer | messaging: view, edit (moderate); applications: view; cohorts: view | organization |

Easy example: Amina is Finance Manager for the organization and Program Manager for "Youth Agribusiness 2027".

- She can release a milestone payment on any program: `funding.pay`, organization scope.
- She can publish a round only in "Youth Agribusiness 2027": `rounds.publish`, programs scope.
- She cannot delete a program (no `programs.delete`) or see the audit trail (no `audit.view`).

## 6. How it will be enforced (solid and secure)

### 6.1 One engine, one answer

- **One check function**, `AccessEngine::can(user, permission, record)`. Route middleware, controllers, list queries,
  websocket channels and the `/users/me` payload all call it. Nothing else decides access.
- **Deny by default.** Every staff route declares its permission. A test lists all routes and fails if any staff route
  has none, so a new route can never be "open by accident". It extends the flow suite's existing route matrix, which
  already fails on any public route nobody reviewed.
- **The organization check runs first, always.** The record's organization must be the member's organization. Records
  of another organization answer 404, so nobody can probe ids.
- **Scope is checked on the record**, not just on the page. The engine finds which program, cohort or assignment the
  record belongs to (the "anchor"): an application belongs to a program, a milestone to an application. Lists are
  filtered in the database query, so they never show rows outside the scope.
- **The role-name checks** (`owns()` and the "owner or Super Admin" checks) ask the engine when the feature flag is on.
  With the flag off, the old code runs unchanged.

### 6.2 The document's safeguards

| Safeguard | How |
|---|---|
| The last Super Admin cannot be removed | Every change that removes Super Admin power (remove, deactivate, offboard, role change, account deletion) counts the remaining active Super Admins inside a locked database transaction. If it would reach zero, it is refused. Two admins demoting each other at the same moment cannot both succeed. |
| No self-escalation | Nobody changes their own roles or scopes. A person can only give permissions and scopes they hold themselves. Editing a role cannot add a permission the editor lacks. |
| Admins cannot edit Super Admin permissions | The Super Admin role is locked. Only the owner and Super Admins can give or take it, or edit a member who holds it. |
| Ownership transfer needs confirmation | Only the owner can start it, only to an active Super Admin. It needs the owner's password and an emailed code (like a wallet withdrawal). The receiver must accept. The old owner stays a Super Admin. Everything is audited. |
| Permission changes apply at once | Each member has a permission version number. Every change raises it in the same transaction. Cached permissions are stored by version, so an old copy is never used. No waiting for a cache to expire. |
| Sessions end when access is revoked | All the member's sign-in tokens are deleted, and an "access changed" event goes to their open browser, which signs them out. Websocket channels check membership again. |
| No self-approval | The approval engine refuses a decision by the person who submitted the item, or by the person who would receive the money. For money, this is on by default and cannot be switched off. |

### 6.3 More protection

- **Money actions** need the money permission, pass the record checks, go through approval templates once Phase 2
  exists, and are audited with amounts. The withdrawal keeps its emailed 6-digit code.
- **Audit**: every role, permission, scope, membership and ownership change is recorded with old and new values, who
  did it, IP and device. Refused attempts on money and role actions are recorded too.
- **Rate limits** on role and permission changes, invitations and exports.
- **No secrets in logs**: no tokens, codes or permission dumps with personal data.
- **The browser only hides; the server decides.** `/users/me` will return the member's permissions and version. The UI
  hides or disables what is not allowed, and the server checks again on every request.

### 6.4 Rollout without breaking anyone

1. **Phase 1, flag off by default.** The engine is added with the system roles above. Existing record checks stay as
   they are. With the flag on, system roles behave exactly as today. A test proves it: every route × every system role
   gives the same answer as before.
2. **Role-name checks move to the engine** (`owns()`, owner/Super Admin checks), so custom roles work. This changes
   core authorization code: Gate 3.
3. **"Program creator only" checks** are moved one at a time, together with the approval adapters (Phase 2). Each move
   is a Gate 3 decision (see Q-08), because it changes who may approve or pay.

## 7. Oddities that do not copy cleanly (you decide)

| Id | Today | Proposed |
|---|---|---|
| L1 | Viewers and coaches cannot list a round's questions (`GET rounds/{round}/questions` is read as an edit). | Allow `rounds.view` to read them. |
| L2 | Editors can delete a question through `DELETE questions/{question}`, but not through `DELETE rounds/{round}/questions/{question}`. | Both need `rounds.edit`. |
| L3 | Editors can invite coaches through a bulk import, but not directly (direct invite is owner/Super Admin only). | One rule for both: `reviews.invite`. Recommended: Super Admin and owner only. |
| L4 | Resetting an email template to the default needs delete (Super Admin), but Editors can type the same text by hand. | Use `programs.edit`. |
| L5 | Business Coaches see more than their assigned work: every program with its rounds and overview, every application (lists, details, round history), funding data (budgets, suppliers, milestone checks, payout data, program wallets), deal room pages, bulk imports (which hold applicant data), the organization wallet balance and the external reviewer list. External Business Coaches, who are not on the team, can open the same applications, funding data and organization wallet (S-25). | Limit Business Coaches to assigned work. This removes access, so it needs your yes. |
| L6 | Coaches who declined or have not answered an invitation still read every application in that program. | Only coaches who accepted, and only their assigned applications. |
| L7 | Any member can poll a subscription payment's status or ask Tujitume for full access during a trial. | Keep (harmless), or limit to `billing.edit` and `billing.pay`. |

## 8. Security problems that exist today

Eight are fixed (approved in Q-22, done 2026-12-22, see [SECURITY_FIXES.md](SECURITY_FIXES.md)): S-01, S-15, S-02,
S-25 (for external coaches; internal coaches follow Q-14 in Phase 1), S-07, S-08, S-04 and S-05. The rest go in with the
phase that touches them. Severity is my estimate. The list is sorted by severity, so the ids are not in order; S-03 and
S-06 are not used.

| Id | Severity | Problem | Checked by |
|---|---|---|---|
| S-01 | critical | **Fixed: only the program creator, for every application in the request, checked before anything is charged.** Was: `POST programs/program-milestone-release-bulk` has no permission check. Any signed-in user reaches it. It charges a card, transfers money to SMEs, marks milestones released, lowers program balances and credits wallets. Not used by the app. | me |
| S-15 | high | **Fixed: the route is gone.** Was: `GET /api/clear` is public and needs no sign-in. Anyone can run config:cache, route:clear and cache:clear. Clearing the cache also resets rate-limit counters. | me |
| S-02 | high | **Fixed: platform admins only.** Was: `POST programs/program-metadata` lets any signed-in user overwrite platform-wide program metadata. | me |
| S-25 | high | **Fixed for external coaches: they see only what their rounds give them. Internal coaches: Phase 1 (Q-14, L6).** Was: Every Business Coach, internal or external, can open all of the organization's applications (lists and details, with applicant data), program wallets, the organization wallet, milestone budgets, suppliers, checks, payout data and deal room pages, not only their assigned work. The `ProgramAccess` helpers and the organization wallet only check that the account is linked to the organization. External coaches are linked that way without being on the team, so they also skip the route check. Confirmed with a test: an unassigned internal coach and an external coach both got the applicant's data; a coach of another organization got 403. | me (test) |
| S-07 | high | **Fixed: only applications of your own programs; old bookmarks of others are skipped.** Was: Bookmarks: `GET programs/store-watchlist/{id}` accepts any application id. `GET programs/get-watchlist` then returns that application's record, even from another organization. | me |
| S-08 | high | **Fixed: only the event's creator.** Was: Events: `PATCH/PUT events/{event}`, `POST event-update`, `event-activate` and `event-deactivate` let any signed-in user change any event. | me |
| S-04 | high (data loss) | **Fixed: only the chosen coach is removed; a coach not on the round answers 404.** Was: Removing one Business Coach from a round (`DELETE rounds/{round}/reviewers/{reviewer}`) removes every coach of that round, because of a parameter-name mismatch. | helper, re-checked by me |
| S-05 | medium | **Fixed: only while Test Mode is on.** Was: `POST rounds/{round}/applications/auto-score` writes random scores in production. Editors can call it. Not used by the app. | helper, re-checked by me |
| S-11 | medium | Any organization user can list every external reviewer on the platform with email and phone. The supplier provider search shows every service provider's email and phone. | me |
| S-13 | medium | A milestone supplier can be chosen from any organization's directory (only "the id exists" is checked). | me |
| S-14 | medium | Organization wallet deposit status: the payment reference is not tied to the organization. Someone who knows another payment's reference could have it credited to their organization wallet. The bulk release status call has the same gap. | me |
| S-10 | medium | The Stripe milestone release skips the milestone check and release approval. Its "already released" guard compares a text status with 1, so it never blocks. | helper |
| S-12 | medium | Adding a coach to a round has no same-organization check. | helper |
| S-09 | medium | Supplier confirmation compares its token with `!==` instead of `hash_equals`, and it is a GET that changes data. | me |
| S-16 | medium | `POST connect/{id}` starts Stripe onboarding for any user id. | me |
| S-17 | medium | `POST notifications/update` lets anyone change any notification's link. | helper |
| S-18 | medium | Old download routes (`download_business/{id}`, `download_statement/{id}`) have no ownership check. | helper |
| S-19 | medium | `GET meeting-people` shows every user's email. | helper |
| S-20 | low | The program-team KYC gate never runs: it compares with `super-admin` while the role is stored as `super_admin`. The same spelling appears 21 times in 14 files. | me |
| S-21 | low | Revoked members still receive program emails (team email list ignores membership status). | helper |
| S-22 | low | Any signed-in user can poll any milestone's release status (`POST lipr/disbursement-status`). | me |
| S-23 | low | Config has hard-coded fallback secrets (Pusher, Sightengine). Values not printed here. | helper |
| S-24 | low | The image upload allow-list includes SVG, which can carry script if served inline. | helper |

"Helper" means a read-only helper agent found it by reading the code; the ones marked "re-checked by me" I confirmed in
the source.
