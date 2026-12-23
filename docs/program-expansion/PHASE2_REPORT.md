# Phase 2 report: approval templates engine

Module key `approvals` (catalog module `approvals`), folder `app/Modules/Approvals`, migration `2026_12_23_100001`,
frontend namespace `approvals`. Switched by `APPROVALS_MODULE_ENABLED` and the per-organization module switch. While it
is off, every `/api/v1/approvals/*` route answers 404 `module_off` and the funding release works exactly as before.

Design: [PHASE2_DESIGN.md](PHASE2_DESIGN.md). Decisions: D-084 to D-093 in [DECISIONS.md](DECISIONS.md).
API docs: `documentation/frontend/api/v1/programs/approvals/` (README, templates, requests, funding-release).

## What was built and how it works

### 1. Templates (Settings → Approval templates)
A template says which action needs approval (a catalog permission, for example `funding.pay`), where it applies (the
whole organization or one program), and its ordered steps. Only one active template covers an action in a place; a
program's own template comes before the organization's.

*Example:* "Large releases" for `funding.pay`, organization-wide: step 1 "Program Manager" (role 12), step 2 "Finance
Manager" (role 13, signature on), both only when `amount > 500000`.

### 2. Steps
Each step has a name, approver roles (by id) and/or named people, and a rule: `one`, `quorum` N (2–20) or `all`.
Flow is `sequential` (a step can run "with the step before") or `parallel`. Options: checkpoint (approve or send back,
never reject), typed-name signature (stored with time and IP), "comment needed to approve", approver edits of chosen
fields (only fields the adapter allows), deadline, reminders (at most 3), escalation to a person or role after N hours.

*Example:* a quorum step "2 of the 3 board members"; a checkpoint step "Compliance looks at it" that can only approve
or send back.

### 3. Conditions
`{field, operator, value}` rules on the request's context (`eq ne gt gte lt lte in not_in`), matched `all` or `any`.
A step whose conditions fail is skipped; a field the request lacks counts as met (fail closed). No applicable step means
no approval is needed.

*Example:* a KES 300,000 release skips both steps above and is paid at once; a KES 750,000 release waits for both.

### 4. Versions and status
A changed definition saves version N+1; a request stays on the version it started with (also after deactivation).
Active/inactive status; a template with open requests cannot be deleted (`template_in_use`).

*Example:* the Finance step is removed (v3) while a request runs on v2: that request still needs the Finance Manager.

### 5. Requests: submit, approve, reject, return, resubmit, cancel, retry
`ApprovalGate::submit` opens a request. Approvers decide in their inbox. Reject and return always need a comment.
Return sends it back to the submitter, who resubmits (round + 1, same version, record re-read). The submitter can
withdraw an open request, and retry an approved request whose action failed.
Rejecting: `one` → first decision; `all` → one reject; `quorum` → once N can no longer be reached.

*Example:* Wanjiru returns "Attach the supplier quote"; Achieng attaches it and releases again, which resubmits it.

### 6. Safeguards
- No self-approval (default on, per template).
- Approvers must be active team members holding the module's view on the record. They are re-checked at decision time, and a person who lost access loses the seat (403).
- A material change voids the approval. The snapshot hash is compared at every decision and again before the action runs (409 `subject_changed`).
- Bypass roles are approved at once and audited.
- Another organization's record answers 404.
- Approvals, roles, team, delegation and audit actions cannot be templated.

### 7. Deadlines, reminders, escalation, fallback (`approvals:sweep`, every 15 minutes, one server)
The sweep:
- reminds approvers (at most 3 times);
- marks a step overdue once;
- escalates once, adding the target as an approver (audited);
- removes approvers who are no longer eligible;
- fills an empty step with its escalation target, then the owner;
- auto-completes steps that are already satisfied;
- marks an action stuck "running" for more than 30 minutes as failed.

### 8. Delegates and reassignment
`resolveDelegatesWith` (used by Delegation, Phase 9) seats a delegate "on behalf of" the approver. A delegate named
after the step started can still decide. The audit row of a delegate's decision now records `on_behalf_of_user_id` through
`AccessAudit::onBehalfOf` (integrator request; tested). `reassign()` and `POST /approvals/reassign` move open decisions to
another member.

### 9. Notifications, pending tasks, audit
- In-app and email notices for: asked, reminder, overdue, escalated, reassigned, completed, rejected, returned, voided, cancelled and action_failed.
- PendingTasks scenario `approvals.decisions` (group `manage`), linking to `dashboard.programOrg.approvalRequest::id=N`.
- 17 audit actions with old and new values (comment, signature, edits, status). Payee details are stored only as a hash.

### 10. First adapter: funding release (Q-04)
When a `funding.pay` template applies to `{amount (KES), currency, program_id}`, `POST
/programs/milestones/{id}/release-funds` answers **202** `{approval_request_id, status: 'pending_approval'}` and no money
moves. After the last approval the same release runs **once**: locked, idempotent, run as the submitter, with every
check run again (balances, the amount unchanged, the submitter still holds `funding.pay`), and audited as
`approval_funds_released`. If it fails, the request keeps its approvals (`action_status: failed`) and the submitter
retries. Card paths answer 409 `approval_required` while a template covers the release.

