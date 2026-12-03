# Commercial: staff console API

Base path: `/api/v1/commercial/admin`. These endpoints are for internal staff only, and responses include costs, factors and margins.

## Authentication

Sign in to the admin panel first. The API uses that session, so send `X-CSRF-TOKEN` on every mutating request. The Blade console at `/admin/commercial` does this already.

| Code | When |
|---|---|
| 401 `unauthenticated` | No admin session. |
| 403 `forbidden` | The admin lacks the required commercial permission. |

The three permissions are `manage`, `approve` and `finance`. There are two modes, shown by `GET /me` (`flags.single_admin`):

| Mode | Setting | What it means |
|---|---|---|
| One admin (default) | `COMMERCIAL_SINGLE_ADMIN=true` | Every platform admin has all three permissions. Whoever prepares a proposal also approves and sends it, and saved settings are in use at once. |
| Second approver | `COMMERCIAL_SINGLE_ADMIN=false` | Permissions per person (`php artisan commercial:staff <email> <permission>`), and nobody approves their own work (403 `four_eyes`). |

```json
{"success": true, "message": "Staff.", "data": {"id": 1, "name": "Only Admin", "email": "admin@example.test", "permissions": ["manage", "approve", "finance"], "flags": {"metering": true, "enforcement": "warn", "public_tiers_enabled": false, "single_admin": true}}}
```

## The usual path

| Step | Call |
|---|---|
| What is waiting for staff | `GET /leads?view=todo` |
| One request | `GET /leads/{id}` |
| The price, filled in | `GET /leads/{id}/calculator-defaults` |
| After each change | `POST /calculator/run` with `auto` |
| Save | `POST /proposals`, or `PATCH /proposals/{id}` when there is one |
| Check, approve and email | `POST /proposals/{id}/approve-and-send` |
| The customer accepted (the contract is prepared by itself) | `POST /contracts/{id}/launch` |
| A bank transfer arrived (M-Pesa records itself) | `POST /invoices/{id}/payments` |

## Endpoints

Lists take `page` and `per_page` (default 15, at most 100) and return `items` and `pagination`. `/organizations`, `/policies`, `/rate-cards` and `/fx-rates` return a plain array.

