## Trainers: list, profile, add, invite, edit, remove, export

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/trainers?kind=&status=&topic=&program_id=&q=&page=&per_page=` | `providers.view` |
| GET | `/trainers/{trainer}` | `providers.view` |
| GET | `/trainers/candidates?kind=internal\|external&q=` | `providers.create` |
| POST | `/trainers` | `providers.create` |
| POST | `/trainers/invite` | `providers.invite` |
| POST | `/trainers/{trainer}/resend-invite` | `providers.invite` |
| PATCH | `/trainers/{trainer}` | `providers.edit` |
| DELETE | `/trainers/{trainer}` | `providers.delete` |
| GET | `/trainers/export` (CSV, same filters) | `providers.export` |

Changes are limited to 30 a minute per person.

### The trainer object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `kind` | string | `internal` (team member) or `external` (service provider account) |
| `status` | string | `invited`, `active`, `inactive`, `declined` |
| `user_id` | integer\|null | The account; `null` while an invitation waits for someone without an account |
| `name`, `email`, `image` | string | From the account, else the invitation |
| `headline` | string\|null | At most 160 characters |
| `bio` | string\|null | At most 5,000 characters |
| `timezone` | string | An IANA zone (`Africa/Nairobi`); defaults to the organization's |
| `expertise`, `topics` | string[] | Expertise areas and training topics (each at most 80 characters, duplicates removed) |
| `invitation` | object\|null | While invited: `{ email, expires_at, expired }`. The token is never sent to the browser. |
| `accepted_at`, `created_at`, `updated_at` | date | |

The list adds `programs` (`[{id, title}]`), `assignments_count`, `open_deliverables`, `rating_count` and `average_rating` (`null` below 3 ratings). The profile adds `roles` (an internal trainer's roles, read only), `assignments`, `availability` and `can` (`edit`, `delete`, `assign`, `invite`, `contracts`) so the page can hide buttons.

### GET /trainers

```json
{
  "success": true,
  "message": "Trainers.",
  "data": {
    "items": [
      {
        "id": 3, "kind": "external", "status": "active", "user_id": 41, "name": "Wanjiru Mwangi", "email": "wanjiru@example.com",
        "image": null, "headline": "Digital marketing", "bio": "I teach small shops to sell online.", "timezone": "Africa/Nairobi",
        "expertise": ["Marketing"], "topics": ["Branding", "Social media"], "invitation": null,
        "accepted_at": "23/12/2026 09:12:40", "created_at": "22/12/2026 16:02:11", "updated_at": "23/12/2026 09:12:40",
        "programs": [{ "id": 12, "title": "Youth Agri Fund" }], "assignments_count": 1, "open_deliverables": 1,
        "rating_count": 4, "average_rating": 4.25
      }
    ],
    "total": 1, "page": 1, "per_page": 25,
    "stats": { "total": 5, "internal": 3, "external": 2, "active": 4, "invited": 1 },
    "topics": ["Branding", "Record keeping", "Social media"]
  }
}
```

`topic` matches a topic or expertise exactly (case ignored); `q` searches name, email and headline; `program_id` keeps trainers assigned to that program.

### POST /trainers (a team member or a linked provider)

| Parameter | Type | Rules |
|---|---|---|
| `kind` | string | Required: `internal` or `external` |
| `user_id` | integer | Required. Internal: an active team member or the owner. External: a service provider already in your provider list (`GET /organizations/providers`). Use `GET /trainers/candidates` to list them. |
| `headline`, `bio`, `timezone`, `expertise`, `topics` | | Optional, as in the object |

```http
POST /api/v1/trainers
{ "kind": "internal", "user_id": 17, "headline": "Agribusiness coach", "expertise": ["Dairy"], "topics": ["Record keeping"] }
```

Answers `201` with the trainer. The person is told in the app. Adding someone who was removed brings their record back with its history.

### POST /trainers/invite (an external trainer by email)

| Parameter | Type | Rules |
|---|---|---|
| `email` | string | Required, an email |
| `name` | string | Optional, shown until they accept |
| `headline`, `bio`, `timezone`, `expertise`, `topics` | | Optional |

If the email has a service provider account, they get an in-app notice and an email; otherwise the email asks them to create a service provider account with that address. The link opens their trainer page and works for 14 days. Inviting the same email again (or `resend-invite`) sends a new link. They accept on their side ([My trainer work](my-trainer.md)).

### PATCH /trainers/{trainer}

Any of `headline`, `bio`, `timezone`, `expertise`, `topics` (a list replaces the old one), and `status`: `active` or `inactive` (only an accepted trainer).

### DELETE /trainers/{trainer}

Removes the trainer: their assignments end, the record and its history (deliverables, contracts, ratings) are kept for reports, their account and their place in the provider list are untouched. `{ "id": 3 }`.

### GET /trainers/export

A CSV with Name, Email, Kind, Status, Headline, Expertise, Topics, Programs, Open deliverables, Ratings, Average rating. No contract amounts. Audited as `trainers_exported`.

### Errors

| `code` | Status | When |
|---|---|---|
| `not_a_member` | 422 | An internal trainer must be an active team member |
| `not_a_provider` | 422 | An external trainer must be a service provider (in your provider list, or the invited email's account) |
| `already_trainer` | 422 | This person is already one of your trainers |
| `not_invited` | 422 | `resend-invite` on a trainer who is not invited |
| `not_active` | 422 | `status` on a trainer who has not accepted |

### Audit

`trainer_added`, `trainer_invited`, `trainer_updated` (old and new values; a long biography is shown as "changed"), `trainer_removed`, `trainers_exported`, `trainer_invite_accepted`, `trainer_invite_declined`. Subject type `trainer`.

**Example.** `GET /trainers/candidates?kind=external` lists Otieno, a provider you added last month. `POST /trainers { "kind": "external", "user_id": 41 }` makes him a trainer at once (he is already linked). For someone new, `POST /trainers/invite { "email": "wanjiru@example.com", "name": "Wanjiru" }`: the list shows her as `invited` until she accepts.
