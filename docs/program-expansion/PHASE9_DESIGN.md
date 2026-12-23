# Phase 9 design: delegation and handover, audit and governance

Two modules, both off by default (`config/program_modules.php`), both on top of the access engine:
- **Delegation** (module `delegation`, permissions `delegation.*`): guide section 2.
- **Governance** (module `governance`, permissions `audit.*`): guide section 12.

Folders `app/Modules/Delegation`, `app/Modules/Governance`; migrations `2026_12_23_8000xx`; routes
`routes/api/delegation.php`, `routes/api/governance.php`; frontend namespaces `delegation`, `governance`.

## 1. Delegation

### Tables (new, additive)

| Table | What it holds |
|---|---|
| `delegations` | organization, from (delegator), to (recipient), `kind` (`temporary`, `permanent`), `status`, `scope_type` (`organization`, `programs`, `cohorts`), `starts_at` / `ends_at` (temporary only), `include_approvals`, `move_programs` (permanent), note, decision note, `decided_at`, `started_at`, `ended_at`, `ended_by`, `end_reason`, `created_by` |
| `delegation_roles` | the delegator's extra roles that go with it (role id, the assignment it came from, the role's name at the time) |
| `delegation_targets` | the programs or cohorts it covers, one row each (D-007: no JSON queries) |
| `delegation_tasks` | approval requests chosen for a permanent transfer, and when they moved |

Statuses (`config/status.php`, group `delegation`): `pending` (waiting for the recipient), `active` (accepted; a
temporary one works between its start and end), `rejected`, `cancelled` (withdrawn before an answer), `expired` (ended
by its end date, or never answered), `reclaimed` (ended early), `completed` (permanent transfer done), `ended` (one of
the two people left the organization).

### How access works (through the engine)

- A temporary delegation does **not** write to `access_role_assignments` (that table allows one row per person and
  role). Instead the engine gets one small, generic seam: `AccessEngine::addRoleSource($name, $roles, $key)`. The
  delegation module registers a source that, for a person, returns the delegated roles of their **effective**
  delegations (active, started, not ended), each with the delegation's scope. The engine adds them exactly as it adds
  extra roles.
- The source's `key` (the effective delegation ids, their `updated_at` and the delegators' access versions) is part
  of the engine's cache key, so a delegation that starts or ends by the clock, or a delegator who loses the role, is
  seen at once, whatever the cache store. The sweep (below) also raises versions and refreshes open browsers.
- **No escalation, ever:** a role is passed on only while the delegator still holds it directly (their own extra
  role, not one delegated to them, so delegations never chain), with a scope inside the delegator's own (organization
  ⊇ programs ⊇ cohorts of those programs). Both people must still be active members. Checked at creation, at
  acceptance and on every access computation.
