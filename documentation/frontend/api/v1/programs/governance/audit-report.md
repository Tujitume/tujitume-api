# Audit report

The report is the organization's audit log, `GET /api/v1/organizations/audit-logs` (the list contract: `page`, `per_page`, `search`, `filters`, `sort`, `export`). With the governance module on, it gains:

| Filter | Type | Meaning |
|---|---|---|
| `filters[module][]` | options | `records`, `sessions`, `access`, `approvals`, `cohorts`, `calendar`, `trainers`, `library`, `groups`, `surveys`, `delegation`, `governance`, `files`, `other` |
| `filters[on_behalf_of][]` | person | Entries done for this person |

The page's own filters still work: `filters[when]=2026-01-01~2026-12-31` (period), `filters[action][]=...`, `filters[actor][]=<user id>` (person), `filters[subject][]=...`. All filters appear in `data.filter_schema`.

Each row gains:

| Field | Type | Notes |
|---|---|---|
| `module` | string | The module of its action |
| `on_behalf_of_user_id` | integer or null | |
| `on_behalf_of_name` | string or null | |
| `session_id` | string or null | `token:<id>` or `web:<hash>` |
| `device` | string or null | From the user agent: "Chrome 120 on Windows" |

## Export

`export=1` returns every matching row (or `export=1&page=N` block by block); the app builds the CSV or Excel file. It needs `audit.export`. With the module on, each export is recorded once (on its first block) as `audit_exported`, with the number of rows, the filters and the search.

```http
GET /api/v1/organizations/audit-logs?export=1&filters[module][]=delegation&filters[when]=2026-12-01~2026-12-31
```

```json
{
  "success": true,
  "message": "Audit log retrieved",
  "data": {
    "items": [
      {
        "id": 9120,
        "created_at": "23/12/2026 10:14:02",
        "actor_user_id": 52,
        "actor_name": "Brian Mwangi",
        "actor_role": "viewer",
        "action": "delegation_accepted",
        "subject_type": "delegation",
        "subject_id": 7,
        "subject_label": "Delegation: Amina Otieno → Brian Mwangi",
        "changes": { "status": { "old": "pending", "new": "active" } },
        "ip": "197.248.10.4",
        "module": "delegation",
        "on_behalf_of_user_id": null,
        "on_behalf_of_name": null,
        "session_id": "token:5531",
        "device": "Chrome 120 on Windows"
      }
    ],
    "filter_schema": [{ "key": "module", "type": "options", "label": "governance:filters.module", "options": [{ "value": "delegation", "label": "governance:modules.delegation", "count": 4 }] }],
    "stats": { "total": 9121, "last_7_days": 310, "people": 14, "deleted": 22 },
    "export_truncated": false
  }
}
```

## Example

An auditor wants every delegation and handover in December, and what Brian did for Amina. On the Audit trail page they choose **Module: Delegation** and **When: December**, then **Export › Excel**. Then **Acting for: Amina Otieno** shows the approvals Brian decided for her. Both exports appear in the log as `audit_exported`.
