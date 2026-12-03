# Commercial — Website request, account link and proposal acceptance

Unauthenticated endpoints. **None of them ever returns a price**, except the proposal web view, which shows a sent, customer-facing proposal only.

| Method | Endpoint | Limit | Description |
|---|---|---|---|
| GET | `/api/v1/public/commercial/intake-config` | 60/min | Texts and captcha settings for the website form. |
| POST | `/api/v1/contact/request-demo` | 10/min | The short website form. Pilot and proposal requests open the customer's account. |
| GET | `/api/v1/organization-invitations/{token}` | 30/min | Who an account link is for. |
| POST | `/api/v1/organization-invitations/resend` | 5 per 10 min | "Email me a new link". |
| POST | `/api/v1/organization-invitations/accept` | — | Choose a password (opens the account). |
| GET | `/api/v1/public/commercial/proposals/{token}` | 60/min | Customer view of a sent proposal. |
| POST | `/api/v1/public/commercial/proposals/{token}/accept` | 10/min | Click-to-accept (records name, time, IP). |
| GET | `/api/v1/public/commercial/files/{type}/{id}` | 60/min | PDF download. Signed links only (10 minutes); they come as `pdf_url` or `url` in other answers. |

> **Removed:** `POST /api/v1/public/commercial/leads` (the public 7-step form) answers **404**. Use `POST /api/v1/contact/request-demo` for the short form and, after sign-in, [the private request form](05-organization-requests.md). Requests that were sent through the old form are kept: they count as submitted, and staff and the customer see their answers in the new form.

---

## GET /public/commercial/intake-config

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

`captcha.provider` is `none`, `recaptcha` or `turnstile`. When it is not `none`, send the widget token as `captcha_token` with pilot and proposal requests.

## POST /contact/request-demo

The only public form. It does not use the module envelope.

| Field | Required | Type | Notes |
|---|---|---|---|
| `name` | yes | string ≤ 150 | The person asking. |
| `org` | yes | string ≤ 255 | Organization name. |
| `email` | yes | email ≤ 191 | Work email. Disposable domains are rejected for pilot and proposal requests. |
| `request_type` | yes | string | `pilot` (Start a Pilot) \| `proposal` (Request a Proposal) \| `demo` \| `info`. Old values still work: `trial` → `pilot`, `consultation` → `proposal`, `meeting` → `info`. |
| `program_industry_id` | no | integer | An existing program industry. |
| `notes` | no | string ≤ 5000 | Filled into the private form. |
| `timezone` | no | IANA name | e.g. `Africa/Nairobi`. |
| `website` | — | string | Honeypot. Must be empty; when filled the API answers 201 and stores nothing. |
| `captcha_token` | when captcha is on (pilot, proposal) | string | |

### 201 Created

```json
{"message": "Thank you. We emailed a link to amina@greenfund.org. Open it to choose a password and complete your pilot request.", "link_sent": true}
```

| `link_sent` | Meaning |
|---|---|
| `true` | The email holds the link to the customer's account and the private form. Tell them to check their inbox. |
| `false` | The plain confirmation was emailed: `demo` or `info`, the module is off, or the account could not be opened (staff see the request and send the link). |
| absent | Honeypot answer. |

### What a pilot or proposal request does

| The email address | Result | Link in the email |
|---|---|---|
| is new | Opens a user (organization type 4, no password), an organization, a workspace (a unique address name) and the owner's `super_admin` membership. | Choose a password: `/organization-invitations/accept?token=…&next=%2Frequest%2Fpilot`. Works for 14 days. |
| has an account opened this way, never claimed | A fresh link. The earlier one stops working. | Choose a password. |
| is the account administrator of an organization | Nothing new is opened. | Sign in: `/request/pilot` or `/request/proposal`. |
| belongs to a team member, or to another kind of account | Refused (409, below). | — |

- The email goes out once. No separate confirmation email is sent.
- The link opens on the customer's workspace address when the workspace has one, otherwise on the main site.
- A pilot and a proposal request may be open at the same time. A closed request does not block a new one.
- An account nobody opened and that holds nothing is removed after 60 days, so the email address and the workspace name are free again. The request stays.

### Errors

Errors are `{"message": "…", "code": "…"}`.

