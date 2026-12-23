# Governance API v1 (audit and governance)

**Base URL:** `/api/v1/governance` (and the audit log, `/api/v1/organizations/audit-logs`)

The organization's audit log, made stronger: who an action was done **for** (acting on behalf of, through a [delegation](../delegation/README.md)), the **session** and **device** of each entry, an **audit report** with more filters whose exports are themselves recorded, a configurable **retention**, entries that **cannot be changed**, and a **coverage** check of the named actions.

The module is **off by default** (`GOVERNANCE_MODULE_ENABLED`, then switched on per organization in Admin › Access engine). While it is off, the routes below answer `404` (`errors.code: module_off`) and the audit log answers exactly as before. It needs the [access engine](../access/README.md). Impersonation is not built: the only "acting for" is through delegation.

| Area | Reference |
|---|---|
| Retention, purge runs, coverage | [Retention and coverage](retention.md) |
| The audit report and its export | [Audit report](audit-report.md) |

## Permissions

| Route | Needs |
|---|---|
| `GET /governance/settings`, `GET /governance/coverage`, `GET /governance/purge-runs` | `audit.view` |
| `PATCH /governance/settings` | `settings.edit` and `audit.view` (Super Admin and Admin) |
| `GET /organizations/audit-logs` | `audit.view`; with `export=1`, `audit.export` |

## What every entry records

| Field | Meaning |
|---|---|
| `actor_user_id`, `actor_name`, `actor_role` | Who did it |
| `on_behalf_of_user_id` | Who it was done for: a delegate deciding for the person who delegated (null otherwise) |
| `ip`, `user_agent` | Where from; the report shows the device as "Chrome 120 on Windows" |
| `session_id` | `token:<id>` (the id of the sign-in token, never the token) or `web:<hash>` |
| `changes` | `{ field: { old, new } }` |

Modules record work done for someone else by wrapping it in `AccessAudit::onBehalfOf($userId, fn () => ...)`: every entry written inside gets `on_behalf_of_user_id`.

## Protection and retention

- With the module on, an entry cannot be changed or deleted by the application (`AuditProtected`), except by the retention purge.
- Entries are kept **7 years** by default (Q-06). An organization can choose 1 to 10 years; choosing fewer years needs `confirm: true`.
- The purge (`governance:purge-audit`, daily at 03:30) deletes entries older than the setting, at most once a day per organization, and records its run (a purge run, and an `audit_purged` entry when it deleted something). It never runs for an organization with the module off.

## Audit actions

`retention_changed`, `audit_exported`, `audit_purged`.
