## My trainer work (the trainer's own side) and participants' ratings

For external trainers (service provider accounts) and internal trainers (team members). Only the platform switch is checked at the route; each answer shows only your own records in organizations where the module is on. An internal trainer whose membership ended sees nothing more. Another person's record answers `404`.

| Method | Endpoint | Who |
|---|---|---|
| GET | `/my/trainer` | Anyone signed in: their trainer records and waiting invitations |
| POST | `/my/trainer/invitations/accept` | A service provider account |
| POST | `/my/trainer/invitations/{trainer}/decline` | The invited person |
| GET | `/my/trainer/{trainer}` | The trainer |
| PATCH | `/my/trainer/{trainer}` | The trainer |
| PUT | `/my/trainer/{trainer}/availability` | The trainer |
| GET | `/my/trainer/{trainer}/deliverables` | The trainer |
| POST | `/my/trainer/{trainer}/deliverables/{deliverable}/submit` | The trainer |
| GET | `/my/trainer/{trainer}/deliverables/{deliverable}/download` | The trainer |
| GET | `/my/trainer/{trainer}/contracts` | The trainer |
| GET | `/my/trainer/{trainer}/contracts/{contract}/download` | The trainer |
| GET | `/my/trainer/{trainer}/materials/{material}/download` | The trainer |
| GET | `/my/trainer-ratings`, `/my/trainer-ratings?session_id=` | A participant |
| POST | `/my/trainer-ratings` | A participant who attended |

### GET /my/trainer

```json
{
  "success": true,
  "message": "Your trainer work.",
  "data": {
    "items": [
      { "id": 3, "kind": "external", "status": "active", "name": "Wanjiru Mwangi", "headline": "Digital marketing", "...": "the trainer object",
        "organization": { "id": 7, "name": "Kilimo Trust" }, "assignments_count": 1, "open_deliverables": 1 }
    ],
    "invitations": [
      { "id": 9, "organization": { "id": 8, "name": "Biashara Hub" }, "invited_by": "Amina Odhiambo", "headline": null,
        "expires_at": "06/01/2027 10:00:00", "expired": false }
    ]
  }
}
```

An invitation shows here when it was sent to your account or to your account's email.

### POST /my/trainer/invitations/accept

`{ "token": "<from the email link ?invite=>" }` or `{ "trainer_id": 9 }` (an invitation shown in your list). You must be signed in with a **service provider** account (`not_a_provider` otherwise). You are added to the organization's provider list, and you keep offering your services. Expired: `invite_expired` (422); used or unknown: `404`.

### GET /my/trainer/{trainer}

The trainer object plus `organization`, `assignments`, `availability`, `sessions` (with attendance counts), `materials`, `performance` (no comments) and `uploads_on`.

`PATCH` takes `headline`, `bio`, `timezone`, `expertise`, `topics`. `PUT .../availability` works as on the [staff side](work.md#availability).

### Deliverables

`GET .../deliverables` lists yours, returned and pending first, with `review.comment` when sent back. Submit:

| Parameter | Type | Rules |
|---|---|---|
| `submission_url` | string | An `http(s)` link |
| `submission_note` | string | At most 5,000 characters |
| `file` | file | Multipart; documents, slides, spreadsheets, images, zip; refused with `uploads_off` until the virus scanner is set up |

At least one is required. A deliverable already submitted or accepted: `already_submitted` (422).

### Contracts

`GET .../contracts` lists your contracts that are not drafts: title, fee, currency, basis, period, status, document. Staff notes are not shown.

### Ratings (participants)

`GET /my/trainer-ratings?session_id=51` gives the session and its trainers you can rate, with your rating if you already gave one:

```json
{
  "session": { "id": 51, "title": "Bookkeeping basics", "starts_at": "20/01/2027 07:00:00", "ends_at": "20/01/2027 09:00:00" },
  "trainers": [ { "id": 3, "name": "Wanjiru Mwangi", "headline": "Digital marketing", "image": null, "my_rating": null } ]
}
```

`POST /my/trainer-ratings { "session_id": 51, "trainer_id": 3, "rating": 5, "comment": "Clear examples." }` answers `201` (or `200` when it changes your earlier rating). Without a `session_id`, `GET` lists your own ratings.

| `code` | Status | When |
|---|---|---|
| `not_attended` | 403 | You were not marked present or late at the session |
| `not_facilitator` | 422 | That trainer did not facilitate the session |
| `self_rating` | 422 | A trainer rating themselves |
| `not_found` | 404 | Unknown session or trainer, or the module is off there |

Staff see the count, and from 3 ratings up the average and the comments, never who wrote them.

**Example.** Wanjiru opens the link in her invitation email, signs in with her service provider account and accepts. Her dashboard's **Trainer work** page shows *Kilimo Trust*: one program, the session on 20 January and "Session report" due on the 24th. She submits the report link; when it is sent back she reads the comment, adds the attendance list and submits again.