| Method | Endpoint | Permission | Notes |
|---|---|---|---|
| GET | `/me` | any | The admin's permissions and the current flags. |
| | **Requests** | | |
| GET | `/leads?view=&status=&source=&q=&export=csv` | manage | See [requests](#requests). |
| GET / PATCH | `/leads/{id}` | manage | See [one request](#one-request). |
| POST | `/leads/{id}/invite` | manage | Emails the customer the link to their account (10/min). See [account link](#account-link). |
| POST | `/leads/{id}/scopes` | manage | Saves a new version of the scope. See [scope body](#scope-body). |
| GET | `/leads/{id}/calculator-defaults?proposal=&fresh=1` | manage | The calculator, filled in. See [calculator defaults](#calculator-defaults). |
| GET | `/organizations?q=` | manage | Organization picker: up to 20 `{id, name, email}` by name, email or id. Demo organizations are left out. |
| GET / POST | `/time-entries?lead_id=&organization_id=&contract_id=` | manage | POST body: `type` (implementation, support, account_management, custom_work), `role`, `hours`, `entry_date`, `lead_id`, `organization_id`, `contract_id`, `is_recurring_custom`, `note`. |
| PATCH / DELETE | `/time-entries/{id}` | manage | Changes are audited. |
| | **Prices and proposals** | | |
| POST | `/calculator/run` | manage | Runs the calculator and stores nothing. Body: [calculator input](#calculator-input). |
| POST | `/proposals` (or `/calculator/save-to-proposal`) | manage | Body is the calculator input plus `lead_id`. Creates a draft: 201, the proposal row and `violations`. |
| GET | `/proposals?status=&lead_id=` | manage | `status` can be a comma list. |
| GET | `/proposals/{id}` | manage | See [one proposal](#one-proposal). |
| PATCH | `/proposals/{id}` | manage | Edits in place while draft, changes requested or rejected; with one admin also while pending approval (it is a draft again). An approved, sent or expired proposal gets a **new version** and the old one becomes `superseded`. A version that has a newer one cannot be changed (409 `proposal_superseded`). |
| POST | `/proposals/{id}/approve-and-send` | approve | One-admin mode only. Optional body: `{email}`. See [approve and send](#approve-and-send). |
| POST | `/proposals/{id}/send` | manage | Approved or sent proposals. Optional body: `{email}`. Emails the share link (the same link when sent again) and creates the PDF. |
| POST | `/proposals/{id}/accept` | manage | Records an acceptance received outside the link. Body: `{name, title?, email?}`. Then the contract is prepared. |
| GET | `/proposals/{id}/pdf` | manage | Returns `{url}`, a signed link valid for 10 minutes. |
| GET | `/proposals/{id}/preview` | manage | Returns exactly the customer view. |
| POST | `/proposals/{id}/submit-for-approval` | manage | Second approver: puts it in the approvals queue. |
| POST | `/proposals/{id}/approve` | approve | Second approver. Approving also approves the attached concessions. |
| POST | `/proposals/{id}/reject`, `/request-changes` | approve | `comment` is required. |
| GET | `/approvals?all=1` | manage | Open approvals by default. Subject types: proposal, policy, rate_card, ai_cost_rate, allocation_rule, credit_adjustment. |
| POST | `/approvals/{id}/decide` | approve | Body: `{decision: approved\|rejected, comment?}`. Not for proposals (422 `use_proposal_endpoint`). |
| GET | `/concessions?status=&type=` | manage | Concession register. |
| | **Contracts** | | |
| GET | `/contracts?status=` | manage | `status` can be a comma list, e.g. `pending,active`. Rows have `organization_name` and `customer_name` (from the request). |
| POST | `/contracts` | manage | Only when it was not prepared by itself. Body: `{proposal_id, organization_id?, start_date?, end_date?, billing_contact_user_id?, billing_email?}`. Needs an accepted proposal. |
| GET / PATCH | `/contracts/{id}` | manage | See [contracts](#contracts). |
| POST | `/contracts/{id}/launch` | manage | Allots the included credits, issues the first invoice and creates the pilot review. |
| POST | `/contracts/{id}/suspend\|resume\|end` | manage | `end` also sends a `usage` invoice for the pay-as-you-go that was not invoiced yet. |
| GET | `/contracts/{id}/pilot-review` | manage | Report: scope vs usage, credits, AI economics, support hours vs assumed, concessions. |
| POST | `/contracts/{id}/pilot-review/complete` | manage | `{outcome_notes}`. |
| POST | `/contracts/{id}/renewal-draft` | manage | See [renewal](#renewal). |
| GET | `/contracts/{id}/ledger` | manage | Append-only ledger. |
| POST | `/contracts/{id}/credits/adjust` | manage | `{source: goodwill\|adjustment, credits, reason, expires_at?}`. One admin: applied at once. Second approver: creates an approval request. |
| POST | `/credits/reconcile` | finance | Returns `{drift: [...]}`. |
| | **Pricing settings** | | |
| GET / PUT | `/pricing-settings` | GET: manage, finance · PUT: finance | The few numbers behind every price, in one form. See [pricing settings](#pricing-settings). |
| GET | `/costing/{kind}` | manage, finance | `kind`: cost-items, staff-rates, ai-cost-rates, allocation-rules, action-types. |
| POST / PATCH | `/costing/{kind}[/{id}]` | finance | Amounts are decimal **strings** in USD, stored as micros. Approved rates and rules return 409 `record_not_editable`: create a new version instead. One admin: a saved rate or rule is in use at once, and a changed AI action gives a new rate card. |
| POST | `/costing/{ai-cost-rates\|allocation-rules}/{id}/request-approval` | finance | One admin: in use from its effective date. |
| GET / POST | `/policies` | GET: manage, finance · POST: finance | POST creates a new draft version (a copy of the newest version, with the body applied). The response includes `missing[]`. |
| PATCH | `/policies/{id}` | finance | Draft only. |
| POST | `/policies/{id}/request-approval` | finance | One admin: the policy is in use at once. |
| GET | `/rate-cards` | manage, finance | |
| POST | `/rate-cards/derive` | finance | |
| POST | `/rate-cards/{id}/request-approval` | finance | One admin: the rate card is in use at once. |
| | **Invoices and payments** | | |
| GET | `/invoices?status=&organization_id=&contract_id=` | manage, finance | `status` can be a comma list, e.g. `issued,overdue`. The [invoice shape](02-organization-billing.md#invoice-shape) plus `organization_id`, `organization_name` and `contract_id`. |
| GET | `/invoices/{id}`, `/invoices/{id}/pdf` | manage, finance | The invoice also has `lines` and `payments`. The PDF call returns `{url}`. |
| GET | `/payments?status=`, `/fx-rates` | manage, finance | Payments are the [payment shape](02-organization-billing.md#payment-shape) plus `organization_id` and `organization_name`. |
| POST | `/invoices` | finance | Manual invoice. Body: `{contract_id, issue?, lines:[{description, kind?, quantity?, unit_price_minor}]}`. |
| POST | `/invoices/{id}/issue`, `/invoices/{id}/void` | finance | Void needs `{reason}`. |
| POST | `/invoices/{id}/payments` | finance | `{amount_minor, method: bank\|manual\|mpesa, reference?, received_at?}`. `reference` must be unique. |
| POST | `/fx-rates` | finance | `{rate}` in KES per USD (string). |
| | **Reports** | | |
| GET | `/reports/margin?group_by=customer\|program\|action&from&to&export=csv` | manage | |
| GET | `/reports/usage-classes`, `/reports/free-tier`, `/reports/credits` | manage | |
| GET | `/reports/evidence?export=csv` | manage | Evidence pack for future tiers. |
| GET | `/reports/usage-events?organization_id&usage_class&action_type` | manage | |
| GET | `/health` | manage | Flags, metering failures, ledger drift. |
| GET | `/audit?subject_type&subject_id` | manage | Append-only audit log. |

The number next to "Commercial" in the admin menu is the number of requests in `todo` (second approver: of open approvals). The Demo Requests pages link pilot and proposal requests to this console and show their next step.

## Requests

`GET /leads?view=todo` lists the requests by **who has to act next**, with the number in each list:

```json
{"success": true, "message": "Leads.", "data": {
  "items": [{
    "id": 1, "reference": "LEAD-2026-000001", "source": {"value": "start_pilot", "label": "Start a Pilot"}, "status": {"value": "scoping", "label": "Scoping", "color": "warning"},
    "org_name": "Green Fund", "country": "Kenya", "sector": null, "contact_name": "Amina Otieno", "contact_email": "amina@greenfund.org", "contact_phone": "+254700000000", "contact_role": "Head of programs",
    "owner_admin_id": null, "proposals_count": 0, "created_at": "2026-12-03T11:32:52+00:00", "form_submitted_at": "2026-12-03T11:33:17+00:00", "draft_saved_at": null,
    "next_step": {"key": "price", "label": "Check the price and send the proposal"}
  }],
  "pagination": {"current_page": 1, "per_page": 15, "total": 1, "last_page": 1},
  "counts": {"todo": 1, "waiting": 1, "running": 0, "closed": 0}
}}
```

| `view` | `next_step.key` | Label | Extra |
|---|---|---|---|
| `todo` | `price` | Check the price and send the proposal · The proposal expired: price it again | `proposal_id` when there is one |
| | `approve` | Approve the proposal | `proposal_id` |
| | `send` | Send the proposal | `proposal_id` |
| | `launch` | Launch the contract | `contract_id` |
| | `contract` | Create the contract (it could not be prepared by itself) | `proposal_id` |
| `waiting` | `wait_form` | Waiting for the customer to fill in the form | |
| | `wait_acceptance` | Waiting for the customer to accept | `proposal_id` |
| `running` | `running` | Running | `contract_id` |
| `closed` | `closed` | Closed | |
| | `ended` | Ended | `contract_id` |

- A request moves to `todo` when the customer sends the private form. A renewal draft puts it back there.
- The lists, the `counts` and the number in the menu look at the newest 2,000 requests.
- Without `view` every request is listed and there are no `counts`. `status` (comma list), `source` (`start_pilot`, `request_proposal`) and `q` (organization, email or reference) work with and without `view`.
- `export=csv` downloads the list (at most 5,000 rows).

### One request

`GET /leads/{id}` is the row above plus:

| Key | Notes |
|---|---|
| `notes`, `staff_notes`, `integration_tags`, `utm`, `lost_reason`, `organization_id`, `demo_request_id` | |
| `customer` | Their account: `{organization: {id, name}\|null, contact_email, lead_id, account: {user_id, email, organization_id, claimed, link_sent_at, link_expires_at}\|null, invite: {state, sent_at, expires_at}\|null}`. `claimed` is `true` once they chose a password. `invite` is the sign-up link of a demo customer. |
| `brief` | The customer's answers: `{type: pilot\|proposal, sections: [{key, label, rows: [{label, value}]}], warnings: []}`. `warnings` are figures that do not add up. |
| `scope` | The newest scope, or the one that would be written from the answers (`version: null`). |
| `scopes`, `proposals`, `time_entries` | `proposals`: `{id, lead_id, number, version, status, created_at}` (`status` is a plain string). |
| `contract` | `{id, status, organization_id}` of the pending, active or suspended contract, or `null`. |

`PATCH /leads/{id}`: `status` (`lost` needs `lost_reason`), `lost_reason`, `owner_admin_id`, `staff_notes`, `integration_tags[]`, `organization_id`, `org_name`, `contact_name`, `contact_email`, `contact_phone`, `contact_role`, `country`, `sector`.

### Account link

`POST /leads/{id}/invite` opens the customer's account when they have none and emails the link: choose a password, then the form opens. A customer who already has an account gets the sign-in link to the form. After acceptance it is the link to open their account (a demo customer gets the link to register their own organization). A new link replaces an unused one.

200 → "The link was emailed to amina@greenfund.org." with the `customer` object above.

| HTTP | `errors.code` | When |
|---|---|---|
| 409 | `email_in_use` | The contact email has another kind of account. Change `contact_email` and send it again. |
| 409 | `invite_failed` | The email could not be sent. |

### Scope body

The scope is written from the customer's answers. Once staff save one, it is never replaced automatically.

| Field | Notes |
|---|---|
| `summary` (≤ 5000), `minimum_outcome` (≤ 2000) | Text. The customer reads both in the proposal. |
| `inclusions[]`, `exclusions[]`, `third_party_dependencies[]` | Lists. |
| `volumes` | Per month: `{normal\|high\|exceptional: {ai_actions: {action_type: units}}}` |
| `custom_development_items[]` | Each item is `{description, hours?}` and is always priced separately. |
| `integrations[]` | List. |
| `ai_control_preference` | `hard_stop`, `admin_approval`, `capped_payg` |

201 → the saved version.

## Calculator defaults

`GET /leads/{id}/calculator-defaults` returns the calculator filled in for a request. Hours, capacity, credits, dates and the control come from the customer's answers, the scope and `config('commercial.estimates')`. Prices are the calculator's own recommendations from [pricing settings](#pricing-settings).

```json
{"success": true, "message": "Calculator.", "data": {
  "input": {
    "lead_id": 1, "currency": "USD", "billing_period": "monthly", "pilot_start": "2027-01-15", "pilot_end": "2027-04-14",
    "implementation": {"hours": [{"role": "implementation", "hours": "36"}]}, "implementation_fee_minor": 330000,
    "subscription": {"proposed_minor": 50000, "pilot_minor": null, "discount_expiry_date": null, "pilot_start": "2027-01-15", "included_credits": "300", "support_hours_per_month": [{"role": "support", "hours": "2"}], "drivers": {"applications": 900, "documents": 2700, "users": 16, "programs": 2}},
    "bundles": [{"name": "150 credits", "credits": "150", "factor": "2.00", "validity_days": 30}],
    "control_mode": "admin_approval", "monthly_cap_minor": null,
    "credit_terms": {"usage_period": "monthly", "rollover": false, "validity_days": 31},
    "ai": {"scenarios": {"normal": {"application_review": 300}, "high": {"application_review": 450}, "exceptional": {"application_review": 600}}},
    "custom_development": [], "integrations": [{"description": "Salesforce CRM", "price_minor": 146700}],
    "review_after_days": 60, "valid_until": "2027-01-02", "concessions": [], "commitment": null,
    "content": {"capacity": "2 programs, about 300 applications per month, 10 team members, 6 reviewers", "support_level": "Standard support during business hours"},
    "auto": ["implementation_fee", "subscription", "included_credits", "bundle", "cap"]
  },
  "output": {"currency": "USD", "…": "…"},
  "assumptions": ["Start: the date the customer asked for, 3 months.", "Implementation 36 hours: base setup 16, 2 program(s) 8, 3 workflow(s) 6, extra review rounds 2, training 4."],
  "missing": [],
  "lead": {"id": 1, "…": "…"},
  "limits": {"max_pilot_discount_months": 6},
  "proposal": null,
  "suggestions": []
}}
```

| Key | Notes |
|---|---|
| `input`, `output` | [Input](#calculator-input) to show and send back, and its [output](#output-abridged). |
| `assumptions` | How the defaults were worked out. Empty for a saved proposal. |
| `missing` | What to fill in once in pricing settings: `{code, message}` with `policy_values_missing`, `policy_not_active`, `staff_rate_missing` or `reference_cost_missing`. Until then prices are `null`. |
| `proposal` | The proposal that saving updates: `{id, number, version, status, new_version}`. `new_version: true`: it was approved or sent, or it expired, so saving makes a new version. Otherwise saving changes it in place. `null`: saving creates a new proposal. |
| `suggestions` | Renewals: what the last period showed, as texts to show (the `message`s of [renewal](#renewal)). Else `[]`. |

- Without `proposal` the newest proposal of the request is used (not a superseded one). An accepted or declined proposal is never opened again: the next one is new.
- A saved proposal opens with what staff set. Dates that have passed are planned again.
- `fresh=1` works everything out again from the request. `proposal` still says what saving updates.

## Calculator input

| Field | Type | Notes |
|---|---|---|
| `auto[]` | `implementation_fee`, `subscription`, `included_credits`, `bundle`, `cap` | The values that still follow the recommendations. `/calculator/run` fills them in again and returns the whole `input`. Remove a key when staff type their own value. |
| `currency` | `USD` | Base currency. KES is display only. |
| `billing_period` | monthly, quarterly, annual | |
| `policy_id` | int | Defaults to the active policy, else the newest draft. |
| `implementation.hours[]` | `{role, hours}` | Hours are a string or number. Roles must match staff rates; unknown roles produce the `staff_rate_missing` warning. |
| `implementation_fee_minor` | int | Your price. |
| `subscription.proposed_minor` | int | Normal monthly price. |
| `subscription.pilot_minor` | int | Optional temporary price. Needs `discount_expiry_date`. |
| `subscription.discount_expiry_date`, `subscription.pilot_start` | date | |
| `subscription.included_credits` | decimal string | Per usage period. |
| `subscription.support_hours_per_month[]` | `{role, hours}` | |
| `subscription.drivers` | `{applications, documents, users, programs, storage_gb}` | Platform cost share. |
| `subscription.platform_driver_totals` | object | Optional override of the platform totals. |
| `bundles[]` | `{name, credits, factor, validity_days}` | `factor` defaults to the prepaid factor. |
| `prepaid_factor`, `payg_factor` | decimal string | Overrides. Below standard is a violation. |
| `control_mode` | hard_stop, admin_approval, capped_payg | `auto_recharge` is blocked. |
| `monthly_cap_minor` | int | Required for capped_payg. |
| `credit_terms` | `{usage_period, validity_days, rollover, eligible_actions[]}` | |
| `ai.scenarios` | `{normal\|high\|exceptional: {action_type: units}}` | Taken from the scope when omitted. |
| `ai.reference_costs_micros` | `{action_type: micros}` | Optional what-if. |
| `custom_development[]`, `integrations[]` | `{description, price_minor}` | Billed once, on the first invoice. |
| `support_addons[]` | `{description, price_minor[, is_recurring]}` | The price is **per month**, on every invoice (once for each month of the billing period; no pilot price). `is_recurring: false`: billed once, on the first invoice. The customer reads "(per month)" or "(one time)" after the description. |
| `concession_reason` | string ≤ 1000 | One admin: the reason kept on record for everything below the standard. |
| `concessions[]` | `{violation_code, reason, expires_at, strategic_reason?, standard_value?, agreed_value?, commitment?}` | Written automatically in one-admin mode. |
| `commitment` | object | Binding usage commitment, e.g. `{"text": "12000 credits a year"}`. Required for volume pricing. |
| `cost_components` | `{direct_provider, ocr_document_tools, retries_storage_monitoring, billing_support}` | Decimal strings. Unit economics, as in the [golden example](04-golden-example.md). |
| `content` | `{pilot_scope, implementation, subscription, support_level, capacity, renewal_method, scope_change_process}` | Texts the customer sees. |
| `pilot_start`, `pilot_end`, `valid_until`, `review_after_days` | | `review_after_days` is 60–90. |

### Output (abridged)

```json
{
  "currency": "USD",
  "policy": {"id": 3, "version": 2, "status": "active", "missing": []},
  "rate_card_version": 2,
  "factors": {"prepaid": "2.0000", "prepaid_markup_pct": "100.0", "prepaid_margin_pct": "50.0", "payg": "2.2500", "payg_markup_pct": "125.0", "payg_margin_pct": "55.6"},
  "unit_economics": {"loaded_cost": "100.00", "prepaid_price": "200.00", "prepaid_profit": "100.00", "payg_price": "225.00", "payg_profit": "125.00", "credits_consumed": "200.0000", "payg_amount": "225.00"},
  "credits": {"credit_value": "1.0000", "payg_price_per_credit": "1.1250", "rate_lines": [{"action_type": "application_review", "label": "Application review", "unit": "per_application", "is_billable": true, "reference_loaded_cost_micros": 1000000, "credits_per_unit": "2.0000", "factor_used": "2.0000"}]},
  "implementation": {"hours": [{"role": "implementation", "hours": "20", "hourly_cost_micros": 50000000, "micros": 1000000000}], "unknown_roles": [], "cost": "1000.00", "contingency_pct": "10.00", "target_margin_pct": "40.00", "recommended_minor": 183400, "proposed_minor": 250000, "proposed_margin_pct": "60.0"},
  "subscription": {"platform_cost": "…", "support_cost": "…", "support_unknown_roles": [], "included_credits": "200.0000", "included_credits_ai_cost": "100.00", "contingency_pct": "10.00", "cost_base": "…", "cost_base_minor": 0, "min_gross_margin_pct": "50.00", "min_subscription_minor": 50000, "recommended_floor_minor": 100000, "proposed_minor": 150000, "pilot_minor": null, "proposed_margin_pct": "…", "pilot_margin_pct": null},
  "bundles": [{"name": "200 credits", "credits": "200.0000", "factor": "2.0000", "price_minor": 20000, "price": "200.00", "price_per_credit": "1.0000", "margin_pct": "50.0", "validity_days": 30}],
  "scenarios": {"normal": {"volumes": {"application_review": 80}, "credits_needed": "160.0000", "included_credits": "200.0000", "overage_credits": "0.0000", "ai_cost_reference": "80.00", "revenue_minor": 150000, "cost_minor": 0, "margin_pct": "…", "at_exhaustion": "…", "unpriced_actions": []}},
  "invoices": {"first_minor": 400000, "first_with_one_bundle_minor": 420000, "first_with_equivalent_payg_minor": 422500},
  "control": {"mode": "admin_approval", "monthly_cap_minor": null, "default": "admin_approval"},
  "violations": [{"code": "pilot_discount", "severity": "needs_approval", "message": "…", "field": "subscription.pilot_minor", "concession_type": "discount", "covered": false}]
}
```

- `unit_economics` is `null` without `cost_components`. `recommended_minor` and `recommended_floor_minor` are `null` while pricing settings are incomplete.
- `first_minor` is the first invoice: the setup fee, the extra lines, and the subscription and monthly add-ons of the first billing period (the pilot price month by month, until it ends). `null` while a price is missing. The two other amounts add the first bundle, or its credits as pay-as-you-go.
- With `auto` in the input the answer also has `input`.

### Violation codes

`block` stops the proposal. `needs_approval` is allowed with a concession (a reason and an end date), which one-admin mode records by itself. `warn` is only shown.

| Code | Severity |
|---|---|
| `policy_values_missing` | block (approval) |
| `control_not_selected` | block |
| `unlimited_payg` | block |
| `auto_recharge_unavailable` | block |
| `prepaid_factor_below_standard` | needs_approval |
| `payg_factor_below_standard` | needs_approval |
| `volume_pricing` (×1.75–2.00) | needs_approval |
| `volume_factor_out_of_range` (< ×1.75) | block; needs_approval with a strategic override |
| `volume_pricing_without_commitment` | block |
| `subscription_below_minimum` | needs_approval |
| `margin_below_floor` | needs_approval |
| `implementation_below_recommendation` | needs_approval |
| `pilot_discount` | needs_approval |
| `pilot_discount_without_expiry` | block |
| `pilot_discount_over_max_months` | needs_approval |
| `lifetime_discount` | block |
| `custom_dev_bundled_in_subscription` | block |
| `concession_without_reason` | block |
| `concession_not_time_limited` | block |
| `subscription_missing`, `implementation_fee_missing` | block |
| `staff_rate_missing` | warn |
| `line_without_price` (an extra line at 0; `field` is the list it is in) | warn |

## One proposal

`GET /proposals/{id}` is the list row (`id`, `lead_id`, `org_name`, `number`, `version`, `status`, `currency`, `valid_until`, `prepared_by`, `approved_by`, `sent_at`, `accepted_at`, `control_mode`, `created_at`) plus:

| Key | Notes |
|---|---|
| `internal` | Calculator snapshot, margin snapshot, violations, bundle options, concessions, approvals. |
| `customer_preview` | The sections the customer reads. |
| `lines`, `content`, `credit_terms` | |
| `contact` | `{name, role, email}` from the request. |
| `contract` | `{id, status}` or `null`. |
| `share_url` | The customer's link, `null` before it is sent. |
| `versions` | `{id, version, status, created_at}` of every version. |

### Approve and send

`POST /proposals/{id}/approve-and-send` checks the guardrails again, approves the proposal and emails the link, in one step. Works from draft, changes requested, rejected, pending approval and approved (a sent one is emailed again). All or nothing: after an error the proposal is what it was, and nothing was emailed.

- 200 → "Proposal sent to the customer." with the row, `share_url` and `violations`.
- Everything below the standard is recorded as a concession by itself: the reason is `concession_reason` (or "Agreed by the admin who prepared this proposal."), until `discount_expiry_date` or for six months.

| HTTP | `errors.code` | When |
|---|---|---|
| 403 | `four_eyes` | With a second approver. Use `submit-for-approval`, `approve` and `send`. Also when someone decides their own proposal. |
| 409 | `proposal_not_approved` | `send` before approval. Also `approve-and-send` on a proposal that is accepted, expired or superseded. |
| 409 | `proposal_not_editable` | `submit-for-approval` on one that is not a draft. |
| 409 | `proposal_not_pending` | `approve`, `reject`, `request-changes` on one that is not awaiting approval. |
| 409 | `proposal_not_acceptable` | `accept` on one that is not sent, or is past `valid_until`. |
| 409 | `proposal_accepted` | PATCH of an accepted proposal. |
| 409 | `proposal_pending_approval` | PATCH while it waits for the second approver. |
| 409 | `proposal_superseded` | PATCH of a version that has a newer one. |
| 422 | `proposal_blocked` | A `block` violation. `errors.violations`. |
| 422 | `concession_required` | Second approver: a `needs_approval` violation without a concession. `errors.violations`. |
| 422 | `policy_values_missing` | Pricing settings are incomplete. `errors.violations`. |

## Contracts

A contract is prepared by itself when the customer accepts (`contracts.auto_create`), with the accepted terms. It starts on the proposal's start date, or on the day of acceptance when that is later.

`GET /contracts/{id}` is the row plus:

| Key | Notes |
|---|---|
| `detail` | Every stored value, with `bundle_options` and `allotments`. |
| `checklist` | `[{key, label, ok}]`: `control_selected`, `billing_contact`, `organization_linked`, `rate_card_pinned`, `credit_terms`, `dates_valid`, `no_other_active_contract` (with `contract_id`: the contract that is running, or `null`). |
| `first_invoice_minor` | What the first invoice will come to (pending only, else `null`). |
| `balance`, `usage`, `pilot_review` | `usage` only while active. |
| `customer`, `customer_name` | As in [one request](#one-request). |

`PATCH /contracts/{id}`: `billing_contact_user_id`, `billing_email`, `start_date` (pending only; the end date does not move with it), `end_date`, `review_due_at`, `organization_id` (pending only), `control_mode`, `monthly_cap_minor`, `credit_terms {validity_days 1–3650, rollover, usage_period}`. All changes are audited. After an error nothing was saved.

`POST /contracts/{id}/launch` links the customer's organization when it is not linked yet. It ends an earlier contract of the same organization whose end date has passed; one that is still running blocks the launch, unless the body says `{"end_current": true}`: then it is ended and this one starts.

| HTTP | `errors.code` | When |
|---|---|---|
| 409 | `proposal_not_accepted`, `contract_exists` | POST `/contracts`. |
| 409 | `invalid_transition` | Suspend, resume or end from the wrong status. |
| 422 | `launch_checklist_incomplete` | `errors.violations` lists the open items (the code is the checklist key). |
| 422 | `contract_not_pending` | Launch of a contract that is not pending. |
| 422 | `end_before_start`, `organization_locked` | PATCH. |
| 422 | `cap_required`, `invalid_control`, `auto_recharge_unavailable` | PATCH of the control. |
| 422 | `organization_not_linked` | Credit adjustment before an organization is linked. |

### Renewal

`POST /contracts/{id}/renewal-draft` creates a draft proposal for the next period: the same length, from the day after the end date, without setup fee and one-time lines. The pilot price is never carried over. Monthly add-ons stay. Custom work logged as recurring becomes the add-on "Recurring custom work", priced again at every renewal.

201 → `{"proposal_id": 3, "suggestions": [{"code": "raise_allowance", "message": "…", "value": "520.0000"}]}`. Codes: `raise_allowance`, `lower_allowance`, `support_underpriced`, `unused_feature`, `recurring_custom_work`, `pilot_discount_removed`. Open the draft with `calculator-defaults?proposal=`.

## Pricing settings

```json
{"success": true, "message": "Pricing settings.", "data": {
  "values": {"min_subscription": "500.00", "min_gross_margin_pct": "50", "impl_target_margin_pct": "40", "contingency_pct": "10", "max_pilot_discount_months": 6, "default_credit_validity_days": 30, "default_control": "admin_approval", "implementation_hourly_cost": "50.00", "support_hourly_cost": "30.00", "fx_rate": "129.5"},
  "ai_costs": [{"key": "application_review", "label": "Application review", "cost": "0.5"}],
  "missing": [],
  "policy": {"id": 1, "version": 1, "status": "active"},
  "factors": {"prepaid": "2.00", "payg": "2.25", "credit_value": "1.00", "payg_per_credit": "1.1250"},
  "rate_card": {"version": 1, "lines": [{"action_type": "application_review", "credits_per_unit": "1"}]},
  "platform_costs": [{"id": 1, "name": "Hosting", "monthly_amount": "300.00", "allocation_driver": "applications"}]
}}
```

A value is `null` until it is set. `missing` lists what is left in plain words (e.g. "one hour of setup work", "lowest subscription per month").

`PUT /pricing-settings` (numbers or decimal strings, in USD unless noted):

| Field | Required | Values |
|---|---|---|
| `implementation_hourly_cost`, `support_hourly_cost`, `min_subscription` | yes | Up to 6 decimals. |
| `contingency_pct`, `impl_target_margin_pct`, `min_gross_margin_pct` | yes | Below 100, up to 2 decimals. |
| `max_pilot_discount_months` | yes | 0–24 |
| `default_credit_validity_days` | yes | 1–3650 |
| `default_control` | yes | hard_stop, admin_approval, capped_payg |
| `ai_costs` | no | `{action_type: cost\|null}`: what one AI action costs with a paid provider. `null` changes nothing. |
| `fx_rate` | no | KES per USD. |

200 → the same data as GET, with "Saved. These settings are used from now on." With a second approver, changed price rules and AI credit rates wait, and the message says which: "Saved. Waiting for approval: the price rules and the AI credit rates. The rest is used from now on." Only what changed is written, as a new version, and the credit rate card is derived again. Contracts that exist keep the versions they were made with; a draft is checked against the new values when it is sent.

## Other errors

| HTTP | `errors.code` | When |
|---|---|---|
| 422 | `lost_reason_required` | PATCH `/leads/{id}` with `status: lost` and no reason. |
| 422 | `invalid_status` | PATCH `/leads/{id}` with a status that does not exist. |
| 409 | `record_not_editable` | A policy, rate or rule that is not a draft. (422 from `policies` and `rate-cards` `/request-approval`.) |
| 409 | `record_not_pending` | `/approvals/{id}/decide` on one that is already decided. |
| 422 | `policy_values_missing_for_activation` | `/policies/{id}/request-approval` with empty values. |
| 422 | `reference_costs_missing` | `/rate-cards/derive` before the cost of the billable AI actions is set. |
| 409 | `invoice_paid` | Void of a paid invoice. |
| 409 | `invoice_not_payable` | Payment of an invoice with nothing to pay. |