*Example:* Achieng releases KES 750,000 → "Sent for approval". Wanjiru approves, then Otieno signs. The money goes out
once, and the history shows "Funds released".

### 11. Frontend (tujitume-frontend)
- **Data layer:** `src/api/approvals`, `src/store/approvals`.
- **Pages** in `src/pages/dashboard/program-org/approvals/`:
  - Approval templates: list, editor with steps, conditions, quorum and escalation, versions drawer, "Move decisions".
  - Approvals inbox: "Waiting for me" and "Requests" tabs, with a decide dialog.
  - Request detail: steps round by round, approvers, decisions, signatures and a history timeline.
- **Routes and access:**
  - Routes `dashboard.programOrg.approvals`, `.approvalRequest` and `.approvalTemplates`.
  - Sidebar items gated by `module: 'approvals'` (templates also need `approvals.view`).
  - `RequireModule` guards on every page.
- **Text and help:**
  - i18n in English and Swahili, plus audit and pending-task labels in `app.json`.
  - 3 Amari sections.
- **Funding release:** the store returns `pendingApproval` on 202, and the four release buttons show "Sent for approval. The funds are released after the last approval."

## Tests

| Suite | Result |
|---|---|
| `tests/Feature/Approvals/RequestFlowTest.php` | 18 passed |
| `tests/Feature/Approvals/TemplateApiTest.php` | 7 passed (141 assertions) |
| `tests/Feature/Approvals/FundingReleaseTest.php` | 9 passed (73 assertions) |
| `tests/Feature/Approvals/SweepAndInboxTest.php` | 10 passed (97 assertions) |
| PHP 8.1 run of `tests/Feature/Approvals` | 44 passed (461 assertions) |
| `RouteRegressionTest` | 4 passed (1065 assertions) |
| Other regression runs | PendingScenarios, PendingTasks, StatusColours, ReleaseFundsPayment, Modules, PendingSinceAndBy and EngineSeams all green |
| Frontend `tests/flows/approvals.test.jsx` | 9 passed |
| Frontend fund, accessSidebar, pendingTask, cohorts, harness | 22 passed |

Frontend checks on my files:
- Clean: eslint, i18n-check (whole repo, 0 hard-coded strings), hard-coded text, currency, architecture, notification links, url-state, behavior, imports and links.
- Locale parity has no approvals issues; the remaining failures are in calendar.
- The full API suite was not run by me, because the other eight modules' files are still changing. The Approvals and regression suites above are green.

## Gate 3: changes to existing behavior (need sign-off)

All three return `null` (no change) while the module is off or no template applies.

1. `app/Http/Controllers/Program/ProgramDisbursementController.php` `releaseFunds`: after the wallet balance check, before `$transfer = null;`
   ```php
   if ($held = \App\Modules\Approvals\Adapters\FundingRelease::intercept($request, $milestone, $amountKes)) {
       return $held;
   }
   ```
2. `app/Http/Controllers/CheckoutStripeController.php` `programDisbursement`: after the Forbidden check
   ```php
   $releaseAmount = (float) ($request->percent == 100 ? $pitch->total_amount_requested : $milestone->amount);
   if ($held = \App\Modules\Approvals\Adapters\FundingRelease::holdCardRelease($user, $milestone, $releaseAmount)) {
       return $held;
   }
   ```
3. `app/Http/Controllers/Program/ProgramController.php` `release_fst_milestone`: inside the validation loop
   ```php
   $first = ProgramMilestone::where('app_id', $application->id)->orderBy('id')->first();
   if ($held = \App\Modules\Approvals\Adapters\FundingRelease::holdCardRelease(Auth::user(), $first, (float) $first->amount)) {
       return $held;
   }
   ```
4. New pending scenario `app/Service/Pending/Scenarios/Approvals/ApprovalDecisions.php` (auto-discovered; it appears in everyone's Pending tasks once the module is on).
5. Frontend: the four existing release handlers (MilestoneCard, mprv-agreement, initial-disbursement, EscrowReleaseButton) and `store/programMilestones.releaseFunds` handle 202.

## Needs a decision
- **Card releases while a template applies:** refused with 409 (D-092). The alternative is to allow card paths only below the threshold.
- **Q-16:** only Super Admin and Admin hold `approvals.*`. Confirm before rollout.
- **Return:** a return by any approver sends the request back at once (D-087). The alternative is to wait for the step's rule.

## Open items
- `src/amari/.../program-org/dealroom-fund-release.js` is 6,168 bytes, already over the 6 KB limit, and does not mention the 202. Its owner should split it. The approval behaviour is documented in my `approval-templates.js`.
- The integrator still needs to run `amari:index` and `amari:review` for `team.approvalTemplates`, `programs.approvalsInbox` and `programs.approvalRequest`.
- Only `funding.pay` waits for approval today. Library (`library.publish`) already registers a handler; other modules can connect through `ApprovalGate::handler`.
- Migration `2026_12_23_100001_create_approval_tables` has to be run on the server. Then schedule `approvals:sweep`; it is already in `app/Console/Kernel.php`.
