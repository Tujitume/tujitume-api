# Delegation API v1 (delegation and handover)

**Base URL:** `/api/v1/delegation`

A staff member passes some of their responsibilities to a colleague:
- **temporary** (`kind: temporary`): between a start and an end date, for example while on leave. The delegator keeps their own access. Everything returns by itself at the end date, or earlier when the delegator takes it back (**reclaim**).
- **permanent** (`kind: permanent`): a handover. When the recipient accepts, the roles and approval tasks move for good.

What can be passed on: the delegator's own **extra roles** (custom roles, or Admin), for the whole organization or only some **programs** or **cohorts**, and their **pending approval tasks**. The recipient **accepts or rejects**. Every step is in the audit log.

The module is **off by default** (`DELEGATION_MODULE_ENABLED`, then switched on per organization in Admin › Access engine). While it is off, every route answers `404` (`errors.code: module_off`), and no delegated access exists. It needs the [access engine](../access/README.md).

| Area | Reference |
|---|---|
| Create, list, accept, reject, reclaim | [Delegations](delegations.md) |

## Who can do what

| Action | Needs |
|---|---|
| See my own delegations (given and received) | any staff member (`@personal`) |
| Create a delegation, read the options | `delegation.create` (Super Admin and Admin by default; add it to a custom role such as Program Manager) |
| Accept or reject | the recipient |
| Reclaim (end early) or cancel (before an answer) | the delegator, or `delegation.delete` |
| See every delegation of the organization | `delegation.view` |

## Rules

| Rule | Error `code` | Status |
|---|---|---|
| You pass on only roles you hold yourself (your own extra role; never one delegated to you) | `not_held` | 422 |
| Only inside the scope you hold the role for (organization ⊇ programs ⊇ their cohorts) | `outside_scope` | 403 |
| Super Admin is never delegated; an Admin cannot delegate to a Super Admin | `super_admin_protected` | 403 |
| Not to yourself, not to the owner (who holds everything), not to someone whose access ended | `self_change`, `owner`, `member_ended` | 422 |
| A recipient outside your organization | `not_found` | 404 |
| A temporary delegation lasts at most 365 days and cannot start in the past | `invalid` | 422 |
| Something must be chosen: a role or the approval tasks | `nothing_to_delegate` | 422 |
| A handover keeps the kind of scope the role is held for; an organization-wide role moves whole | `invalid`, `scope_conflict` | 422 |
| At most 20 open delegations per person | `too_many` | 422 |
| Only the recipient answers, once | `not_recipient` (403), `not_pending` (422) | |
| At acceptance the delegator must still hold every role | `no_longer_held` | 422 |
| A completed handover or an ended delegation cannot be reclaimed | `not_open` | 422 |

While a temporary delegation works, the recipient's access is checked again on every request: if the delegator loses the role, leaves the organization, or the module is switched off, the delegated access stops at once.

## Approval tasks

With `include_approvals: true`:
- **temporary**: while it works, the recipient may decide the delegator's approvals in its scope (the approvals module records them "on behalf of" the delegator, see [Governance](../governance/README.md));
- **permanent**: the chosen tasks (`approval_request_ids`, or all of them in its scope) move to the recipient on acceptance.

## The clock

A scheduled sweep (`delegation:sweep`, every five minutes, safe to run twice) starts accepted delegations at their start date, ends them at their end date (`expired`), expires requests nobody answered (a temporary one at its end date, a handover after 14 days) and ends delegations whose delegator or recipient left (`ended`). Access does not wait for the sweep: it follows the dates exactly.

## Statuses

| `status` | Meaning |
|---|---|
| `pending` | Waiting for the recipient |
| `active` | Accepted. A temporary one works between `starts_at` and `ends_at` (`effective: true`) |
| `rejected` | The recipient said no |
| `cancelled` | The delegator withdrew it before an answer |
| `expired` | Ended by its end date, or never answered (`end_reason: not_answered`) |
| `reclaimed` | Ended early |
| `completed` | Handover done |
| `ended` | One of the two people left the organization |

## Notifications

In-app (link `dashboard.programOrg.delegations`): the recipient on a new request (also by email), at the start, on reclaim and at the end; the delegator on accept, reject, expiry. A waiting request also appears in the Pending drawer (`delegation.request`).

## Audit actions

`delegation_created`, `delegation_accepted`, `delegation_rejected`, `delegation_cancelled`, `delegation_started`, `delegation_expired`, `delegation_reclaimed`, `delegation_completed`, `delegation_ended` (subject `delegation`). A handover also writes `role_given` and `role_taken` for the two people, with `via: handover #<id>`.
