# Phase 2 design: the approval templates engine

Module key `approvals` (catalog module `approvals`), folder `app/Modules/Approvals`, migrations `2026_12_23_1000xx`,
frontend namespace `approvals`. Built on the Phase 1 access engine (MODULE_CONVENTIONS.md). Q-04 (engine first, then
one flow at a time; first flow: funding release with an amount threshold) and Q-16 (only Super Admin and Admin manage
`approvals`) are the answers it follows.

## 1. Switch

- `APPROVALS_MODULE_ENABLED` (platform), the access engine on for the organization, and the module switched on for the
  organization (Admin › Access engine) or `PROGRAM_MODULES_ALL_ORGANIZATIONS`.
- **Off** (the default): every `api/v1/approvals` route answers 404, `ApprovalGate::requires()` is false, and every
  flow (funding release included) works exactly as today.
- **On, no active template for the action**: also exactly as today.
- Switching it off with requests still open: they freeze (no reminders, no decisions); the action works directly again.
  An old request approved later re-checks everything before it acts (section 5), so nothing is paid twice.

## 2. Data (new tables only)

| Table | What it holds |
|---|---|
| `approval_templates` | Organization, name, description, the permission approved (`funding.pay`, `library.publish`...), program (null = the whole organization), status `active`/`inactive`, current version, who made and changed it. Soft deleted. |
| `approval_template_versions` | One row per saved definition (immutable): version number, the definition (flow, no self-approval, bypass roles, steps), who saved it. A request stays on the version it started with. |
| `approval_requests` | One request: template and version, permission, program, subject (type and id), label, context (`amount`, `currency`...), payload (what the action needs), snapshot of the subject's material fields and its hash, status, round (raised by each resubmission), submitter, bypassed, action status (`running`, `done`, `failed`) and error. |
| `approval_request_steps` | The steps copied from the version for each round: position, stage (steps of one stage run in parallel), rule (`one`, `quorum` N, `all`), checkpoint, signature, comment, editable fields, deadline, reminders sent, escalated at, status (`waiting`, `active`, `approved`, `rejected`, `returned`, `skipped`, `cancelled`). |
| `approval_step_assignees` | Who may decide each active step, one row per person: why (`role`, `person`, `escalation`, `fallback`, `reassigned`, `delegate`), the role it came through, on whose behalf (delegates), active. Plain rows, so "my pending decisions" is a plain query (D-007). |
| `approval_decisions` | Every decision: step, round, who, on whose behalf, `approve`/`reject`/`return`, comment, typed-name signature with time and IP, field edits (old and new). |

## 3. A template

| Part | How |
|---|---|
| Module and action | A catalog permission (`Catalog::exists`), e.g. `funding.pay`, `library.publish`, `applications.approve`. |
| Scope | The whole organization, or one program (a program template wins over the organization's for that program). One active template per permission and scope. |
| Steps | 1 to 10, in order. Each: name; approver roles (access roles, system or custom, by id) and/or named people; rule `one`, `quorum` (N of the approvers) or `all`; checkpoint; signature; comment required on approve; may edit and which fields; conditions; deadline, reminders, escalation. |
| Flow | `sequential` (default; a step can be marked "runs with the previous step" to run in parallel with it) or `parallel` (every step at once). |
| Conditions | `[{field, operator, value}]` on the request context, all or any of them; operators `eq ne gt gte lt lte in not_in`. A step whose conditions fail is skipped. No step applies → no approval needed. Example: `amount gt 500000`. |
| Bypass | Roles whose holders' requests are approved at once (recorded and audited as bypassed). |
| No self-approval | On by default: the submitter is never an approver of their own request. |
| Versions | Each save of the definition is a new version; requests keep theirs. Activate / deactivate at any time; delete only with no open request. |

## 4. Rules and safeguards

- **Approvers** are computed when a step becomes active: holders of the step's roles (base role or extra role; the owner
  counts as a Super Admin) and the named people, keeping only active team members (the owner, or membership `active`)
  who hold the permission's module view on the subject (`funding.view` for `funding.pay`, scope checked on the record),
  minus the submitter when self-approval is off. A delegate (Phase 9 resolver) is added "on behalf of" the approver.
- **At submit** every step that applies must have enough approvers (its quorum), or the submit is refused
  (`no_approvers`, 422) and nothing is queued: a broken template never blocks money silently.
- **At decision time** the person is checked again: still an active assignee, still eligible, still holding the role the
  step gave them; otherwise 403 `not_an_approver`.
- Reject and return always need a comment; approve needs one when the step says so. A checkpoint step cannot reject.
  A signature step needs the person's typed name (it must match their account name); time and IP are stored.
- `one`: the first decision decides. `all`: every approver approves; one reject rejects. `quorum`: N approvals; it is
  rejected once N can no longer be reached. Return (any approver) sends it back to the submitter at once.
