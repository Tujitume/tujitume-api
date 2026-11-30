# Commercial API (pricing, proposals, AI credits, invoices)

All routes are defined in `routes/api/pricing.php` and registered by the Commercial module.

While `COMMERCIAL_ENABLED=false`, every route returns **404**. Treat a 404 as "feature not available" and hide the related UI.

| Group | Base path | Auth | Doc |
|---|---|---|---|
| Public intake and proposal web view | `/api/v1/public/commercial` | none (rate limited) | [01-public-intake.md](01-public-intake.md) |
| Organization "Billing & AI usage" | `/api/v1/commercial/org` | Sanctum; any member reads; account administrator writes | [02-organization-billing.md](02-organization-billing.md) |
| Staff console | `/api/v1/commercial/admin` | admin session (`/admin/login`) + commercial permission | [03-staff-console.md](03-staff-console.md) |
| LIPR callback | `/api/lipr-callback/commercial` | signed URL (`?sig=`) | [02-organization-billing.md](02-organization-billing.md#post-paymentsmpesainitiate) |
| Worked example | — | — | [04-golden-example.md](04-golden-example.md) |

Postman: [Tujitume-Commercial.postman_collection.json](Tujitume-Commercial.postman_collection.json)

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

- `errors.fields` holds validation messages.
- `errors.violations` holds guardrail items, each `{code, severity, message}`.

## Status values

Every status is returned as `{value, label, color}`. The color is one of `success`, `warning`, `danger`, `info` or `neutral`.

| Resource | Values |
|---|---|
| lead | new, contacted, discovery, scoping, costing, proposal_draft, pending_approval, proposal_sent, accepted, contracted, launched, pilot_review, renewal, lost |
| proposal | draft, pending_approval, changes_requested, rejected, approved, sent, accepted, declined, expired, superseded |
| contract | pending, active, suspended, ended, renewed |
| invoice | draft (never shown to customers), issued, paid, overdue, void |
| payment | pending, succeeded, failed |
| continuation request | open, approved, declined, expired |
| allotment | active, expired, used, scheduled |
| AI review (existing API) | adds `paused_credits`: waiting for credits, not failed |

## Business rules (summary)

- **No published prices.** No public endpoint returns a price list. The only public pricing is an approved proposal opened through its share link.
- **Customer responses are whitelisted.** They never contain internal costs, factors, margins, provider names or provider prices.
- **Currency.** Prices are in USD. Customer money objects also include `kes_display`, computed at a stored FX snapshot.
- **Usage is never unlimited.** A usage control must be chosen before launch. Auto-recharge is not offered.
