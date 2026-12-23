## Offboarding

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/access/members/{user}/offboarding` | `team.delete` |
| POST | `/access/members/{user}/offboard` | `team.delete` |

Offboarding ends a member's access without deleting their account or history:
- every sign-in ends at once, and their open browser signs out;
- their extra roles are taken;
- their open work moves to a **receiver**.

What moves:

| Work | Goes to |
|---|---|
| Programs they created, and the money side of those programs' applications | The receiver |
| Events they created | The receiver |
| Suppliers they added to the directory | The receiver |
| Applications given to them to review and not scored | Back to "waiting for a Business Coach" (scored ones stay: they are history) |

The receiver must be an active member (or the owner), not the person leaving, and able to edit programs (`programs.edit`).

### GET /access/members/{user}/offboarding

What would move. Show it before asking for confirmation.

```json
{
  "success": true,
  "message": "What moves when this person is offboarded.",
  "data": {
    "member_id": 5,
    "status": "active",
    "needs_receiver": true,
    "programs": [{ "id": 2, "title": "Women in Tech Accelerator" }],
    "events": 0,
    "suppliers": 0,
    "open_reviews": 1,
    "extra_roles": ["Finance Manager"]
  }
}
```

### POST /access/members/{user}/offboard

| Parameter | Type | Rules |
|---|---|---|
| `confirm` | boolean | Required, must be `true` |
| `receiver_id` | integer | Required when `needs_receiver` is true |
| `reason` | string | Optional, at most 500 characters. Kept on the profile and in the audit log |

```http
POST /api/v1/access/members/5/offboard
{ "confirm": true, "receiver_id": 4, "reason": "Contract ended" }
```

```json
{
  "success": true,
  "message": "Offboarded. Their sign-ins have ended.",
  "data": {
    "moved": {
      "programs": ["Women in Tech Accelerator"],
      "events": 0,
      "suppliers": 0,
      "reviews_released": 1,
      "roles_taken": ["Finance Manager"]
    }
  }
}
```

The membership becomes `revoked` and the profile gets `offboarded_at`. The member is told, and the audit log records what moved and why.

To bring the person back later, activate or re-invite them on the Team page (`PATCH /api/v1/organizations/team-members/{user}/status`). This clears `offboarded_at`, and their old work stays with the receiver. Bringing someone back follows the rules for giving their roles: an Admin cannot bring back a Super Admin (`super_admin_protected`). A password reset never reactivates a removed member.

| Error `code` | Status | When |
|---|---|---|
| `invalid` | 422 | No receiver when one is needed, or a receiver who cannot take the work (under `errors.receiver_id`) |
| `self_change` | 422 | Offboarding yourself |
| `owner` | 422 | The owner (transfer ownership first) |
| `super_admin_protected` | 403 | A Super Admin, by someone who is not the owner or a Super Admin |
| `last_super_admin` | 422 | The organization's last Super Admin |
| `already_offboarded` | 422 | |
