# Program expansion: Open questions (Gate 1)

Status: **answered on 2026-12-22.** All recommended defaults are approved, with two notes (Q-03 and Q-20 below).
The answers are recorded in [DECISIONS.md](DECISIONS.md) (D-016 to D-018).

Each question has a recommended default. You can answer "approve defaults", or give the id and your choice for the
ones you want different. Answers will be recorded in [DECISIONS.md](DECISIONS.md).

## A. The six questions from the brief

### Q-01 — Cohort Management: new module or the deal room renamed?
Found: the "Program Dealroom" is one workspace per awarded application (funding setup, checks, final approval,
monitoring). There is no cohort entity anywhere in the code.
Options: (a) rename the deal room to Cohort Management and add real cohorts inside it; (b) build a separate Cohort
module and leave the deal room as it is.
Recommended: (a). The labels change, routes and route names stay (old names keep working). Awardees are grouped into
cohorts, and the existing per-awardee workspace opens from the cohort page.

### Q-02 — A small cohort entity
Recommended: `cohorts` (program, name, status, start and end dates) and `cohort_members` (application, joined, left,
reason), plus staff assigned to a cohort through the engine's cohort scope. Nothing more until a phase needs it.

### Q-03 — Trainer accounts
Options: (a) full account; (b) limited program account; (c) guest link only.
Recommended: (b). A trainer signs in with a normal account and gets a "Trainer" role scoped to the sessions and cohorts
assigned to them. A guest link is used only for check-in at a session, never for files or messages.
**Answer:** (b), with internal and external trainers. Internal trainers are team members with the Trainer role.
External trainers work like service providers: they have their own account and can offer services.

### Q-04 — How hard-coded approvals move to the engine
Recommended: engine first (Phase 2), then one flow at a time, each with its own Gate 3. First flow: funding release,
with an amount threshold. Example: up to KES 500,000 one approval; above it Program Manager → Finance Manager →
Executive Director. With no template set, a flow works exactly as today.

### Q-05 — Does "external service provider" change user types or registration?
Recommended: no. User type ids and registration stay as they are. Trainers and external providers are roles and links
on existing accounts (service provider type 3, external reviewer type 6, or a team member).

### Q-06 — Retention, anonymity and consent defaults
Recommended:
- Group messages and attachments: kept 24 months after the program ends, then deleted. The organization can choose
  6 to 60 months.
- Library download history: 24 months.
- Audit trail: 7 years, never editable.
- Surveys: identified by default. When anonymous, results are shown only for groups of 5 or more people. A consent text
  is required before responses are linked to program outcomes.
- Exports of personal data are audited.

## B. Access engine (Phase 1)

### Q-07 — Route existing checks through the engine (Gate 3)
Found: two layers of checks (PERMISSION_MATRIX.md section 2).
Recommended: with the flag on, the route check, `owns()` and the owner/Super Admin checks ask the engine (seams A1 to
A3 in DISCOVERY.md). With the flag off, the old code runs. A test proves that every system role gets the same answer
on every route as before.

### Q-08 — "Program creator only" actions
Found: approving milestone checks and completion reports, releasing funds, publishing rounds, deal room documents and
program wallet deposits are allowed only to the person who created the program. Today even the owner and Super Admins
cannot do them on a program an Editor created.
Options:
- (a) keep it exactly;
- (b) owner and Super Admins may act on any program, and Editors stay "creator only";
- (c) everyone with the permission, within their scope.
Recommended: (b) in Phase 1. Then (c) flow by flow as the approval adapters ship, so money always passes an approval
template.

### Q-09 — An "Admin" role between Super Admin and Editor?
Found: the guide says "admin can't edit super admin permission", but no Admin role exists.
Recommended: yes, a locked system role "Admin". It can do everything a Super Admin can, except:
- give or take Super Admin, or edit Super Admins;
- transfer ownership;
- withdraw from the organization wallet;
- delete the organization's programs.

### Q-10 — System roles locked
Recommended: Super Admin, Admin, Editor, Viewer and Business Coach cannot be edited or deleted. To change one, clone it
into a custom role.

### Q-11 — More than one role per person
Found: the database allows one role per person per organization.
Recommended: keep that row as the "base role" (so nothing breaks) and add extra role assignments, each with its own
scope, in a new table.

### Q-12 — Offboard and delete are different
Found: "Remove" on the Team page deletes the person's account.
Recommended:
- New "Offboard": the membership ends and sign-ins are cut. Open work moves to a person you choose. The account
  stays, with its history.
- "Delete account" stays, as a separate action with a stronger warning.

### Q-13 — Ownership transfer
Recommended: only the owner can start it, only to an active Super Admin. It needs the owner's password and an emailed
code, and the receiver must accept within 7 days. The old owner stays a Super Admin. Everything is audited.

