# Phase 9 report: Delegation and handover, audit governance

Two modules, each behind its own switch:

- **Delegation and handover**: module key `delegation`, catalog module `delegation`. The code is in `app/Modules/Delegation`.
- **Audit governance**: module key `governance`, catalog module `audit`. The code is in `app/Modules/Governance`.

While a module is off, nothing changes. The routes answer 404, nobody gets delegated access, and the Audit trail page and its API answer exactly as before. Audit entries can also be edited by old code as before.

The design is in [PHASE9_DESIGN.md](PHASE9_DESIGN.md), the decisions are D-094 to D-099 in [DECISIONS.md](DECISIONS.md), and the API docs are in `documentation/frontend/api/v1/programs/delegation/` and `.../governance/`.

## Delegation and handover

### Temporary delegation
You give a colleague some of your roles between two dates, and you keep your own access. Nothing happens until they accept.

The delegated roles are added by the access engine, through `AccessEngine::addRoleSource`, while the delegation is in effect:
- it is accepted;
- its start has passed;
- its end has not come.

No role rows are written. The cache key includes the delegation and the delegator's own version, so access appears and disappears on time.

*Example:* Amina is a Program Manager for Green Fund and Youth Fund. She goes on leave from 1 to 14 March. She delegates "Program Manager, programs: Green Fund" to Baraka. Baraka accepts. From 1 March he can edit Green Fund but not Youth Fund. On 15 March it ends by itself.

### Permanent handover
When the colleague accepts, the chosen roles move to them and the delegator loses them. It is logged as `role_given` and `role_taken`, each marked "via handover #id".

The chosen approval tasks move too: either the chosen ones, or every task inside the scope. Optionally, the colleague also becomes the creator of the chosen programs, but only for programs they can edit.

*Example:* Amina leaves the Youth Fund team. She hands "Program Manager, Youth Fund" and her 3 open approvals to Chanda. Chanda accepts. Chanda now holds the role and the 3 approvals, and Amina no longer holds them.

### Choosing what to delegate
You choose:
- the person;
- the kind (temporary or permanent);
- the dates (temporary only);
- the scope: the whole organization, chosen programs, or chosen cohorts (cohorts come from Cohort Management);
- the roles;
- the approval tasks;
- an optional note.

`GET /delegation/options` lists only what you hold.

### Accept, reject, take back, cancel
- Only the person it was given to can accept or reject.
- At acceptance, the API checks again that both people are still active and the delegator still holds the roles.
- The delegator, or a holder of `delegation.delete`, can take back an active temporary delegation, or cancel one that is still pending.

### Ending by itself (sweep)
`delegation:sweep` runs every 5 minutes. It:
- starts delegations when their start comes;
- ends them when their end comes;
- ends unanswered requests at their end date (temporary) or after 14 days (permanent);
- stops delegations where either person has left the team.

Each step is a conditional status update, so running it twice changes nothing.

### Approval tasks
The Approvals module (`ApprovalGate`) now exists, and both links work:
- During a temporary delegation that includes approvals, the resolver tells Approvals who decides for an approver who is away. A test checks this through the real `ApprovalGate::delegateOf`.
- A permanent handover calls `ApprovalGate::reassign`.

### Safeguards (no escalation)
- You can delegate only roles you hold directly, and never wider than your own scope.
- A Super Admin role is never delegated.
- An Admin cannot delegate to a Super Admin, and the owner cannot receive a delegation.
- The rules are checked when the delegation is created, again when it is accepted, and again every time access is computed. If the delegator loses a role, the delegate loses it at once.

### History
Each step is written to the audit log with its old and new values:

`delegation_created`, `delegation_accepted`, `delegation_rejected`, `delegation_cancelled`, `delegation_started`, `delegation_expired`, `delegation_reclaimed`, `delegation_completed`, `delegation_ended`

`GET /delegation/{id}` returns these entries as the delegation's history.

### Notices
- The recipient gets an in-app notice and an email (`delegation.request`).
- The recipient gets a pending task, `account.delegation_request`, until they answer.
- The other person gets a notice at each later step. The delegator is told when it is accepted, rejected or not answered in time. The recipient is told when it starts or is taken back. Both are told when it ends.

## Audit governance

### Acting on behalf of, IP, device and session
`organization_audit_logs` gets two nullable columns, `on_behalf_of_user_id` and `session_id`. They are filled while the entry is being created, so no existing caller changes:
- `on_behalf_of_user_id` comes from `AccessAudit::onBehalfOf($userId, fn)`.
- `session_id` is `token:<id>` for an API token, or a hash for a web session. The raw session id is never stored.

The device is read from the stored user agent, for example "Chrome 120 on Windows".

### Audit report
This lives on the existing Audit trail page and API, and only while the module is on. It adds:
- two filters: **Module** and **Acting for** (alongside the existing When, Action and Who filters);
- four fields on each row;
- four export columns: Module, Acting for, Session, Device.

Exporting needs `audit.export`, and each export is itself recorded as `audit_exported`, with the row count and the filters used.

