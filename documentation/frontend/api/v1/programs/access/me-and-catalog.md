## Me and catalog

| Method | Endpoint | Who |
|---|---|---|
| GET | `/access/me` | Anyone in the organization |
| GET | `/access/catalog` | People who can view roles (`roles.view`) or give them (`team.assign`) |

### GET /access/me

The person's own access, to decide what to show. Read it again after an `AccessChanged` event.

**Returns**

| Field | Type | Description |
|---|---|---|
| `enabled` | boolean | `true` while the engine is on for the organization |
| `version` | integer | Goes up on every change to the person's access |
| `owner` | boolean | The organization's owner (holds everything) |
| `base_role` | string | `owner`, `super_admin`, `editor`, `viewer` or `business_coach` |
| `roles` | string[] | System role keys, and `custom:{id}` for custom roles |
| `permissions` | object | `permission` → where it reaches: any of `organization`, `programs`, `cohorts`, `assigned`, `own` |
| `programs` | object | `permission` → program ids, only for permissions given for some programs (not organization-wide) |
| `cohorts` | object | `permission` → cohort ids, only for permissions given for some cohorts ([Cohort Management](../cohorts/README.md) on; empty while it is off) |
| `modules` | string[] | The program expansion modules switched on for the organization: any of `approvals`, `cohorts`, `calendar`, `trainers`, `library`, `groups`, `surveys`, `delegation`, `governance` |

```json
{
  "success": true,
  "message": "Your access.",
  "data": {
    "enabled": true,
    "version": 1,
    "owner": false,
    "base_role": "editor",
    "roles": ["editor", "custom:6"],
    "permissions": {
      "applications.view": ["organization"],
      "programs.edit": ["organization"],
      "funding.pay": ["programs"],
      "funding.view": ["organization"]
    },
    "programs": {
      "funding.pay": [12]
    },
    "cohorts": {},
    "modules": ["library", "surveys"]
  }
}
```

**Example.** To show the *Pay* button on program 12: `permissions["funding.pay"]` contains `organization`, or `programs["funding.pay"]` contains `12`. While the engine is off, `enabled` is `false` and `permissions` and `programs` are empty: use the old role checks.

### GET /access/catalog

Everything a role can contain, to build the role editor.

| Field | Description |
|---|---|
| `modules[]` | `key`, its `actions`, `built` (false: the module comes in a later phase), `program_module` (can be limited to some programs) |
| `actions` | All actions, in display order |
| `money_actions` | `pay`, `deposit`, `transfer`, `withdraw`: show them with a warning |
| `scopes` | `organization`, `assignment`, `assigned`, `own` |
| `requires` | `permission` → the permissions it needs too. For example, `funding.pay` needs `funding.view`, and `team.assign` needs `roles.view` |
| `permission_count` | 130 |
| `unit_kinds` | `department`, `division`, `office` |

```json
{
  "success": true,
  "message": "Access catalog.",
  "data": {
    "modules": [
      { "key": "programs", "actions": ["view", "create", "edit", "delete", "export", "publish"], "built": true, "program_module": true },
      { "key": "rounds", "actions": ["view", "create", "edit", "delete", "assign", "publish"], "built": true, "program_module": true }
    ],
    "actions": ["view", "create", "edit", "delete", "approve", "reject", "export", "invite", "assign", "publish", "score", "pay", "deposit", "transfer", "withdraw"],
    "money_actions": ["pay", "deposit", "transfer", "withdraw"],
    "scopes": ["organization", "assignment", "assigned", "own"],
    "requires": { "funding.pay": ["funding.view"], "team.assign": ["team.view", "roles.view"] },
    "permission_count": 130,
    "unit_kinds": ["department", "division", "office"]
  }
}
```

### GET /program-modules/me

Which program expansion modules are on, for **anyone signed in** (participants, Business Coaches and trainers too). Use
it to show the Library, Surveys or Groups pages in their dashboards. This route works even while the access engine is
off; it then returns empty lists.

| Field | Description |
|---|---|
| `platform` | Modules on somewhere on Tujitume: show the person's "shared with me" pages for these |
| `organization` | Modules on for the person's own organization (team members): show its staff pages |

```json
{ "success": true, "message": "Modules.", "data": { "platform": ["library", "surveys"], "organization": ["library"] } }
```

A module is on for an organization when its server switch is on (`config/program_modules.php`), the access engine is
on for the organization, and a Tujitume admin switched the module on for it (Admin › Access engine). While a module is
off, its routes answer `404` with `errors.code: "module_off"`.

