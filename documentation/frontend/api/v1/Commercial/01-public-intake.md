# Commercial — Public intake and proposal acceptance

Unauthenticated. Base path `/api/v1/public/commercial`. Throttled (`throttle:6,1` per IP for submissions). **No endpoint here ever returns a price** except the proposal web view, which shows the approved, customer-facing proposal only.

## Endpoints

| Method | Endpoint | Description |
|---|---|---|
| GET | `/intake-config` | Texts and options for the "Start a Pilot" / "Request a Proposal" forms. |
| POST | `/leads` | Submit a qualification form. |
| GET | `/proposals/{token}` | Customer view of a sent proposal. |
| POST | `/proposals/{token}/accept` | Click-to-accept (records name, time, IP). |

---

## GET /intake-config

```json
{
  "success": true,
  "message": "Intake configuration.",
  "data": {
    "website_message": "Request a tailored proposal. Tujitume pricing is based on your program size, workflow, application volume, verification requirements, integrations and AI usage. Start with a focused pilot or request pricing for a broader rollout.",
    "sources": [
      {"value": "start_pilot", "label": "Start a Pilot", "description": "You are ready to test a defined program."},
      {"value": "request_proposal", "label": "Request a Proposal", "description": "You want scope and pricing first."}
    ],
    "captcha": {"provider": "none", "site_key": null},
    "honeypot_field": "website"
  }
}
```

`captcha.provider` is `none`, `recaptcha` or `turnstile`. When it is not `none`, send the widget token as `captcha_token`.

## POST /leads

Request body (JSON). The seven qualification areas are objects; unknown keys are ignored.

| Field | Required | Type | Notes |
|---|---|---|---|
| `source` | yes | string | `start_pilot` \| `request_proposal` |
| `organization.name` | yes | string ≤ 190 | |
| `organization.country` | yes | string ≤ 80 | |
| `organization.sector` | no | string ≤ 120 | |
| `organization.contact_name` | yes | string ≤ 120 | |
| `organization.contact_email` | yes | email | Disposable domains rejected (`errors.code = disposable_email`). |
| `organization.contact_phone` | no | string ≤ 40 | |
| `organization.contact_role` | no | string ≤ 120 | Decision-making role. |
| `program.type` | no | string | e.g. accelerator, impact, government, sme, corporate, other |
| `program.objectives` | no | string ≤ 2000 | |
| `program.expected_start_date` | no | date `YYYY-MM-DD` | |
| `program.duration_months` | no | integer 1–120 | |
| `program.active_programs` | no | integer 0–1000 | |
| `volume.applications` / `beneficiaries` / `reviewers` / `users` / `documents` / `milestones` | no | integer ≥ 0 | |
| `workflow.eligibility_screening` / `scoring` / `disbursement` / `supplier_payment` / `verification` / `reporting` | no | boolean | |
| `workflow.review_rounds` | no | integer 0–20 | |
| `technology.integrations` | no | string ≤ 1000 | |
| `technology.data_migration` / `identity_checks` / `payment_rails` / `sso` / `reporting_exports` | no | boolean | |
| `ai.ai_reviews` / `document_analysis` / `ocr` / `summaries` | no | boolean | |
| `ai.expected_volume` | no | string ≤ 500 | free text, e.g. "about 800 applications" |
| `support.training` / `implementation_support` / `dedicated_account_management` | no | boolean | |
| `support.response_expectation` | no | string ≤ 200 | |
| `notes` | no | string ≤ 5000 | |
| `consent` | yes | boolean `true` | Consent to be contacted. |
| `website` | — | string | Honeypot. Must be empty; when filled the API answers 201 but stores nothing. |
| `captcha_token` | when captcha on | string | |
| `utm` | no | object | `source`, `medium`, `campaign`, `term`, `content` |

### 201 Created

```json
{
  "success": true,
  "message": "Thank you for your interest in Tujitume.",
  "data": {
    "reference": "LEAD-2026-000042",
    "source": "start_pilot",
    "duplicate": false,
    "auto_reply": "Thank you for your interest in Tujitume. We prepare pricing around the actual program you intend to manage so that you pay for the capacity, workflows and support you need. We will first confirm your program scope, expected volume, review process, disbursement and verification requirements, integrations and anticipated AI usage. We will then provide a proposal covering implementation, the recurring subscription, included AI credits and options for additional prepaid credits or controlled pay-as-you-go usage."
  }
}
```

A second open submission from the same email for the same organization returns **200** with `duplicate: true` and the existing `reference` (no new lead, no second email).

### Errors

| HTTP | `errors.code` | When |
|---|---|---|
| 422 | `validation_failed` | Field errors in `errors.fields`. |
| 422 | `disposable_email` | Contact email uses a disposable domain. |
| 422 | `captcha_failed` | Captcha missing or rejected. |
| 422 | `consent_required` | `consent` not `true`. |
| 429 | — | Rate limit. |

---

## GET /proposals/{token}

The shareable web view. Only sent, accepted or expired proposals are visible; any other token is 404.

```json
{
  "success": true,
  "message": "Proposal.",
  "data": {
    "number": "PRP-2026-0007",
    "version": 1,
    "status": {"value": "sent", "label": "Sent", "color": "info"},
    "organization_name": "Acme Foundation",
    "currency": "USD",
    "valid_until": "2026-12-31",
    "can_accept": true,
    "sections": [
      {"key": "pilot_scope", "title": "Pilot scope", "body": "…", "items": []},
      {"key": "implementation", "title": "Implementation", "lines": [{"description": "Implementation fee (one time)", "normal_price": {"amount_minor": 250000, "currency": "USD", "display": "USD 2,500.00"}, "pilot_price": null, "kes_display": "KES 322,500"}]},
      {"key": "subscription", "title": "Subscription", "lines": []},
      {"key": "included_ai_allowance", "title": "Included AI allowance", "items": [{"label": "Credits per month", "value": "200"}]},
      {"key": "additional_ai_usage", "title": "Additional AI usage", "lines": []},
      {"key": "controls", "title": "Controls", "items": []},
      {"key": "pilot_terms", "title": "Pilot terms", "items": []}
    ],
    "pdf_url": "https://…/proposal.pdf?signature=…",
    "fx": {"base": "USD", "quote": "KES", "rate": "129.0000", "as_of": "2026-11-30"}
  }
}
```

No cost, factor, margin or provider data is ever present.

## POST /proposals/{token}/accept

| Field | Required | Type |
|---|---|---|
| `name` | yes | string ≤ 120 (the person accepting) |
| `title` | no | string ≤ 120 |
| `email` | yes | email |
| `agree` | yes | boolean `true` |

200 → `data` is the proposal view with `status.value = "accepted"`. Errors: `409 proposal_not_acceptable` (not in `sent`, or past `valid_until`), `422 validation_failed`.
