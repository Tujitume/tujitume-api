# Phase 1 report: roles, permissions, organization structure, team lifecycle

Module `access`, folder `app/Modules/Access`, migrations `2026_12_22_000001` to `2026_12_22_000003`, frontend
namespace `access`. Switched by `ACCESS_ENGINE_ENABLED` and, per organization, the admin panel page
`/admin/access-engine` (or `ACCESS_ENGINE_ALL_ORGANIZATIONS=true`). While it is off, the old code runs unchanged and
every new route answers 404.

Design: [PHASE1_DESIGN.md](PHASE1_DESIGN.md). Matrix: [PERMISSION_MATRIX.md](PERMISSION_MATRIX.md), route map:
[ROUTE_PERMISSIONS.md](ROUTE_PERMISSIONS.md). Decisions: D-019 to D-038 in [DECISIONS.md](DECISIONS.md). Security
fixes found on the way: [SECURITY_FIXES.md](SECURITY_FIXES.md). API docs: `documentation/frontend/api/v1/programs/access/`.

## What was built and how it works

### 1. The switch
Two levels: the platform flag, then each organization. A platform admin switches an organization on in the admin panel
(audited as `feature_switched`). Switching it off again is safe: extra roles are ignored and everyone is back on their
team role.

*Example:* `ACCESS_ENGINE_ENABLED=true` on the server, then "Green Farms Foundation" is switched on in
`/admin/access-engine`. Only that organization's team is checked by the engine; every other organization works as today.

### 2. Roles
- The **owner** is not a role: always everything, never removable.
- **Base role** = today's team role, kept as a locked system role: Super Admin, Editor, Viewer, Business Coach.
- **Extra roles**: Admin or any custom role, each with its own scope (whole organization, some programs, some cohorts).
- System roles cannot be edited or deleted, only cloned. A custom role that people hold cannot be deleted until they are
  moved to another role.

*Example:* Achieng is a Viewer (base role). She is also given "Program Manager" for two programs, and "Finance Manager"
for the whole organization. She can manage applications in those two programs and see the organization's money, but
she cannot touch a third program.

### 3. Permissions and scopes
130 permissions in 23 modules, named `module.action` (`funding.pay`, `team.invite`, `audit.view`). Each is given with a
scope: `organization`, `assignment` (follows where the role was given), `assigned` (work given to the person) or `own`
(records the person created). The catalog is code (`Catalog`), and the route check uses a map of every staff route to
its permission (`RouteMap`). A staff route that is missing from the map is refused (deny by default), and a test fails
if any route has no entry.

*Example:* the custom role "Site Inspector" holds `site_visits.view` and `site_visits.edit` with scope `assigned`. An
inspector sees only the site visits given to them. Another visit answers 403, and another organization's visit answers
404.

### 4. The engine and its cache
`AccessEngine::can(user, permission, record)` is the one answer. It checks, in order: is the switch on, is the record in
the person's organization (if not, 404), is the membership active, is the person the owner, and does any held
permission's scope cover the record. Lists filter in SQL with `scopeOf`.
Each person has a version number. Every change raises it in the same transaction, and the cache key includes it, so an
old copy is never read.

*Example:* Wanjiru removes Achieng's "Finance Manager" role. Achieng's very next request is refused the wallet. Her open
browser gets an "access changed" event and refreshes her menu without a reload.

### 5. Organization structure and member profiles
Departments, divisions and offices (one table, `organization_units`, with a kind). Each member profile has a department,
division, office, job title, staff number and reporting manager. Last sign-in is read from the audit log.

*Example:* Settings → Team → Structure: create "Finance" (department) and "Nakuru" (office). Then set Achieng's profile
to Finance / Nakuru / "Program Officer". The Team list shows these new columns.

### 6. Team lifecycle: offboarding
"Offboard" first shows what the person still holds: open reviews, assignments and roles. It then ends their access in
one step: tokens are deleted, the version is raised, and their open browser signs out. Unscored open reviews go back to
"waiting for a Business Coach". Date, reason, who did it and who took the work over are kept on the profile.

*Example:* Otieno leaves. Wanjiru offboards him and moves his work to Achieng. Otieno's open tab signs out at once, and
"forgot password" no longer lets him back in (S-16).

