# Commercial — Organization "Billing & AI usage"

Base path `/api/v1/commercial/org`. Sanctum auth. The caller must be an organization user (`user_type_id` 4) with an active membership. **Read** endpoints: any member. **Write** endpoints (controls, purchases, continuation decisions, payments): the account administrator only — the organization owner or an active `super_admin` (role 10001). Others get `403` with `errors.code = not_account_admin`.

Every response is the common envelope `{success, message, data}`; errors are `{success:false, message, errors:{code}}`. Field validation is Laravel's `{message, errors:{field:[…]}}` (422).

The pilot and proposal request forms of the same base path (`/requests…`) are in [05-organization-requests.md](05-organization-requests.md).

## Money shape

Every amount is an object. Show `display` (USD) as the price and `kes_display` underneath it.

```json
{"amount_minor": 150000, "currency": "USD", "display": "USD 1,500.00", "kes_minor": 19350000, "kes_display": "KES 193,500.00"}
```

`kes_*` uses the FX snapshot of the document (invoice, proposal) or today's rate for live screens; the rate is in `data.fx`.

Credits are decimal strings with 4 places (`"200.0000"`); show them without trailing zeros.

## Endpoints

| Method | Endpoint | Who | Description |
|---|---|---|---|
| GET | `/billing/overview` | member | Plan summary, pilot dates, discount expiry, control mode, alerts, AI pause state. |
| GET | `/credits` | member | Balance by source with expiry. |
| GET | `/usage` | member | Credits used by program and AI action (no costs). |
| PATCH | `/controls` | admin | Change the control used when credits run out. |
| GET | `/bundle-options` | member | Prepaid bundles the contract offers. |
| POST | `/bundle-options/{id}/purchase` | admin | Creates an issued invoice for the bundle; credits arrive when it is paid. |
| GET | `/continuation-requests` | member | Requests raised when credits ran out (admin_approval control). |
| POST | `/continuation-requests/{id}/approve` | admin | Approve with a bundle or a limited pay-as-you-go continuation. |
| POST | `/continuation-requests/{id}/decline` | admin | Decline (AI stays paused). |
| GET | `/invoices` | member | Paginated invoices. `?status=issued\|paid\|overdue` |
| GET | `/invoices/{id}` | member | One invoice with lines. |
| GET | `/invoices/{id}/pdf` | member | `{url}` — temporary (10 min) link. |
| GET | `/payments` | member | Paginated payments. |
| POST | `/payments/mpesa/initiate` | admin | STK push (M-Pesa) for an invoice. |
| GET | `/payments/{id}/status` | member | Poll after the STK push. |
| GET | `/ai-status` | member | Lightweight: is AI paused, the current alert, and the open pilot or proposal request. For the workspace banner. |
| — | `/requests…` | — | The private pilot and proposal request forms: [05-organization-requests.md](05-organization-requests.md). |

---

## GET /billing/overview

```json
{
  "success": true,
  "message": "Billing overview.",
  "data": {
    "has_contract": true,
    "can_manage": true,
    "contract": {
      "id": 12,
      "plan_code": "custom",
      "status": {"value": "active", "label": "Active", "color": "success"},
      "start_date": "2026-12-01",
      "end_date": "2027-05-31",
      "pilot_end_date": "2027-02-28",
      "review_due_at": "2027-01-30",
      "billing_period": {"value": "monthly", "label": "Monthly"},
      "subscription": {
        "normal": {"amount_minor": 150000, "currency": "USD", "display": "USD 1,500.00", "kes_minor": 19350000, "kes_display": "KES 193,500.00"},
        "pilot": {"amount_minor": 100000, "currency": "USD", "display": "USD 1,000.00", "kes_minor": 12900000, "kes_display": "KES 129,000.00"},
        "current": {"amount_minor": 100000, "currency": "USD", "display": "USD 1,000.00", "kes_minor": 12900000, "kes_display": "KES 129,000.00"},
        "discount_expiry_date": "2027-02-28",
        "discount_active": true
      },
      "control_mode": {"value": "admin_approval", "label": "Administrator approval"},
      "available_controls": ["hard_stop", "admin_approval", "capped_payg"],
      "monthly_cap": null,
      "credit_terms": {"included_credits_per_period": "200.0000", "usage_period": "monthly", "rollover": false, "validity_days": 30}
    },
    "metering_only": true,
    "alerts": [{"threshold": 85, "percent_used": "86.5", "message": "You have used 86.5% of this period's AI credits."}],
    "ai_paused": {"paused": false, "reason": null, "message": null},
    "fx": {"base": "USD", "quote": "KES", "rate": "129.0000", "as_of": "2026-11-30"}
  }
}
```

`has_contract: false` → `contract: null` (show an empty state: "Your organization is on standard access. Contact us for a tailored proposal."). `metering_only: true` means usage is recorded but nothing is ever paused (enforcement off).

