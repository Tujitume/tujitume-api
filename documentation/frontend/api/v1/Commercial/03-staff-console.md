# Commercial: staff console API

Base path: `/api/v1/commercial/admin`. These endpoints are for internal staff only, and responses include costs, factors and margins.

## Authentication

Sign in to the admin panel first. The API uses that session, so send `X-CSRF-TOKEN` on every mutating request. The Blade console at `/admin/commercial` does this already.

| Code | When |
|---|---|
| 401 `unauthenticated` | No admin session. |
| 403 `forbidden` | The admin lacks the required commercial permission. |

The three permissions are `manage`, `approve` and `finance`. Assign them with `php artisan commercial:staff <email> <permission>`.

## Endpoints

| Method | Endpoint | Permission | Notes |
|---|---|---|---|
| GET | `/me` | any | Returns the admin's permissions and the current flags. |
| GET | `/leads?status=&source=&q=&page=&export=csv` | manage | Paginated; `export=csv` downloads a file. |
| GET / PATCH | `/leads/{id}` | manage | PATCH fields: `status` (`lost` needs `lost_reason`), `owner_admin_id`, `staff_notes`, `integration_tags[]`, `organization_id`. |
| POST | `/leads/{id}/scopes` | manage | Versioned scoping session. See [scope body](#scope-body). |
| GET / POST | `/time-entries` | manage | POST body: `type` (implementation, support, account_management, custom_work), `role`, `hours`, `entry_date`, `lead_id`, `organization_id`, `contract_id`, `is_recurring_custom`, `note`. |
| PATCH / DELETE | `/time-entries/{id}` | manage | Changes are audited. |
| POST | `/calculator/run` | manage | Runs the calculator and stores nothing. Body: [calculator input](#calculator-input). |
| POST | `/calculator/save-to-proposal`, `/proposals` | manage | Body is the calculator input plus `lead_id`. Creates a draft. |
| GET | `/proposals?status=&lead_id=` | manage | Paginated. |
| GET | `/proposals/{id}` | manage | Includes `internal` (calculator snapshot, margin snapshot, violations, bundle options, concessions, approvals), `customer_preview` and `versions`. |
| PATCH | `/proposals/{id}` | manage | Edits in place while draft, changes requested or rejected. An approved or sent proposal gets a **new version** and the old one becomes `superseded`. |
| POST | `/proposals/{id}/submit-for-approval` | manage | 422 `proposal_blocked` or 422 `concession_required`, with `errors.violations`. |
| POST | `/proposals/{id}/approve` | approve | Four-eyes: 403 `four_eyes` for the preparer; 422 `policy_values_missing`. Approving also approves the attached concessions. |
| POST | `/proposals/{id}/reject`, `/request-changes` | approve | `comment` is required. |
| POST | `/proposals/{id}/send` | manage | Optional body: `{email}`. Emails the share link and creates the PDF. |
| POST | `/proposals/{id}/accept` | manage | Records an acceptance received outside the link. Body: `{name, title?, email?}`. |
| GET | `/proposals/{id}/pdf` | manage | Returns `{url}`, a signed link valid for 10 minutes. |
| GET | `/proposals/{id}/preview` | manage | Returns exactly the customer view. |
| GET | `/approvals?all=1` | manage | Open approvals by default. Subject types: proposal, policy, rate_card, ai_cost_rate, allocation_rule, credit_adjustment. |
| POST | `/approvals/{id}/decide` | approve | Body: `{decision: approved\|rejected, comment?}`. Not for proposals (422 `use_proposal_endpoint`). |
| GET | `/concessions?status=&type=` | manage | Concession register. |
| GET / POST | `/contracts` | manage | POST body: `{proposal_id, organization_id, start_date?, end_date?, billing_contact_user_id?, billing_email?}`. Needs an accepted proposal. |
| GET / PATCH | `/contracts/{id}` | manage | GET includes the checklist, balance, usage and pilot review. PATCH changes billing contact, `end_date`, `review_due_at`, `organization_id`, `control_mode`, `monthly_cap_minor` and `credit_terms`. All changes are audited. |
| POST | `/contracts/{id}/launch` | manage | 422 `launch_checklist_incomplete`. Launch allots included credits, issues the first invoice and creates the pilot review. |
| POST | `/contracts/{id}/suspend\|resume\|end` | manage | 409 `invalid_transition`. |
| GET | `/contracts/{id}/pilot-review` | manage | Report: scope vs usage, credits, AI economics, support hours vs assumed, concessions. |
| POST | `/contracts/{id}/pilot-review/complete` | manage | `{outcome_notes}`. |
| POST | `/contracts/{id}/renewal-draft` | manage | Creates a draft proposal and returns suggestions. The pilot discount is never carried over. |
| GET | `/contracts/{id}/ledger` | manage | Append-only ledger. |
| POST | `/contracts/{id}/credits/adjust` | manage | `{source: goodwill\|adjustment, credits, reason, expires_at?}`. Creates an approval request; it runs when a different approver approves it. |
| POST | `/credits/reconcile` | finance | Returns `{drift: [...]}`. |
| GET | `/costing/{kind}` | manage, finance | `kind`: cost-items, staff-rates, ai-cost-rates, allocation-rules, action-types. |
| POST / PATCH | `/costing/{kind}[/{id}]` | finance | Amounts are decimal **strings** in USD, stored as micros. Approved rates and rules return 409 `record_not_editable`: create a new version instead. |
| POST | `/costing/{ai-cost-rates\|allocation-rules}/{id}/request-approval` | finance | |
| GET / POST | `/policies` | GET: manage, finance · POST: finance | POST creates a new draft version (a copy of the newest version, with the body applied). The response includes `missing[]`. |
| PATCH | `/policies/{id}` | finance | Draft only. |
| POST | `/policies/{id}/request-approval` | finance | 422 `policy_values_missing_for_activation`. |
| GET | `/rate-cards` | manage, finance | |
| POST | `/rate-cards/derive` | finance | 422 `reference_costs_missing`. |
| POST | `/rate-cards/{id}/request-approval` | finance | |
| GET | `/invoices`, `/invoices/{id}`, `/invoices/{id}/pdf`, `/payments`, `/fx-rates` | manage, finance | |
| POST | `/invoices` | finance | Manual invoice. Body: `{contract_id, issue?, lines:[{description, kind?, quantity?, unit_price_minor}]}`. |
| POST | `/invoices/{id}/issue`, `/invoices/{id}/void` | finance | Void needs `{reason}`; a paid invoice returns 409. |
| POST | `/invoices/{id}/payments` | finance | `{amount_minor, method: bank\|manual\|mpesa, reference?, received_at?}`. |
| POST | `/fx-rates` | finance | `{rate}` in KES per USD (string). |
| GET | `/reports/margin?group_by=customer\|program\|action&from&to&export=csv` | manage | |
| GET | `/reports/usage-classes`, `/reports/free-tier`, `/reports/credits` | manage | |
| GET | `/reports/evidence?export=csv` | manage | Evidence pack for future tiers. |
| GET | `/reports/usage-events?organization_id&usage_class&action_type` | manage | |
| GET | `/health` | manage | Flags, metering failures, ledger drift. |
| GET | `/audit?subject_type&subject_id` | manage | Append-only audit log. |

### Scope body

| Field | Notes |
|---|---|
| `summary`, `minimum_outcome` | Text. |
| `inclusions[]`, `exclusions[]`, `third_party_dependencies[]` | Lists. |
| `volumes` | `{normal\|high\|exceptional: {applications, documents, users, reviewers, review_rounds, milestones, verification_actions, ai_actions: {action_type: units}}}` |
| `custom_development_items[]` | Each item is `{description}` and is always priced separately. |
| `integrations[]` | List. |
| `ai_control_preference` | |

## Calculator input

| Field | Type | Notes |
|---|---|---|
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
| `custom_development[]`, `integrations[]`, `support_addons[]` | `{description, price_minor[, is_recurring]}` | |
| `concessions[]` | `{violation_code, reason, expires_at, strategic_reason?, standard_value?, agreed_value?, commitment?}` | |
| `commitment` | object | Binding usage commitment, required for volume pricing. |
| `cost_components` | `{direct_provider, ocr_document_tools, retries_storage_monitoring, billing_support}` | Decimal strings. Unit economics, as in the [golden example](04-golden-example.md). |
| `content` | `{pilot_scope, implementation, subscription, support_level, capacity, renewal_method, scope_change_process}` | Texts the customer sees. |
| `pilot_start`, `pilot_end`, `valid_until`, `review_after_days` | | `review_after_days` is 60–90. |

### Output (abridged)

```json
{
  "currency": "USD",
  "policy": {"id": 3, "version": 2, "status": "active", "missing": []},
  "factors": {"prepaid": "2.0000", "prepaid_markup_pct": "100.0", "prepaid_margin_pct": "50.0", "payg": "2.2500", "payg_markup_pct": "125.0", "payg_margin_pct": "55.6"},
  "unit_economics": {"loaded_cost": "100.00", "prepaid_price": "200.00", "prepaid_profit": "100.00", "payg_price": "225.00", "payg_profit": "125.00", "credits_consumed": "200.0000", "payg_amount": "225.00"},
  "credits": {"credit_value": "1.0000", "payg_price_per_credit": "1.1250", "rate_lines": [{"action_type": "application_review", "reference_loaded_cost_micros": 1000000, "credits_per_unit": "2.0000"}]},
  "implementation": {"cost": "1000.00", "recommended_minor": 183400, "proposed_minor": 250000, "proposed_margin_pct": "60.0"},
  "subscription": {"cost_base": "…", "recommended_floor_minor": 100000, "proposed_minor": 150000, "proposed_margin_pct": "…"},
  "bundles": [{"name": "200 credits", "credits": "200.0000", "factor": "2.0000", "price_minor": 20000, "price_per_credit": "1.0000", "margin_pct": "50.0"}],
  "scenarios": {"normal": {"credits_needed": "160.0000", "overage_credits": "0.0000", "revenue_minor": 150000, "cost_minor": 0, "margin_pct": "…", "at_exhaustion": "…"}},
  "invoices": {"first_minor": 400000, "first_with_one_bundle_minor": 420000, "first_with_equivalent_payg_minor": 422500},
  "violations": [{"code": "pilot_discount", "severity": "needs_approval", "message": "…", "field": "subscription.pilot_minor", "concession_type": "discount", "covered": false}]
}
```

### Violation codes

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
