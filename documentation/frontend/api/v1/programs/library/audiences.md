## Audiences

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/library/audience-options?type=&q=` | `library.assign` |
| GET | `/library/items/{item}/audiences` | `library.view` |
| POST | `/library/items/{item}/audiences` | `library.assign` |
| POST | `/library/items/share` | `library.assign` (on every item) |
| DELETE | `/library/items/{item}/audiences/{audience}` | `library.assign` |
| POST | `/library/items/{item}/revoke` | `library.assign` |

An audience says who an item is for. Who it reaches is worked out **when the item is read**, from the live records: a
person who leaves a cohort, loses a role or is offboarded stops seeing the item at once, and a new cohort member sees it
at once.

| `type` | `target_id` | Reaches |
|---|---|---|
| `organization` | none | The owner and active team members (staff) |
| `cohort` | a cohort | Its current members |
| `participants` | a program, or none for every program | Accepted participants: an application `approved`, `awarded`, `in_monitoring` or `completed` |
| `coaches` | a program, or none | Business Coaches who accepted a round of the program |
| `trainers` | none | The organization's active trainers (Trainers module) |
| `role` | an access role | Active members holding it, as base or extra role (evaluators, M&E officers, any custom role, a system role) |
| `user` | a person | That person. They must work with your organization (staff, applicant, coach, trainer, provider, cohort member) |

A person whose access was revoked has an `exclude` audience: they do not see the item, whatever other audience reaches them.

### The audience object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `type`, `target_id` | | As above |
| `target_name` | string\|null | The cohort, program, role or person's name |
| `effect` | string | `include`, or `exclude` (revoked) |
| `people` | integer | In the list: how many people it reaches now (without the revoked) |

### GET /library/audience-options

For the picker. `type=cohort` lists your cohorts (`sub`: the program), `participants` and `coaches` your programs, `role`
the system and custom roles (`sub`: `system` or `custom`), `user` people who work with you whose name or email matches `q`
(at least 2 characters; `sub`: `staff`, `participant`, `coach`, `provider`). Returns `{ items: [{ id, name, sub }] }`.

### POST /library/items/{item}/audiences

```http
POST /api/v1/library/items/41/audiences
{ "audiences": [{ "type": "cohort", "target_id": 3 }, { "type": "coaches", "target_id": 12 }, { "type": "user", "target_id": 88 }] }
```

Returns `201` with `{ added: [audience, ...] }` (an audience already there is not added twice; then `200`). When the item
is live, the people newly reached are told. Sharing again with a person whose access was revoked gives it back. Refused
while the item waits for approval (`pending_approval`).

On a `published` or `scheduled` item covered by an approval template for `library.publish` (D-081), new audiences wait
for approval: `202` with `{ added: [], pending_change }` and the message `Sent for approval. They get access once it is
approved.`. They are added (and told) when it is approved; rejected or returned, nothing is added. One change waits per
item at a time (`change_pending`).

### POST /library/items/share

Shares many items with the same people at once: `{ item_ids: [41, 42, 43], audiences: [...] }`. All or nothing: if one
item is not yours or not allowed, or one already has a change waiting for approval, nothing is shared. Returns
`{ items: [{ item_id, added, pending_approval }] }` (`pending_approval`: on that published item the new people wait for
approval, D-081).

### DELETE /library/items/{item}/audiences/{audience}

Takes that audience away (audited as `library_access_revoked`). Always allowed, also while the item waits for approval:
the approval is then void (the approver saw another audience) and the item goes back to draft.

Deleting an `exclude` audience (a revoked person) gives that person their access back (audited as `library_shared`;
message `Access given back.`). That widens the audience, so it is refused while the item waits for approval
(`pending_approval`), and on a published item covered by an approval template it waits for approval itself (D-081):
`202` with `{ id, pending_change }`. Taking access away (deleting an `include` audience, revoking a person) never waits.

### POST /library/items/{item}/revoke

`{ user_id }`: this person loses access to the item, whatever audience reaches them. Returns the `exclude` audience.

| Status | `code` | When |
|---|---|---|
| 404 | `not_found` | The cohort, program or role is not your organization's |
| 422 | `unknown_person` | The person does not work with your organization |
| 422 | `invalid` | Unknown type, or a cohort, role or person without `target_id` |

### Worked example

Amina runs onboarding. She shares *Bookkeeping basics* with cohort *Nakuru 2027* and with the role *Trainer*. On Monday
Peter joins the cohort: he sees it in his library straight away. On Wednesday Peter leaves the cohort: the item is gone from
his library, with no one touching the item. Joyce, a trainer who should not see it, is revoked by name
(`POST /revoke { user_id: 61 }`); every other trainer still sees it.