## GET /credits

```json
{
  "success": true,
  "message": "Credits.",
  "data": {
    "totals": {"available": "150.0000", "reserved": "0.0000", "used_this_period": "50.0000", "total_this_period": "200.0000", "percent_used": "25.0"},
    "by_source": [
      {"id": 3, "source": {"value": "included", "label": "Included"}, "credits_total": "200.0000", "credits_remaining": "150.0000", "valid_from": "2026-12-01", "expires_at": "2026-12-31", "rollover": false, "status": {"value": "active", "label": "Active", "color": "success"}}
    ],
    "payg": {"accrued_this_period": {"amount_minor": 0, "currency": "USD", "display": "USD 0.00", "kes_minor": 0, "kes_display": "KES 0.00"}, "monthly_cap": null, "price_per_credit": {"amount": "1.1250", "currency": "USD", "display": "USD 1.125", "kes_display": "KES 145.13"}}
  }
}
```

`status.value` of an allotment: `active`, `expired`, `used`, `scheduled`.

## GET /usage

Query: `from`, `to` (dates, default this month), `program_id`.

```json
{
  "success": true,
  "message": "Usage.",
  "data": {
    "period": {"from": "2026-12-01", "to": "2026-12-31"},
    "total_credits": "50.0000",
    "by_program": [{"program_id": 7, "program_title": "Youth Agri Fund", "credits": "50.0000", "actions": 25}],
    "by_action": [{"action_type": "application_review", "label": "Application review", "units": "25.0000", "credits": "50.0000"}],
    "recent": [{"occurred_at": "2026-12-03T10:15:00Z", "action_label": "Application review", "program_title": "Youth Agri Fund", "credits": "2.0000", "charge_basis": {"value": "included", "label": "Included credits"}}]
  }
}
```

Only billable customer usage is listed. Retries, failures and internal tests are never shown or charged.

## PATCH /controls

| Field | Required | Type | Notes |
|---|---|---|---|
| `control_mode` | yes | string | `hard_stop` \| `admin_approval` \| `capped_payg` (`auto_recharge` is not offered yet) |
| `monthly_cap_minor` | when `capped_payg` | integer > 0 | USD cents |

200 → `data` = the overview. Errors: `422 cap_required`, `422 auto_recharge_unavailable`, `403 not_account_admin`, `404 no_contract`.

## GET /bundle-options

```json
{"success": true, "message": "Bundle options.", "data": [{"id": 4, "name": "200 credits", "credits": "200.0000", "price": {"amount_minor": 20000, "currency": "USD", "display": "USD 200.00", "kes_minor": 2580000, "kes_display": "KES 25,800.00"}, "validity_days": 90}]}
```

## POST /bundle-options/{id}/purchase

No body. 201 → `data.invoice` (invoice shape below, `status.value = "issued"`). Pay it with `/payments/mpesa/initiate`. Credits are added when the invoice is paid.

## Continuation requests

```json
{
  "id": 9, "status": {"value": "open", "label": "Open", "color": "warning"},
  "requested_at": "2026-12-20T08:00:00Z", "expires_at": "2026-12-27T08:00:00Z",
  "decided_at": null, "decision": null,
  "bundle_options": [{"id": 4, "name": "200 credits", "credits": "200.0000", "price": {"…": "…"}, "validity_days": 90}],
  "payg_price_per_credit": {"amount": "1.1250", "currency": "USD", "display": "USD 1.125", "kes_display": "KES 145.13"}
}
```

`POST /continuation-requests/{id}/approve`:

| Field | Required | Type | Notes |
|---|---|---|---|
| `type` | yes | string | `bundle` \| `payg_continuation` |
| `bundle_option_id` | when `bundle` | integer | Creates an issued invoice (returned as `data.invoice`). |
| `approved_up_to_minor` | when `payg_continuation` | integer > 0 | USD cents of PAYG spend allowed. |
| `valid_days` | no | integer 1–31 | PAYG continuation lifetime, default 7. |

Errors: `409 request_not_open`.

## Invoice shape

```json
{
  "id": 31, "number": "INV-2026-000031", "status": {"value": "issued", "label": "Issued", "color": "info"}, "kind": "first",
  "issue_date": "2026-12-01", "due_date": "2026-12-15", "period_start": "2026-12-01", "period_end": "2026-12-31",
  "currency": "USD",
  "subtotal": {"amount_minor": 400000, "currency": "USD", "display": "USD 4,000.00", "kes_minor": 51600000, "kes_display": "KES 516,000.00"},
  "tax": {"amount_minor": 0, "…": "…"}, "total": {"amount_minor": 400000, "…": "…"},
  "amount_paid": {"amount_minor": 0, "…": "…"}, "balance_due": {"amount_minor": 400000, "…": "…"},
  "lines": [
    {"kind": "implementation_fee", "description": "Implementation fee (one time)", "quantity": "1", "unit_price": {"…": "…"}, "amount": {"amount_minor": 250000, "…": "…"}},
    {"kind": "subscription", "description": "Subscription Dec 2026", "quantity": "1", "unit_price": {"…": "…"}, "amount": {"amount_minor": 150000, "…": "…"}}
  ],
  "fx": {"base": "USD", "quote": "KES", "rate": "129.0000", "as_of": "2026-12-01"},
  "can_pay": true, "paid_at": null
}
```