| HTTP | `code` | When | Extra |
|---|---|---|---|
| 409 | `request_already_open` | One open request per kind for the same email, account or organization. For pilot and proposal requests the link is emailed again (at most every 10 minutes); `message` says so. | `status`: where that request stands (a lead status, or the demo request's status) |
| 409 | `email_in_use` | The address belongs to another kind of account (not an organization). | |
| 409 | `not_account_admin` | The address belongs to a team member. The organization's account administrator has to send the request. | |
| 422 | `disposable_email` | Disposable email domain. | `errors.email` |
| 422 | `captcha_failed` | Captcha missing or rejected. | |
| 422 | — | Ordinary field validation: `{message, errors: {field: […]}}`. | |
| 429 | — | Rate limit. Every endpoint here counts on its own. | |
| 500 | — | `{"message": "Something went wrong, please try again later."}` | |

`email_in_use`, `not_account_admin`, `disposable_email` and `captcha_failed` exist only while the module is on. With the module off the form still stores the request and emails the plain confirmation.

---

## Organization invitations

The link in the email opens `/organization-invitations/accept?token={64 letters and digits}&next=/request/pilot`. Invitations of team members and reviewers use the same page and endpoints. These endpoints do not use the module envelope.

### GET /organization-invitations/{token}

Call it first: the page asks only for what is missing.

```json
{
  "data": {
    "email": "amina@greenfund.org",
    "first_name": "Amina",
    "organization_name": "Green Fund",
    "expired": false,
    "password_only": true,
    "can_resend": true,
    "next": "/request/pilot"
  }
}
```

| Field | Account opened by a website request | Invited team member or reviewer |
|---|---|---|
| `password_only` | `true`: ask only for the password | `false`: also ask for display name and phone |
| `can_resend` | `true`: offer "Email me a new link" when `expired` | `false` |
| `next` | `/request/pilot` or `/request/proposal` | `null` |

`404 {message, code: "invitation_invalid"}`: unknown, replaced by a newer link, or already used.

### POST /organization-invitations/resend

Body: `{"token": "…64…"}`. For an expired link: emails a new one to the account's own address.

- 200 `{"message": "We emailed you a new link. It can take a few minutes to arrive."}` (not emailed again when one went out in the last 10 minutes).
- 422 `{message, code: "invitation_not_renewable"}`: used, unknown, or not an account opened by a request.

### POST /organization-invitations/accept

| Field | Required | Type |
|---|---|---|
| `token` | yes | 64 characters |
| `password`, `password_confirmation` | yes | min 8, upper and lower case, a number |
| `display_name` | team members and reviewers only | string ≤ 255 |
| `phone` | team members and reviewers only | string ≤ 20 |
| `image` | no | jpg, jpeg, png or webp ≤ 2 MB (multipart) |

200 `{"message": "Organization invitation accepted successfully.", "user": {…}}`. The password is set, the email counts as verified, and the link cannot be used again. Then sign in as usual (`POST /api/v1/login` with `email`, `password`, `browserLoginCheck: 1`) and open `next`.

422 `{"message": "This invitation is invalid or has expired."}`, or field validation `{message, errors}`.

---

## GET /public/commercial/proposals/{token}

The shareable web view, page `/proposal/{token}`. Any other token is `404 not_found`.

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
    "accepted_at": null,
    "accepted_by": null,
    "sections": [
      {"key": "pilot_scope", "title": "Pilot scope", "body": "…", "items": [{"label": "Included", "value": "…"}]},
      {"key": "implementation", "title": "Implementation", "body": null, "lines": [{"description": "Implementation: onboarding, program configuration, workflow setup, training and data preparation (one time)", "normal_price": {"amount_minor": 250000, "currency": "USD", "display": "USD 2,500.00", "kes_minor": 32250000, "kes_display": "KES 322,500.00"}, "pilot_price": null, "pilot_price_expires_at": null, "recurring": false, "billing_period": null}]},
      {"key": "subscription", "title": "Subscription", "body": null, "lines": [], "items": []},
      {"key": "included_ai_allowance", "title": "Included AI allowance", "items": [{"label": "Credit quantity", "value": "200 credits per month"}]},
      {"key": "additional_ai_usage", "title": "Additional AI usage", "lines": [], "items": []},
      {"key": "controls", "title": "Controls", "items": []},
      {"key": "pilot_terms", "title": "Pilot terms", "items": []}
    ],
    "pdf_url": "https://…/proposal.pdf?signature=…",
    "fx": {"base": "USD", "quote": "KES", "rate": "129.0000", "as_of": "2026-11-30"}
  }
}
```

- `body` can hold line breaks.
- Section titles follow the request. A pilot (also a proposal request with `readiness` = `pilot`) reads "Pilot scope" and "Pilot terms"; any other proposal request, and a renewal, reads "Scope" and "Terms". Use `key` in code and show `title`.
- A renewal without new setup work has no `implementation` section.
- No cost, factor, margin or provider data is ever present.

**Versions.** The link stays the same for the customer:

| The link belongs to | Shows |
|---|---|
| the current version (sent, accepted or expired) | that version |
| an earlier version, and a newer one was sent | the newer version |
| an earlier version, and the newer one is not sent yet | the earlier version with `status` `{value: "superseded", label: "Being updated", color: "neutral"}` and `can_accept: false` |

## POST /public/commercial/proposals/{token}/accept

| Field | Required | Type |
|---|---|---|
| `name` | yes | string ≤ 120 (the person accepting) |
| `title` | no | string ≤ 120 |
| `email` | yes | email ≤ 190 |
| `agree` | yes | boolean `true` |
| `version` | no | integer: the `version` that was read. Always send it. Without it, the version the link belongs to is meant. |

200 → `data` is the proposal view with `status.value = "accepted"`.

| HTTP | `errors.code` | When |
|---|---|---|
| 404 | `not_found` | Unknown token. |
| 409 | `proposal_replaced` | A newer version was sent since the page was opened. Load the proposal again and ask the customer to read it. |
| 409 | `proposal_not_acceptable` | Not `sent` any more (accepted, expired, being updated), or past `valid_until`. |
| 422 | — | Field validation `{message, errors: {field: […]}}`. |

After acceptance:

- A customer whose account was never opened (or who has none yet) is emailed the link to it. A demo customer gets the link to register their own organization.
- The contract is prepared by itself with the accepted terms (`contracts.auto_create`). Staff only launch it.
