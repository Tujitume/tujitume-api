# Phase 1 design: roles, permissions, organization structure, team lifecycle

Gate 2 note, 2026-12-22. It builds what [PERMISSION_MATRIX.md](PERMISSION_MATRIX.md) proposes, with the Gate 1
answers (D-016 to D-018). Gate 3 (core authorization changes) was answered by Q-07, Q-08, Q-09, Q-14 and Q-15.

## 1. Switch

- `ACCESS_ENGINE_ENABLED` (env, default `false`) switches the module on for the platform.
- Then each organization is switched on by a platform admin (`organization_features`, feature `access`), or all of
  them with `ACCESS_ENGINE_ALL_ORGANIZATIONS=true`.
- **Off** (the default): the old code runs unchanged, and every new route answers 404.
- **On** for an organization: its members are checked by the engine. Today's four roles keep their access, except the
  changes you approved:
  - Q-08 (b): the owner, Super Admins and Admins may act on any program, not only programs they created;
  - Q-14 (b): Business Coaches see only work assigned to them, as accepted coaches;
  - Q-15: oddities L1 to L4;
  - Q-24: one shared supplier directory per organization.
- Switching an organization off again is safe: extra roles are ignored and everyone is back on their base role (below).

## 2. Data (all new tables, additive; no existing column changes type)

