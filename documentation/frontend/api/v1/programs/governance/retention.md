# Retention and coverage

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/governance/settings` | `audit.view` |
| PATCH | `/governance/settings` | `settings.edit` and `audit.view` |
| GET | `/governance/purge-runs` | `audit.view` |
| GET | `/governance/coverage` | `audit.view` |

## GET /governance/settings

```json
{
  "success": true,
  "message": "Governance settings.",
  "data": {
    "audit_retention_years": 7,
    "default_years": 7,
    "min_years": 1,
    "max_years": 10,
    "is_default": true,
    "kept_since": "23/12/2019 10:15:00",
    "entries_editable": false,
    "updated_at": null,
    "last_purge": { "id": 31, "run_on": "2026-12-23", "retention_years": 7, "cutoff": "23/12/2019 03:30:00", "deleted": 120, "finished_at": "23/12/2026 03:30:04" }
  }
}
```

## PATCH /governance/settings

| Parameter | Type | Rules |
|---|---|---|
| `audit_retention_years` | integer | Required, 1 to 10 |
| `confirm` | boolean | Required (`true`) when the new value is shorter than the current one |

```http
PATCH /api/v1/governance/settings
{ "audit_retention_years": 10 }
```

Answers the settings. The change is audited (`retention_changed`, `audit_retention_years: { old: 7, new: 10 }`).

| `code` | Status | When |
|---|---|---|
| `confirm_required` | 422 | A shorter retention without `confirm: true` |
| `invalid` | 422 | Outside 1 to 10 (also a validation error on `audit_retention_years`) |
| `forbidden` | 403 | Missing `settings.edit` or `audit.view` |
| `module_off` | 404 | The module is off |

## GET /governance/purge-runs

The last 60 runs: `{ items: [{ id, run_on, retention_years, cutoff, deleted, finished_at }] }`.

## GET /governance/coverage

Which named audit actions exist per module, and whether each event the guide lists is recorded.

```json
{
  "success": true,
  "message": "Audit coverage.",
  "data": {
    "modules": [
      { "module": "access", "actions": ["offboarded", "role_given", "role_taken", "..."], "count": 17 },
      { "module": "delegation", "actions": ["delegation_accepted", "delegation_created", "..."], "count": 9 }
    ],
    "events": [
      { "key": "role_changes", "status": "covered", "actions": ["role_created", "role_given", "..."], "needs": ["role_created", "..."] },
      { "key": "approval_decisions", "status": "covered", "actions": ["approval_decided"], "needs": ["approval_"] },
      { "key": "survey_publication", "status": "missing", "actions": [], "needs": ["survey_publish"] }
    ],
    "total_actions": 84,
    "covered": 12,
    "events_total": 13
  }
}
```

`status` is `covered` (every need matched), `partial` or `missing`. A need ending in `_` is a name start (`approval_` matches `approval_decided`).

## Example

The board asks to keep audit records for 10 years. A Super Admin sends `PATCH /governance/settings` with `audit_retention_years: 10`. From the next night, the purge keeps everything younger than 10 years; the change itself is in the audit log with the old and new value.