### Q-14 — Business Coach access (oddities L5 and L6, finding S-25)
Found:
- Business Coaches can see every program with its rounds and overview, every application (lists, details, round
  history), the funding data (budgets, suppliers, milestone checks, payout data, program wallets), deal room pages,
  bulk imports (with applicant data), the organization wallet balance and the platform's external reviewer list.
- External Business Coaches, who are not on the team, can open the same applications, funding data and organization
  wallet (S-25).
- Coaches who declined or never answered still read every application in that program.
Options: (a) keep it exactly; (b) limit coaches to the work assigned to them, as accepted coaches only.
Recommended: (b). It removes access, so it needs your yes. For external coaches, fix it now with the security batch
(Q-22).

### Q-15 — Small oddities L1 to L4 and L7
Recommended:
- L1: viewers may read round questions.
- L2: both question-delete addresses need `rounds.edit`.
- L3: inviting coaches needs `reviews.invite` everywhere; owner, Super Admin and Admin only.
- L4: resetting an email template needs `programs.edit`.
- L7: keep as it is.

### Q-16 — What existing roles get in the new modules
Recommended:
- Super Admin and Admin: everything.
- Editor: create, edit, publish, approve, reject, assign and invite in Library, Surveys, Calendar, Group messaging
  and Cohorts, but not delete.
- Viewer: view.
- Business Coach: no staff permissions there. They still see what is shared with them as an audience member.
- Nobody gets `roles`, `approvals` or `delegation` management except Super Admin and Admin.

## C. Files, calendar, flags

### Q-17 — Virus scanning
Found: no antivirus anywhere (only file-type sniffing and the image and word spam checks).
Options:
- (a) install ClamAV (`clamd`) on the server; files wait in quarantine until they pass;
- (b) a paid scanning API;
- (c) build without scanning and keep uploads switched off.
Recommended: (a). Until it is installed, Library and message attachments stay off on production. Text messages and
links still work. This needs someone with server access.

### Q-18 — Google Calendar
Found: Google sync needs an OAuth client in a Google Cloud project, the `calendar.events` scope and Google's app
verification.
Recommended: ship calendar files (.ics) and email invites first; they work with Google, Outlook and phones. Add Google
sync later behind its own flag, once you can provide the Google project and credentials.

### Q-19 — Feature flags
Recommended: one env flag per module (default off), plus a per-organization switch like Commercial's. Turn on in local
and staging first; production only with your approval (Gate 4).

### Q-20 — The word "grant" in existing names
Found: existing deep-link and route names (`dashboard.grantOrg…`), the i18n namespace `grant`, `GrantLayout`, the Amari
role id `grantOrg`, and Swahili labels using "Ruzuku" (grant).
Recommended:
- New code uses the existing aliases (`program` namespace, `programOrg` route names) and adds no new "grant" names.
- Old names are not renamed now; that would break saved links and notifications.
**Answer:** approved. Every existing "grant" name that a flow depends on stays as it is.
- Swahili labels are fixed only where this work touches them.

### Q-21 — Folder for the API docs
Found: the brief says `documentation/frontend/api/v1/Programs/`, but the existing folder is `programs` (lowercase), and
two folders differing only in case break on Linux.
Recommended: use the existing lowercase folder (D-002).

### Q-22 — Fix the security problems now?
Found: 25 existing problems (PERMISSION_MATRIX.md section 8). S-01 is critical: a money release with no permission
check. S-25 shows applicant and funding data to every Business Coach, external ones included.
Recommended: yes, as a separate small batch before Phase 1, with tests:
- S-01: add the check, or remove the route (the app does not use it).
- S-15: remove `/api/clear`, or limit it to platform admins.
- S-02: platform admins only.
- S-25: the "same organization" checks count only active team members, so external Business Coaches see only the
  applications assigned to them (internal coaches follow Q-14).
- S-07: bookmarks only for the organization's own applications.
- S-08: an event's owner (or the organization) only.
- S-04: remove only the chosen coach.
- S-05: test mode only.
The rest go in with the phase that touches them. Each fix changes existing behavior, so I wait for your yes.

### Q-23 — "Funding and Mentorship Setup" in Swahili
Recommended: "Mipangilio ya Ufadhili na Ushauri", replacing both current Swahili wordings ("Mipangilio ya Ufadhili",
"Usanidi wa Fedha/Ufadhili"). Please confirm or give the wording you prefer.

### Q-24 — Supplier directory per person
Found: each team member sees only the suppliers they added themselves.
Options: (a) keep; (b) one shared directory per organization, governed by `suppliers.*`.
Recommended: (b), in Phase 1 with the engine. Today's per-person lists merge into the organization's directory.
