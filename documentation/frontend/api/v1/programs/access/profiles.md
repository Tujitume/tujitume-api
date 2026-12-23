## Profiles: biography, expertise and role profile fields

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/access/roles/{role}/profile-fields` | `roles.view` |
| POST | `/access/roles/{role}/profile-fields` | `roles.edit` |
| PUT | `/access/roles/{role}/profile-fields/order` | `roles.edit` |
| PATCH | `/access/roles/{role}/profile-fields/{field}` | `roles.edit` |
| DELETE | `/access/roles/{role}/profile-fields/{field}` | `roles.edit` |
| GET | `/access/me/profile` | Any active member, or the owner |
| PATCH | `/access/me/profile` | Any active member, or the owner |
| GET | `/access/members/{user}/profile` | `team.view` |
| PATCH | `/access/members/{user}/profile` | `team.edit` |

Every member has a short profile in their organization: a **biography**, **expertise** tags, and the **profile fields** of the roles they hold. A role (system or custom) can ask its holders for extra fields, for example a Trainer role asking for "Topics". For system roles (Admin, Editor...) the fields are the organization's own: another organization does not see them.

A required field that is still empty never blocks anything. It is only listed in `to_complete`, so the app can show "1 field to complete".

**Example.** The owner adds a required list field "Topics" to the Trainer role. Otieno holds Trainer, so his profile shows `to_complete: [{ "role_name": "Trainer", "label": "Topics" }]`. He opens Settings and sends `PATCH /access/me/profile` with `{"fields":[{"role_id":6,"key":"topics","value":["Bookkeeping","Pricing"]}]}`. His profile is now complete.

### The profile field object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `key` | string | Made from the label when the field is created (`Topics` → `topics`). It never changes |
| `label` | string | At most 120 characters |
| `type` | string | `text` (one line, at most 500 characters), `long_text` (at most 5,000), `list` (up to 30 items of at most 120 characters), `select` (one of `options`) |
| `options` | array | The choices of a `select` field (up to 30). Empty for the other types |
| `required` | boolean | Listed in `to_complete` while empty |
| `sort` | integer | Order in the profile |

### GET /access/roles/{role}/profile-fields

`{ "items": [field, ...] }` in their order. A role of another organization answers `404`.

### POST /access/roles/{role}/profile-fields

| Parameter | Type | Rules |
|---|---|---|
| `label` | string | Required, at most 120 characters |
| `type` | string | Required: `text`, `long_text`, `list` or `select` |
| `options` | array | Required for `select`: at least one choice. Duplicates and empty lines are dropped |
| `required` | boolean | Default `false` |
| `key` | string | Optional, at most 60 characters; made from the label when left out |
| `sort` | integer | Optional; new fields go last |

Returns `201` with the field. Audited as `profile_field_created`.

| Error `code` | Status | When |
|---|---|---|
| `key_taken` | 422 | The role already has a field with this key |
| `limit` | 422 | The role already has 20 fields |
| `invalid` | 422 | Missing label, unknown type, or a `select` without choices |
| `super_admin_protected` | 403 | Changing the Super Admin role's fields without being the owner or a Super Admin |

### PATCH /access/roles/{role}/profile-fields/{field}

Any of `label`, `type`, `options`, `required`. The `key` cannot change (`422`). Audited as `profile_field_updated` with the old and new values.

### PUT /access/roles/{role}/profile-fields/order

`{ "ids": [2, 1, 3] }`: every field of the role, once, in the new order. Returns `{ "items": [field, ...] }`.

### DELETE /access/roles/{role}/profile-fields/{field}

Removes the field. People's answers are kept but hidden; they come back if a field with the same key is added again. Audited as `profile_field_deleted`.

### The profile details

`GET /access/me/profile`, `GET /access/members/{user}/profile` and both `PATCH` routes return these fields (the member route also returns the [structure fields](structure.md#get-accessmembersuserprofile)):

```json
{
  "user_id": 8,
  "biography": "Agronomist. Trains farmer groups on record keeping.",
  "expertise": ["Agri finance", "Mentoring"],
  "role_fields": [
    {
      "role": { "id": 6, "key": "trainer", "name": "Trainer", "is_system": false },
      "fields": [
        { "id": 1, "key": "topics", "label": "Topics", "type": "list", "options": [], "required": true, "sort": 0, "value": [], "missing": true },
        { "id": 2, "key": "region", "label": "Region", "type": "select", "options": ["Nairobi", "Mombasa"], "required": false, "sort": 1, "value": "Nairobi", "missing": false }
      ]
    }
  ],
  "to_complete": [{ "role_id": 6, "role_name": "Trainer", "key": "topics", "label": "Topics" }],
  "profile_complete": false
}
```

`role_fields` lists only the roles that have fields: the person's base role (the owner counts as Super Admin) and their active extra roles. `value` is an array for `list` fields, otherwise a string or `null`.

### PATCH /access/me/profile and PATCH /access/members/{user}/profile

Send only what changes:

| Parameter | Type | Rules |
|---|---|---|
| `biography` | string\|null | At most 2,000 characters. `null` or empty clears it |
| `expertise` | array\|null | Up to 20 tags of at most 60 characters. Duplicates (any case) are dropped |
| `fields` | array | `[{ "role_id": 6, "key": "topics", "value": [...] }]`. Only fields of roles the person holds. An empty value clears the answer |

The member route also takes the structure fields (department, job title...) in the same request. A change by someone else is audited as `profile_updated` (biography shortened, field answers as "Role: Label") and the member is told. A change to your own profile is audited but nobody is notified.

| Error `code` | Status | When |
|---|---|---|
| `invalid` | 422 | A value too long, a choice that is not in `options`, a field the person does not have (message under `fields.{index}.value` or `fields.{index}.key`) |
| `forbidden` | 403 | `PATCH /access/members/{user}/profile` without `team.edit`; `/access/me/profile` for a member who has left |
| `not_found` | 404 | A member of another organization, or one who has left |

### The Team list

While the engine is on, the `access` object of each row of `GET /api/v1/organizations/team-members` also has:

```json
"profile": { "biography": "Agronomist. Trains farmer groups…", "expertise": ["Agri finance", "Mentoring"], "to_complete": 1 }
```

`biography` is cut at 140 characters, `expertise` lists the first 5 tags and `to_complete` counts the required fields still empty.