- Super Admin is never delegated (`super_admin_protected`); base roles are not delegated (they are the Team page's).
  Phase 1's safeguards apply: not to yourself, not to the owner, an Admin cannot delegate to a Super Admin
  (`Safeguards::assertCanTouch`).
- The delegator keeps their own access during a temporary delegation.
- **Permanent transfer**, on acceptance, in one transaction: the roles move (the recipient gains the role with the
  chosen scope, merged into their own assignment of it; the delegator loses exactly that part), the chosen approval
  tasks move (`ApprovalGate::reassign`), and with `move_programs` the selected programs the delegator created move to
  the recipient as creator (the same steps as offboarding), when the recipient can edit them. An organization-wide
  role moves whole. Versions of both people are raised.

### Approval tasks

Through the Approvals module's public seam (guarded by `class_exists`):
- `ApprovalGate::resolveDelegatesWith(fn ($approverId, $organizationId, $permission, $programId) => ?int)`: while a
  temporary delegation with `include_approvals` is effective and covers the program (organization scope covers all;
  programs; cohorts → their programs), the recipient may decide the delegator's approvals, recorded "on behalf of".
- `ApprovalGate::pendingTasksOf()` lists the delegator's tasks in the create form; `ApprovalGate::reassign()` moves the
  chosen ones on a permanent transfer.

### Routes (`/api/v1/delegation`, behind `program.module:delegation` and `access.gate`)

| Method | Route | Needs |
|---|---|---|
| GET | `delegation/mine` | `@personal`: my delegations, given and received |
| GET | `delegation/options` | `delegation.create`: my roles, programs, cohorts, approval tasks and the people I can choose |
| POST | `delegation` | `delegation.create` (rate limited) |
| GET | `delegation` | `delegation.view`: every delegation of the organization |
| GET | `delegation/{delegation}` | `@personal`: the two people, or `delegation.view`; with its history |
| POST | `delegation/{delegation}/accept` | `@personal`: the recipient |
| POST | `delegation/{delegation}/reject` | `@personal`: the recipient |
| POST | `delegation/{delegation}/reclaim` | `@personal`: the delegator, or `delegation.delete` (cancel a pending one, end an active temporary one early) |

### Scheduled sweep

`delegation:sweep` every five minutes (idempotent: each step updates only rows still in the old status): starts
(`delegation_started`), ends at the end date (`delegation_expired`), unanswered requests expire (a temporary one at its
end date, a permanent one after 14 days), delegations whose delegator or recipient left end (`delegation_ended`). Each
raises the recipient's version and refreshes their browser.

### Notifications, tasks, audit

- In-app (route `dashboard.programOrg.delegations`) to the recipient on a request, and on start, reclaim and expiry;
  to the delegator on accept, reject and expiry. Email to the recipient for a request.
- Pending inbox: `Scenarios/Account/DelegationRequests` (requests waiting for my answer).
- Audit (subject `delegation`): `delegation_created`, `delegation_accepted`, `delegation_rejected`,
  `delegation_cancelled`, `delegation_started`, `delegation_expired`, `delegation_reclaimed`,
  `delegation_completed`, `delegation_ended`; a permanent transfer also writes `role_given` / `role_taken` for the
  two people. The history of a delegation is its audit entries.

## 2. Governance

### Tables and columns (additive)

| Change | What |
|---|---|
| `organization_audit_logs.on_behalf_of_user_id` | nullable: the person an action was done for (a delegate deciding for the delegator) |
| `organization_audit_logs.session_id` | nullable: `token:<id>` (the Sanctum token's id, never the token) or a hash of the web session id |
| `governance_settings` | per organization: `audit_retention_years` (default 7, Q-06), who changed it |
| `governance_purge_runs` | one row per organization and day the retention purge ran: cutoff, rows deleted |

### Rules

- **Acting on behalf of:** `AccessAudit::onBehalfOf($userId, $work)` (a small context setter added to the engine's
  audit class). Every audit row written inside `$work` records the person, through one `creating` listener on
  `OrganizationAuditLog` that also fills `session_id`. Existing callers are unchanged. Impersonation is not built.
- **Device:** read from the stored user agent ("Chrome 120 on Windows") when shown or exported; no new column.
- **Protected entries:** with the module on for the entry's organization, an `OrganizationAuditLog` row cannot be
  updated or deleted through Eloquent (an exception is thrown), except inside the retention purge. Nothing in the app
  does that today; an older test edits a row to fake an old entry, which still works with the module off.
- **Retention (Q-06):** 7 years by default, 1 to 10 years per organization, entries never editable. Lowering it
  needs `confirm: true`. The purge (`governance:purge-audit`, daily) runs only for organizations with the module
  on, at most once a day each (idempotent), deletes entries older than the setting and records its run (a
  `governance_purge_runs` row, and an `audit_purged` entry when it deleted something).
- **Audit report:** the existing audit log (`GET /organizations/audit-logs`) gains, with the module on, the filters
  module and acting-for, and fields `on_behalf_of_user_id`, `on_behalf_of_name`, `session_id`, `device`. Period
  (`when`), action and person (`actor`) filters already exist. Export stays the list contract (`export=1`; the app
  builds CSV / XLSX); it needs `audit.export`, and with the module on each export is audited (`audit_exported`, with
  its filters and row count).
- **Coverage:** `GET governance/coverage` lists the named actions per module (`AccessAudit::actions()`) and the
  guide's section 12 events, each covered or missing.

### Routes (`/api/v1/governance`, behind `program.module:governance` and `access.gate`)

| Method | Route | Needs |
|---|---|---|
| GET | `governance/settings` | `audit.view` |
| PATCH | `governance/settings` | `settings.edit` and `audit.view` (rate limited) |
| GET | `governance/coverage` | `audit.view` |
| GET | `governance/purge-runs` | `audit.view` |

Audit actions: `retention_changed`, `audit_exported`, `audit_purged`.

## 3. What stays the same

- Module off (either one): every new route answers 404; the audit log page answers exactly as today (no new
  filters, no new fields, exports not audited); the purge never runs; no delegated access exists.
- The engine without delegations: `compute()` and the cache key are unchanged (the seam adds nothing when no source
  answers). Every `tests/Feature/Access` test stays green.
- Offboarding is unchanged; permanent transfer copies its "programs move to the receiver" step for chosen programs.

## 4. Integration with other modules

- Approvals: `ApprovalGate` (resolver, pending tasks, reassign), guarded with `class_exists`.
- Cohorts: cohort scope (`scope_type` `cohorts`, cohort → program from the `cohorts` table).
- Every module: `AccessAudit::onBehalfOf()` for work done for someone else; the coverage page shows their actions.