*Example:* An auditor filters to March, module Delegations, person Amina, and clicks Export. The file lists every delegation step, and the audit log records that the auditor exported 14 rows.

### Retention
- The default is 7 years (Q-06), and it is an organization setting from 1 to 10 years (`PATCH /governance/settings`).
- A shorter retention needs a confirmation.
- `governance:purge-audit` runs daily at 03:30, once per organization per day. It deletes only entries older than the retention, records each run in `governance_purge_runs`, and logs `audit_purged` when it removed anything.

*Example:* An organization sets 3 years. The next night's purge removes entries older than 3 years and records "removed 120".

### Protection
While the module is on for an entry's organization, an update or delete of the entry through the model is refused (`AuditProtected`). The purge is the only exception.

### Coverage check
`GET /governance/coverage` reads `AccessAudit::actions()` and the record and session actions. For each event the guide lists, it reports covered, partial or missing, and which actions record it.

## Frontend (`tujitume-frontend`)

**Team → Delegations** (`/team/delegations`, module `delegation`):
- tabs: Given to me, Given by me, and Whole organization (needs `delegation.view`);
- a "New delegation" modal (needs `delegation.create`);
- a details drawer with the delegation's history;
- dialogs to accept, reject, take back or cancel.

**Team → Audit governance** (`/team/audit-governance`, module `governance`, needs `audit.view`):
- the retention setting, which needs `settings.edit` to change and shows a confirmation when shortening;
- the purge runs;
- the coverage table.

**Audit trail** gets the Module and Acting for filters and the four export columns, only while the module is on.

Translations are in English and Swahili:
- the `delegation` and `governance` namespaces;
- the audit action, record-type and note sentences in `app.json`.

Amari has two new sections: `program-org/delegations.js` and `program-org/audit-governance.js`.

## Shared files changed

**API**
- `app/Modules/Access/AccessEngine.php`: `addRoleSource`, and the source keys in the cache key.
- `app/Modules/Access/AccessAudit.php`: `onBehalfOf` and `actingFor`.
- `config/app.php`: the two providers.
- `app/Console/Kernel.php`: the two schedules.
- `config/status.php`: the `delegation` statuses.
- `app/Http/Controllers/Organizations/OrganizationAuditLogController.php`: three `AuditReport` calls.
- New file: `app/Service/Pending/Scenarios/Account/DelegationRequests.php`.
- `documentation/frontend/api/v1/programs/README.md`: two index rows.
- `docs/program-expansion/DECISIONS.md`: D-094 to D-099.

**Frontend**
- `src/routes/paths.js`, `src/routes/r.js`, `src/routes/pages/programOrg.js`, `src/routes/index.jsx`
- `src/components/layout/dashboard/program/Sidebar.jsx`
- `src/pages/dashboard/program-org/audit-log/index.jsx`
- `src/i18n/locales/{en,sw}/app.json`: audit actions, types and notes
- `scripts/notification-link-routes.json`

## Tests

**API (Pest, in-memory SQLite)**

| File | Tests | Assertions |
|---|---|---|
| `tests/Feature/Delegation/DelegationApiTest.php` | 20 | |
| `tests/Feature/Delegation/HandoverTest.php` | 6 | |
| `tests/Feature/Governance/GovernanceApiTest.php` | 8 | |
| **Total** | **34** | **282** |

All 34 also pass on PHP 8.1.

Other API runs:
- `tests/Feature/Access/RouteRegressionTest.php`: green (4 tests, 1,065 assertions).
- Every file that mentions "audit", plus `tests/Feature/Access`: 60 of 61 files are green.
- The 61st, `tests/Feature/ProgramFlow/IntegrityTest.php`, has to run with its own `phpunit.flow.xml` and is not part of the normal suite, so it was not run.
- `tests/Feature/Approvals` (4 files, 44 tests): green with the delegation resolver registered.

**Frontend (vitest)**
- `tests/flows/delegation.test.jsx`: 5 tests.
- `tests/flows/governance.test.jsx`: 3 tests.
- All 14 flow files: 73 tests, green.
- eslint, locale parity, the architecture check, the hard-coded text and currency checks, links, notification links, URL state and import boundaries are clean for these files.
- `scripts/i18n-check.js --file` does not work on Windows. The full scan finds 0 hard-coded strings.

## Needs a decision

- **Gate 3:** none.
- **Approvals and "acting for":** settled at integration. A delegate's decision is logged inside `AccessAudit::onBehalfOf` (Approvals `Engine`), so its audit entry records `on_behalf_of_user_id`.

## Open items

- Mass query-builder updates and deletes of `organization_audit_logs` are not blocked. Only model updates and deletes are blocked.
- The integrator still has to run `npm run amari:index` and `amari:review` for `team.delegations`, `team.auditGovernance` and the existing audit-log section, whose page changed. The existing `audit-log.js` section is at 5.9 KB of its 6 KB limit, so the new filters are described in `audit-governance.js` instead.
- The navigation-state check reports four findings in the Groups and Calendar files. They are not Phase 9 files.