| Table | What it holds |
|---|---|
| `access_roles` | System roles (no organization) and each organization's custom roles: key, name, description, `is_system`, `legacy_role_id` (links Super Admin, Editor, Viewer, Business Coach to today's `roles` rows), `based_on_role_id`. Soft deleted. |
| `access_role_permissions` | `module.action` + scope per role. Scope: `organization`, `assignment` (follows the assignment's scope), `assigned`, `own`. |
| `access_role_assignments` | Extra roles a member holds (Q-11): role, scope type (`organization`, `programs`, `cohorts`), who assigned it. One row per member and role. |
| `access_assignment_targets` | The programs or cohorts of an assignment, one row each (no JSON queries, D-007). |
| `access_versions` | One number per person, raised in the same transaction as any change to their access. |
| `organization_features` | Per-organization switches (`access` now; later modules reuse it). |
| `organization_units` | Departments, divisions or teams, and offices or locations (`kind`: `department`, `division`, `office`): name, description, head. Soft deleted. (Built as one table with a kind instead of `organization_departments`, D-027.) |
| `organization_member_profiles` | Department, division, office, job title, staff number, reporting manager; offboarding date, reason, by whom, work moved to whom. Last sign-in is read from the audit log (`signed_in`), not stored (D-026). |
| `organization_ownership_transfers` | Transfer requests: from, to, status, emailed code (hashed), expiry, decision. |
| `supplier_directories.organization_id` | New nullable column, filled from each supplier's creator (Q-24). Read only while the switch is on. |

System roles are inserted by a migration, so they exist on the server after `migrate`.

## 3. Roles

- The **owner** is not a role: always everything, never removable (as today).
- **Base role** = today's `organization_user_roles.role_id`, unchanged: Super Admin, Editor, Viewer, Business Coach.
- **Extra roles** (new table): Admin (Q-09) or any custom role, each with its own scope. Example: base role Viewer,
  plus "Program Manager" for two programs, plus "Finance Manager" for the organization.
- **Admin is never a base role.** The old route check reads a role named `admin` as Super Admin, so storing Admin in
  `roles` would turn Admins into Super Admins whenever the switch is off. As an extra role it is simply ignored then.
- System roles are locked (Q-10): they cannot be edited or deleted, only cloned into a custom role.
- Custom roles belong to one organization. Their key is unique in it. A role that people hold cannot be deleted until
  they are moved.
- Permissions per system role: PERMISSION_MATRIX.md section 4, with Q-14 (b) for Business Coach, Q-15, Q-16 for the new
  modules, and Admin = Super Admin minus: giving or taking Super Admin and editing Super Admins, ownership transfer,
  organization wallet withdrawal, deleting programs (Q-09).

## 4. The engine

`App\Modules\Access\AccessEngine`:

- `can(User, 'module.action', ?record)`: the one answer. Order: switch on? → tenant (the record's organization must be
  the member's, else "not found") → membership active? → owner? → each held permission and its scope against the record.
- `scopeOf(User, permission)`: what a list query may show (organization, programs [ids], cohorts [ids], assigned,
  own, or nothing). Lists filter in SQL with it.
- **Anchors** say where a record sits: a program anchors to itself; a round, application or import to its program; a
  milestone, budget item, supplier link or disbursement to its application. "Assigned" means a coach, inspector or
  auditor the work was given to. "Own" means the person created it.
- **Cache**: permissions are cached per person and version (`access:{user}:{version}`). Every change raises the
  version in the same transaction, so an old copy is never read again, whatever the cache store.

## 5. Where the old code asks the engine (seams, only while the switch is on)

| Seam | Change |
|---|---|
| A1 | `OrganizationPermission::check` (the route check of the `program` and `org.role` middleware) asks the engine for the route's permission. The map of all 400 routes is code (`config/access_routes.php`), made from ROUTE_PERMISSIONS.md. |
| A2 | `ProgramAccess::owns()` and `ownsProgram()`: "on this program's team" = holds a program-module permission whose scope covers the program. |
| A3 | Owner/Super Admin checks (`isAdmin`, `isOrganizationSuperAdmin`, wallet `canManage`, audit `canRead`, invite checks) ask for `team.*`, `wallet.*`, `audit.view`. |
| A4 | `GET users/me` gains `access`: `{ enabled, version, owner, base_role, roles, permissions: { "funding.pay": ["programs"] }, programs: { "funding.pay": [12] } }`. A new field only. |
| A5 | Deactivate, delete and offboard end access in one place: tokens deleted, version raised, "access changed" sent to the person's open browser, which signs out. A smaller change (a role edited) only refreshes the browser's permissions. |
| A6 | The audit log gains named entries: role created, changed, deleted; role given, taken; member offboarded; ownership transfer started, accepted, cancelled; feature switched; refused role or money attempts. |
| A8 | Frontend `useCan`, the guards and the sidebar read `access.permissions` when it is there; otherwise today's role logic. |

"Program creator only" checks stay in the controllers. With the switch on, the owner, Super Admins and Admins also
pass them (Q-08 b); Editors and custom roles stay "creator only" until the approval adapters (Phase 2).

## 6. Safeguards (exactly as the guide asks)

| Safeguard | How |
|---|---|
| Last Super Admin | Every change that removes Super Admin power counts the remaining ones (owner included) inside a locked transaction, and refuses at zero. |
| No self-escalation | Nobody changes their own roles. You can only give a role whose every permission you hold at the same or a wider scope. Editing a custom role cannot add a permission you lack. |
| Admins and Super Admins | Only the owner and Super Admins give or take Super Admin, or change anything about a Super Admin. |
| Ownership transfer | Only the owner starts it, only to an active Super Admin, with their password and an emailed 6-digit code. The receiver accepts within 7 days. The old owner stays a Super Admin. Everything that is keyed by the owner's account (the plan, among others) moves with it, in one transaction. |
| Immediate effect | The version number (section 4). |
| Sessions end on revocation | A5. |
| No self-approval | Phase 2 (approval engine). |

Every role, permission, assignment, profile, offboarding and ownership change is audited with old and new values.
Changes to roles and assignments are rate limited (30 a minute per person).

## 7. API (all behind the switch; Stripe-style docs in `documentation/frontend/api/v1/programs/access/`)

- `GET access/catalog`: modules, actions, permissions, scopes, with labels.
- `GET|POST access/roles`, `GET|PATCH|DELETE access/roles/{role}`, `POST access/roles/{role}/clone`.
- `GET access/members/{user}/roles`, `POST access/members/{user}/roles`, `PATCH|DELETE access/members/{user}/roles/{assignment}`.
- `GET|POST access/units`, `PATCH|DELETE access/units/{unit}` (`?kind=department|division|office`).
- `GET|PATCH access/members/{user}/profile`.
- `GET access/members/{user}/offboarding` (what will move), `POST access/members/{user}/offboard`.
- `POST access/ownership-transfer`, `POST access/ownership-transfer/{transfer}/confirm`,
  `POST access/ownership-transfer/{transfer}/accept`, `DELETE access/ownership-transfer/{transfer}`,
  `GET access/ownership-transfer` (the open one).
- `GET access/me`: the person's own access (the same object as `users/me` `access`).
- Platform admin: the admin panel page `/admin/access-engine` lists program organizations and switches the engine on or
  off for each (audited as `feature_switched`).
- The Team list gains department, division, office, job title, staff number, manager, last sign-in and extra roles
  (new fields only, under `access`).
- Routes of the engine itself are in the route map: `@personal` (`access/me`, ownership transfer, where the service
  checks who you are), `@team` (`access/catalog`, `access/roles`: the controller asks for `roles.view` or
  `team.assign`), and a permission for each of the others.

## 8. Frontend

- Organization settings: **Roles** page (list, create from a system role or blank, edit with the permission grid,
  detail with who holds it), **Structure** page (departments, divisions, offices).
- Team page: department, job title, last sign-in; "Roles and scope" panel per member; Offboard (with the list of work
  to move); Transfer ownership (owner only).
- `useCan(permission, record?)` and the guards read `access.permissions`. The browser only hides; the server decides.
- English and Swahili, Amari knowledge for each new page, `data-qa` ids, component and flow tests, an e2e test.

## 9. Tests

- Every route × every system role: the same answer with the switch on as off, except the listed approved changes.
- Deny by default: a test fails if any staff route has no permission in the map.
- 401, 403, 404, 422 on every new route; other organizations (404); scope (programs, assigned, own); audit entries;
  version raised and cache never stale; sessions ended; each safeguard; ownership transfer moves the plan.
- The whole API suite, the flow suite, PHP 8.1, and every frontend deploy check on a clean copy.

## 10. Not in Phase 1

Approval engine (Phase 2), cohorts (Phase 3, the `cohorts` scope type is ready), sessions and attendance (Phase 4),
trainers (Phase 5, they use the roles built here, D-017), library, messaging, surveys (Phases 6 to 8), delegation
(Phase 9).