- **Material change**: the handler's `snapshot()` of the subject is stored at submit. Before every decision and before
  the action runs it is compared; a change voids the request (`approval_voided`) and it must be submitted again.
- **The action runs once**: the final approval claims the request under a row lock (`action_status = running`), the
  handler acts, and the result (`done` / `failed` with the reason) is stored. A failed action can be retried by the
  submitter; every check runs again.
- Deadlines, reminders and escalation: `approvals:sweep` (every 15 minutes, idempotent) reminds every `reminder_hours`
  (at most 3 times), marks overdue steps once, escalates once after `escalate_after_hours` (to a person or a role),
  removes approvers who are no longer eligible, adds delegates, voids changed subjects, and fails actions stuck in
  `running` for 30 minutes.
- Tenant: every lookup is inside the person's organization; another organization's template or request is 404.

## 5. First adapter: funding release (Q-04)

`POST programs/milestones/{milestone}/release-funds` keeps all its checks (creator, escrow, status, order, wallets,
balance). After them, if `ApprovalGate::requires(org, 'funding.pay', programId, ['amount' => KES, 'currency' => 'KES'])`,
it answers **202** `{approval_request_id, status: 'pending_approval'}` and moves no money. On final approval the
handler runs the same release as the submitter (exactly once, re-checking the permission, the snapshot: milestone
amount, payee and route, and every check of the release itself) and audits it. A second click while it waits answers the
same 202. The card paths (`program-milestone`, `program-milestone-release-bulk`, unused by the app) cannot wait for an
approval (a card token is single-use), so when a template covers them they answer 409 `approval_required`. The exact
diff is a Gate 3 item in PHASE2_REPORT.md.

## 6. API (`/api/v1/approvals`, Stripe-style docs in `documentation/frontend/api/v1/programs/approvals/`)

| Route | Permission |
|---|---|
| `GET options` (permissions, operators, roles, members, handlers) | `approvals.view` |
| `GET templates`, `GET templates/{id}`, `GET templates/{id}/versions` | `approvals.view` |
| `POST templates` | `approvals.create` |
| `PATCH templates/{id}`, `POST templates/{id}/activate`, `POST templates/{id}/deactivate` | `approvals.edit` |
| `DELETE templates/{id}` | `approvals.delete` |
| `POST reassign` (move someone's open decisions) | `approvals.edit` |
| `GET requests`, `GET requests/{id}`, `GET requests/{id}/history` | `@personal` (approvals.view: all; else own and assigned) |
| `GET inbox` (my pending decisions) | `@assignee` |
| `POST requests/{id}/decide` | `@assignee` (checked on the step) |
| `POST requests/{id}/resubmit`, `POST requests/{id}/cancel`, `POST requests/{id}/retry` | `@personal` (the submitter) |

Writes are rate limited (`approvals-changes`, 30 a minute).

## 7. Public API for other modules (`App\Modules\Approvals\ApprovalGate`)

`requires`, `submit`, `handler`, `openFor`, `pendingTasksOf`, `reassign`, `resolveDelegatesWith` with the exact
signatures of the brief, and `Contracts\ApprovalHandler` (`approved`, `rejected`, `returned`, `label`, `snapshot`).
Extras: `subjectChanged(Model)` (a module voids open requests at once after an edit) and the optional
`Contracts\EditableSubject` (`editableFields()`, `applyEdits()`) for handlers whose records approvers may edit.

## 8. Notifications, tasks, audit

- In-app (and email for approvers): asked to decide, reminder, overdue, escalated; the submitter: approved, rejected,
  returned, voided, action failed. Links: `dashboard.programOrg.approvals` and `dashboard.programOrg.approvalRequest`.
- Pending-task inbox: scenario `approvals.decisions` (group `manage`) from `ApprovalGate::pendingTasksOf` (A7).
- Audit (subject types `approval_template`, `approval_request`): `approval_template_created`, `_updated`,
  `_activated`, `_deactivated`, `_deleted`, `approval_submitted`, `approval_bypassed`, `approval_decided`,
  `approval_returned`, `approval_resubmitted`, `approval_escalated`, `approval_reassigned`, `approval_voided`,
  `approval_cancelled`, `approval_completed`, `approval_action_failed`. Old and new values; no secrets, payee details
  only as a hash.

## 9. What stays the same

Every existing route, response and test; the release flow while the module is off or no template applies; the access
engine. New shared-file lines only: the provider in `config/app.php`, statuses in `config/status.php`, the sweep in
`app/Console/Kernel.php`, a docs index row, decisions, and the release seam (Gate 3).

## 10. Integration

Library (Phase 6) registers its `library.publish` handler with `ApprovalGate::handler()` and calls `requires`/`submit`.
Delegation (Phase 9) calls `resolveDelegatesWith()` and `reassign()`. Cohorts and other flows get adapters one at a time
(Q-04), each with its own Gate 3.
