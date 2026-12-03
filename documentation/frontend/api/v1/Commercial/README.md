# Commercial API (requests, pricing, proposals, AI credits, invoices)

All module routes are defined in `routes/api/pricing.php` and registered by the Commercial module.

While `COMMERCIAL_ENABLED=false`, every module route returns **404**. Treat a 404 as "feature not available" and hide the related UI.

| Group | Base path | Auth | Doc |
|---|---|---|---|
| Website request form | `/api/v1/contact/request-demo` | none (rate limited) | [01-public-intake.md](01-public-intake.md) |
| Account link (choose a password) | `/api/v1/organization-invitations` | none (the token of the link) | [01-public-intake.md](01-public-intake.md#organization-invitations) |
| Form settings and proposal web view | `/api/v1/public/commercial` | none (rate limited) | [01-public-intake.md](01-public-intake.md) |
| Organization: pilot and proposal request forms | `/api/v1/commercial/org/requests` | Sanctum; any member reads; account administrator writes | [05-organization-requests.md](05-organization-requests.md) |
| Organization: "Billing & AI usage" | `/api/v1/commercial/org` | Sanctum; any member reads; account administrator writes | [02-organization-billing.md](02-organization-billing.md) |
| Staff console | `/api/v1/commercial/admin` | admin session (`/admin/login`) + commercial permission | [03-staff-console.md](03-staff-console.md) |
| LIPR callback | `/api/lipr-callback/commercial` | signed URL (`?sig=`) | [02-organization-billing.md](02-organization-billing.md#post-paymentsmpesainitiate) |
| Worked example | — | — | [04-golden-example.md](04-golden-example.md) |

Postman: [Tujitume-Commercial.postman_collection.json](Tujitume-Commercial.postman_collection.json)

## The flow

| Step | Who | What happens |
|---|---|---|
| 1 | Visitor | Sends the short form on the home page: `POST contact/request-demo` with `request_type` `pilot` or `proposal`. An account, an organization and a workspace are opened, and one email with a link is sent. |
| 2 | Customer | Opens the link, chooses a password and signs in. The page goes to `/request/pilot` or `/request/proposal`. |
| 3 | Customer | Completes the form (already filled in as far as possible), saves drafts, sends it. The scope is written from the answers. |
| 4 | Staff | Open the request, check the price that is filled in, and send the proposal. |
| 5 | Customer | Reads the proposal at `/proposal/{token}` and accepts it. The contract is prepared by itself. |
| 6 | Staff | Launch the contract: the AI credits are added and the first invoice is sent. |
| 7 | Customer | Pays with M-Pesa in Billing & AI usage, or staff record a bank payment. |

## Envelope and errors

Success responses use the common envelope:

```json
{"success": true, "message": "…", "data": {}}
```

Errors carry a machine-readable code in `errors.code`:

```json
{"success": false, "message": "Human readable.", "errors": {"code": "cap_required"}}
```

Some errors add detail alongside the code:

- `errors.fields` holds the messages per question of the private request form (`validation_failed`).
- `errors.violations` holds guardrail items, each `{code, severity, message}`.

Two exceptions:

- **Ordinary field validation** (422) is Laravel's own shape: `{"message": "…", "errors": {"field": ["…"]}}`.
- **`contact/request-demo` and `organization-invitations/*`** are older platform endpoints. They answer `{"message": "…"}` or `{"data": {…}}`, and their errors carry the code at the top level: `{"message": "…", "code": "email_in_use"}`.

## Status values

Every status is returned as `{value, label, color}`. The color is one of `success`, `warning`, `danger`, `info` or `neutral`.

| Resource | Values |
|---|---|
| lead (request) | new, contacted, discovery, scoping, costing, proposal_draft, pending_approval, proposal_sent, accepted, contracted, launched, pilot_review, renewal, lost |
| proposal | draft, pending_approval, changes_requested, rejected, approved, sent, accepted, declined, expired, superseded |
| contract | pending, active, suspended, ended, renewed |
| invoice | draft (never shown to customers), issued, paid, overdue, void |
| payment | pending, succeeded, failed |
| continuation request | open, approved, declined, expired |
| allotment | active, expired, used, scheduled |
| AI review (existing API) | adds `paused_credits`: waiting for credits, not failed |

The customer's own view of a request uses plain strings instead: see [request states](05-organization-requests.md#states).

## Business rules (summary)

- **No published prices.** No public endpoint returns a price list, and the request forms never return a price. The only public pricing is a sent proposal opened through its link.
- **Customer responses are whitelisted.** They never contain internal costs, factors, margins, provider names or provider prices.
- **One admin.** By default (`COMMERCIAL_SINGLE_ADMIN=true`) one admin prepares, approves and sends everything. `false` brings back the second approver and the permissions per person.
- **Currency.** Prices are in USD. Customer money objects also include `kes_display`, computed at a stored FX snapshot.
- **Usage is never unlimited.** A usage control must be chosen before launch. Auto-recharge is not offered.