### 7. Ownership transfer
Only the owner can start a transfer, and only to an active Super Admin. The owner confirms with their password and a
6-digit code sent by email (5 tries, then the transfer is cancelled). The receiver accepts within 7 days. The old owner
stays a Super Admin. The plan and everything else keyed by the owner's account move in one transaction.

*Example:* Wanjiru transfers the organization to Kamau. She enters her password and the emailed code. Kamau accepts the
next day, and the subscription moves with the organization.

### 8. Safeguards (as the guide asks)
| Safeguard | How |
|---|---|
| Last Super Admin | Every change that removes Super Admin power counts the remaining ones (owner included) inside a locked transaction, and refuses at zero (`last_super_admin`). |
| No self-escalation | Nobody changes their own roles. You can only give a role whose every permission you hold at the same or a wider scope. |
| Super Admins are protected | Only the owner and Super Admins give or take Super Admin, or change a Super Admin. An Admin cannot bring a deactivated Super Admin back (S-17). |
| Ownership transfer confirmation | Password, emailed code with a tries limit (S-18), acceptance by the receiver. |
| Immediate effect | The version number in the cache key. |
| Sessions end on revocation | Deactivate, delete and offboard delete tokens and sign the browser out. |
| No self-approval | Phase 2 (approval templates). |

All role, permission, assignment, profile, offboarding and ownership changes are audited with old and new values. Role
and assignment changes are rate limited (30 a minute per person).

### 9. The module switch for phases 2 to 9 (D-037)
Every later module is switched the same way: a server flag (`config/program_modules.php`, for example
`COHORTS_MODULE_ENABLED`), the access engine on for the organization, and a per-organization switch on the same admin
page. The middleware `program.module:{key}` answers 404 `module_off` while a module is off.
`GET /api/v1/program-modules/me` tells the browser which modules are on.

*Example:* `GROUPS_MODULE_ENABLED=true`. "Green Farms Foundation" turns on Groups in `/admin/access-engine`, and the
Groups menu item appears for its team. Every other organization still gets 404 on `/api/v1/groups`.

### 10. Frontend (tujitume-frontend)
- Team → **Roles** (list, create from a system role or blank, the permission grid, who holds a role).
- Team → **Structure** (departments, divisions, offices).
- The Team page shows profile fields, a "Roles and scope" panel, Offboard and Transfer ownership.
- `useAccess()` / `useCan()` and the sidebars read the person's permissions while the engine is on, and today's role
  logic while it is off. The browser only hides things; the server decides.
- English and Swahili. Amari knowledge sections: access-roles, access-structure, team-offboarding, ownership-transfer.

## Tests
- API: `tests/Feature/Access/` (AssignmentApi, EngineSeams, Lifecycle, Modules, OwnershipTransfer, RoleApi,
  RouteRegression) and `tests/Feature/Auth/PasswordResetTest.php`. They cover every route × every system role (the same
  answer with the switch on as off, except the approved changes), deny by default, 401/403/404/422, other
  organizations, scopes, audit entries, the version and cache, ended sessions, and each safeguard. All pass on PHP 8.5
  and on PHP 8.1.
- Frontend: `accessRoles`, `accessTeam` and `accessSidebar` flow tests.
- The full counts for the whole expansion are in the final run (see the final report).

## Gate 3: changes to existing behavior (need sign-off)
- **S-16** `POST resetPassword`: a password reset no longer turns a deactivated, offboarded or declined membership back
  to active. It only activates a pending invitation. This changes today's behavior for everyone, engine on or off.
- **S-17** (engine on): an Admin cannot reactivate or re-invite a deactivated Super Admin.
- **Q-08 (b)** (engine on): the owner, Super Admins and Admins pass the "program creator only" checks.
- **Q-14 (b)** (engine on): Business Coaches see only work assigned to them.
- **D-006**: `documentation/` is its own git repository and already had uncommitted edits before this work. Phase 1
  added the `programs/access/` folder and one row to the index table in `programs/README.md`. Each later module
  added its own row there.

## Open items
- A person whose only access is `team.assign` can give roles from the Roles page, but gets no member drawer on the Team
  page.
