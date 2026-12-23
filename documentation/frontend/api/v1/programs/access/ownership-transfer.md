## Ownership transfer

| Method | Endpoint | Who |
|---|---|---|
| GET | `/access/ownership-transfer` | The owner, the receiver, Super Admins |
| POST | `/access/ownership-transfer` | The owner |
| POST | `/access/ownership-transfer/{transfer}/confirm` | The owner |
| POST | `/access/ownership-transfer/{transfer}/accept` | The receiver |
| DELETE | `/access/ownership-transfer/{transfer}` | The owner (cancel) or the receiver (decline) |

There are three steps:
1. **Start.** The owner names an active Super Admin and enters their password. A 6-digit code is emailed to the owner.
2. **Confirm.** The owner enters the code. It lasts 15 minutes and allows 5 tries. The receiver is told by email and notification.
3. **Accept.** The receiver accepts within 7 days.

On accept, in one step, these move to the receiver:
- the organization;
- its plan;
- its organization verification;
- its look and settings (theme, logo, colors, currency, time zone, date format, languages);
- the programs the owner created, and their applications' money side;
- pending service proposals for those programs.

The old owner stays a Super Admin. Personal money and personal verification stay with each person.

One transfer can be open per organization. Starting and entering the code are limited to 5 tries every 10 minutes.

### The transfer object

| Field | Description |
|---|---|
| `id` | |
| `status` | `awaiting_code`, `awaiting_acceptance`, `accepted`, `cancelled`, `expired` |
| `from_user`, `to_user` | `{ id, name }` |
| `code_expires_at` | While `awaiting_code` |
| `confirmed_at`, `expires_at` | The receiver must accept before `expires_at` |
| `decided_at` | When it was accepted, cancelled or expired |
| `can_confirm`, `can_accept`, `can_cancel` | What the person reading it may do now |

### GET /access/ownership-transfer

The open transfer, or `data: null`. People who are not involved and are not Super Admins always get `null`.

### POST /access/ownership-transfer

| Parameter | Type | Rules |
|---|---|---|
| `to_user_id` | integer | Required: an active Super Admin of the organization (user type 4) |
| `password` | string | Required: the owner's password |

```http
POST /api/v1/access/ownership-transfer
{ "to_user_id": 4, "password": "••••••••" }
```

```json
{
  "success": true,
  "message": "We emailed you a code. Enter it to confirm the transfer.",
  "data": {
    "id": 1, "status": "awaiting_code",
    "from_user": { "id": 1, "name": "Amina Otieno" }, "to_user": { "id": 4, "name": "Brian Kamau" },
    "code_expires_at": "22/12/2026 19:43:17", "confirmed_at": null, "expires_at": null, "decided_at": null,
    "created_at": "22/12/2026 19:28:17",
    "can_confirm": true, "can_accept": false, "can_cancel": true
  }
}
```

### POST /access/ownership-transfer/{transfer}/confirm

Body: `{ "code": "482913" }`. Returns the transfer with `status: "awaiting_acceptance"`.

A wrong code answers:

```json
{ "success": false, "message": "That code is not right. 4 tries left.", "errors": { "code": "wrong_code", "attempts_left": 4 } }
```

After the fifth wrong code the transfer is cancelled (`too_many_attempts`). An old code answers `code_expired` and the transfer expires.

### POST /access/ownership-transfer/{transfer}/accept

No body. Returns the transfer with `status: "accepted"`. Both people's access is refreshed (`AccessChanged`), and the old owner is told.

### DELETE /access/ownership-transfer/{transfer}

The owner cancels, or the receiver declines, while it is open. Returns the transfer with `status: "cancelled"`.

| Error `code` | Status | When |
|---|---|---|
| `owner_only` | 403 | Starting or confirming without being the owner |
| `wrong_password` | 422 | Under `errors.password` |
| `invalid` | 422 | The receiver is not an active Super Admin of the organization (under `errors.to_user_id`) |
| `transfer_open` | 422 | A transfer is already open |
| `receiver_has_plan` | 422 | The receiver has a plan of their own (ask Tujitume support) |
| `receiver_has_verification` | 422 | The receiver has an organization verification of their own |
| `trial` | 422 | Trial organizations cannot change owner |
| `wrong_code`, `code_expired`, `too_many_attempts` | 422 | See confirm |
| `invalid_state` | 422 | The transfer is no longer at that step, or expired |
| `email_failed` | 422 | The code email could not be sent: try again |
| `not_found` | 404 | Not the receiver (accept), or not involved (cancel) |

**Example.** Amina (owner) leaves the organization's management to Brian:
1. Amina makes Brian a Super Admin on the Team page.
2. `POST /access/ownership-transfer` `{"to_user_id": 4, "password": "…"}`. Amina gets the code by email.
3. `POST /access/ownership-transfer/1/confirm` `{"code": "482913"}`. Brian is notified.
4. Brian: `POST /access/ownership-transfer/1/accept`. Brian is now the owner, the plan and programs are his, and Amina stays a Super Admin.
