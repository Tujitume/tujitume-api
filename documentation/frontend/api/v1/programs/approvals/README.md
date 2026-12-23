# Approvals API v1 (approval templates, requests, decisions)

**Base URL:** `/api/v1/approvals`

The approvals module lets an organization decide **who must approve an action before it happens**: for example, a funding release over KES 500,000 goes to the Program Manager, then the Finance Manager. It is **off by default**. While it is off, every route on this page answers `404` (`errors.code: module_off`) and every flow, the funding release included, works exactly as before.

It needs `APPROVALS_MODULE_ENABLED=true`, the access engine on for the organization, and the module switched on for the organization by a Tujitume admin (Admin › Access engine), or `PROGRAM_MODULES_ALL_ORGANIZATIONS=true`.

All routes need Sanctum authentication and are for program organization accounts (user type 4): the owner and team members.

| Area | Reference |
|---|---|
| Templates: steps, approvers, quorum, conditions, versions | [Templates](templates.md) |
| Requests: my pending decisions, decide, resubmit, withdraw, retry | [Requests](requests.md) |
| The funding release adapter, and the module API other modules use | [Funding release and ApprovalGate](funding-release.md) |

## Who may do what

| Who | Can |
|---|---|
| Owner, Super Admin, Admin (`approvals.view/create/edit/delete`, Q-16) | Manage templates, see every request, move someone's open decisions |
| Anyone on the team | See their own requests and the ones they were asked to decide, decide when it is their turn, resubmit or withdraw their own |

A custom role can be given `approvals.view` to read templates and every request.

## How a request moves

```
submit ──► step 1 ──► step 2 ──► ... ──► approved ──► the action runs once (done | failed → retry)
              │  reject ───────────────► rejected
              │  return for changes ───► returned ──► resubmit (round 2, same template version)
              └  withdraw by the submitter ► cancelled
 the record's material fields change ──► voided (submit it again)
```

- **Approvers** are worked out when a step starts: holders of the step's roles and the named people who are **active team members** and hold the action's module **view** on the record (for `funding.pay`: `funding.view` on that program). They are checked again when they decide: someone who lost the role or access loses the step.
- **No self-approval** (on by default): the submitter is never an approver of their own request.
- If a step has too few people, its escalation target and then the owner fill in. If even then nobody can decide, the submit is refused with `no_approvers` and nothing is queued.

## Errors

The common envelope: `errors.code` says what happened; field messages sit under the field name.

```json
{
  "success": false,
  "message": "Say why, so the submitter knows what to do.",
  "errors": { "code": "comment_required", "comment": ["Say why, so the submitter knows what to do."] }
}
```

| `code` | Status | When |
|---|---|---|
| `module_off` | 404 | The module is off for the organization |
| `not_found` | 404 | No such template or request in your organization (another organization's record is always 404) |
| `forbidden` | 403 | You do not hold the permission (`errors.permission`) |
| `invalid` | 422 | A template field is wrong (messages under `errors.definition.steps.0.name` and so on) |
| `template_conflict` | 422 | Another template is already active for this action and scope |
| `template_in_use` | 422 | The template still has open requests (deactivate it instead) |
| `not_an_approver` | 403 | It is not your turn on this request, or you lost the role or access |
| `self_approval` | 403 | You submitted it |
| `not_pending` | 422 | The request is not waiting for decisions |
| `comment_required` | 422 | Reject and return always need a comment; approve when the step says so |
| `checkpoint_no_reject` | 422 | A checkpoint step can only approve or return |
| `signature_mismatch` | 422 | The typed name is not your account name |
| `edit_not_allowed` | 422 | The step does not let you edit that field |
| `subject_changed` | 409 | The record changed after it was submitted: the request is now void |
| `no_approvers` | 422 | Nobody can approve a step right now (`errors.step`) |
| `not_submitter`, `not_returned`, `not_open`, `not_failed` | 403 / 422 | Resubmit, withdraw and retry are the submitter's, in the right state |
| `approval_required` | 409 | A card payment path is covered by a template (it cannot wait for approvers) |

## Notifications and the Pending drawer

- Approvers get an in-app notice and an email when a decision is waiting for them, a reminder every `reminder_hours` (at most 3), one overdue notice after `due_hours`, and an escalation notice.
- The submitter hears every outcome: done, rejected, returned (with the comment), void, or the action failed.
- The Pending drawer (`GET /api/v1/pending-tasks`) lists each waiting decision as type `approvals.decision`, group `manage`, linking to `dashboard.programOrg.approvalRequest::id={id}`.
- `approvals:sweep` runs every 15 minutes: reminders, deadlines, escalation, approvers who lost access, delegates, voiding changed records, and actions stuck in `running` for 30 minutes.

## Audit

Every change is in the organization's audit log with old and new values (subject types `approval_template`, `approval_request`): `approval_template_created`, `approval_template_updated`, `approval_template_activated`, `approval_template_deactivated`, `approval_template_deleted`, `approval_submitted`, `approval_bypassed`, `approval_decided`, `approval_returned`, `approval_resubmitted`, `approval_escalated`, `approval_reassigned`, `approval_voided`, `approval_cancelled`, `approval_completed`, `approval_action_failed`, `approval_funds_released`. A payee's payment details are never stored, only a fingerprint.