`kind`: `first` (setup, one-time lines and the first period), `period`, `usage` (the pay-as-you-go left when a contract is over), `bundle` or `manual`. `lines` is left out in lists. `period_start` and `period_end` are `null` for `usage`, `bundle` and `manual`.

Line `kind`: `implementation_fee`, `custom_development`, `integration`, `support_addon`, `subscription`, `payg_usage`, `prepaid_bundle`, or another text on a manual invoice. A monthly `support_addon` has the months of the billing period as `quantity`.

## Payment shape

```json
{"id": 55, "invoice_id": 31, "invoice_number": "INV-2026-000031", "status": {"value": "succeeded", "label": "Succeeded", "color": "success"}, "method": {"value": "mpesa", "label": "M-Pesa"}, "amount": {"amount_minor": 400000, "…": "…"}, "amount_kes": "516000", "reference": "STK-…", "received_at": "2026-12-03T10:15:00+00:00", "failure_reason": null, "created_at": "2026-12-03T10:14:00+00:00"}
```

`method`: `mpesa`, `bank`, `manual`. `amount_kes` is set for M-Pesa only; `failure_reason` only for a failed payment.

## POST /payments/mpesa/initiate

| Field | Required | Type | Notes |
|---|---|---|---|
| `invoice_id` | yes | integer | Must be `issued` or `overdue` with a balance due. |
| `phone` | yes | string | Safaricom number, `2547XXXXXXXX` / `07XXXXXXXX`. |

The KES amount is the balance due at the invoice's FX snapshot, rounded up to whole shillings. The money goes to Tujitume's wallet.

201:

```json
{"success": true, "message": "Check your phone to approve the M-Pesa payment.", "data": {"payment_id": 55, "reference": "STK-…", "status": {"value": "pending", "label": "Pending", "color": "warning"}, "amount": {"amount_minor": 400000, "…": "…"}, "amount_kes": "516000"}}
```

Errors: `409 invoice_not_payable`, `502 mpesa_unavailable` (the STK push was refused; `message` explains).

## GET /payments/{id}/status

Poll every 5 s for up to 2 min. `data.status.value`: `pending` → `succeeded` | `failed`. On `succeeded` the invoice is `paid` and any bundle credits are already added.

## GET /ai-status

```json
{"success": true, "message": "AI status.", "data": {"paused": true, "reason": "pending_approval", "message": "AI actions are paused because your AI credits are used up. An administrator can approve more credits in Billing & AI usage.", "alert": {"threshold": 100, "percent_used": "100.0"}, "open_continuation_request_id": 9, "can_manage": true, "request": null}}
```

| `reason` | Meaning |
|---|---|
| `credits_exhausted` | Credits are used up (hard stop). |
| `pending_approval` | Credits are used up; an administrator can approve more. |
| `monthly_cap_reached` | The pay-as-you-go cap of this month is reached. |
| `contract_suspended` | The contract is suspended. |
| `invoice_overdue` | An invoice is overdue. |
| `null` | Not paused. |

`request` is the one pilot or proposal request the dashboard should point to, or `null`. It is a row of [`GET /requests`](05-organization-requests.md#get-requests):

```json
{"type": "pilot", "state": "draft", "reference": "LEAD-2026-000001", "can_edit": true, "can_start_new": false, "submitted_at": null, "draft_saved_at": "2026-12-03T11:20:00+00:00", "proposal": null}
```

Only open requests are returned, and an accepted one until its contract is launched. With two requests the first in this order wins: `proposal_sent`, `draft`, `new`, `submitted`, `in_review`, `accepted`. Suggested banner: continue the form (`new`, `draft`), read the proposal (`proposal_sent`, `proposal.url`), "We are setting up your plan" without "Choose a plan" (`accepted`).

On application pages, an AI review in this state has `status = "paused_credits"` (see the AI review API). Show it as "AI paused: credits exhausted" with a link to Billing & AI usage — it is not a failure and resumes on its own when credits arrive.

## Unit prices

Per-credit prices can be smaller than a cent, so they use a decimal shape instead of minor units:

```json
{"amount": "1.1250", "currency": "USD", "display": "USD 1.125", "kes_display": "KES 145.13"}
```
