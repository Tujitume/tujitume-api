# Commercial — Organization requests ("Start a Pilot" / "Request a Proposal")

The private form behind the website request. Base path `/api/v1/commercial/org`. Sanctum auth. The caller must be an organization user (`user_type_id` 4) with an active membership. **Read** endpoints: any member. **Write** endpoints: the account administrator only (the organization owner or an active `super_admin`). Pages: `/request/pilot` and `/request/proposal`.

No endpoint here ever returns a price.

| Method | Endpoint | Who | Description |
|---|---|---|---|
| GET | `/requests` | member | Where both requests stand. |
| GET | `/requests/{type}` | member | One request: the form, the answers to start from, and its state. |
| PUT | `/requests/{type}/draft` | admin | Save a draft. |
| DELETE | `/requests/{type}/draft` | admin | Start again from the prefilled answers. |
| POST | `/requests/{type}` | admin | Send the request (10/min). |

`type` is `pilot` or `proposal`; anything else is 404.

## States

| `state` | Meaning | `can_edit` |
|---|---|---|
| `new` | Not started (also when the last request was closed). | yes |
| `draft` | A draft is saved, nothing was sent yet. | yes |
| `submitted` | Sent. It may still be changed and sent again until staff start on it. | yes |
| `in_review` | Staff are preparing the proposal. | no |
| `proposal_sent` | The proposal is ready: show `proposal.url`. | no |
| `accepted` | Accepted; the contract is being launched. | no |
| `active` | The contract was launched. `can_start_new` is `true`: saving or sending opens a new request. | no |

A pilot and a proposal request are independent of each other. `draft_saved_at` is set while there are changes that were not sent yet, also on a `submitted` request. In a demo account the request belongs to the person, because the demo organization is deleted when the demo ends.

## GET /requests

```json
{
  "success": true,
  "message": "Requests.",
  "data": {
    "items": [
      {"type": "pilot", "state": "submitted", "reference": "LEAD-2026-000001", "can_edit": true, "can_start_new": false, "submitted_at": "2026-12-03T11:33:17+00:00", "draft_saved_at": null, "proposal": null},
      {"type": "proposal", "state": "proposal_sent", "reference": "LEAD-2026-000002", "can_edit": false, "can_start_new": false, "submitted_at": "2026-12-01T09:00:00+00:00", "draft_saved_at": null,
        "proposal": {"number": "PRP-2026-0001", "url": "https://…/proposal/{token}", "valid_until": "2027-01-02", "status": "sent"}}
    ],
    "can_manage": true
  }
}
```

- Always two items, `pilot` then `proposal`.
- `reference` is `null` when there is no request, or the last one was closed.
- `proposal` is set in `proposal_sent`, `accepted` and `active`. Its `status` is a plain string: `sent`, `accepted` or `expired`.
- `can_manage`: the caller is the account administrator. Show the form read-only when it is `false`.

## GET /requests/{type}

One row as above, plus:

```json
{
  "schema": [
    {"key": "organization", "label": "Organization", "fields": [
      {"id": "org", "type": "text", "label": "Organization name", "required": true, "max_length": 300},
      {"id": "orgType", "type": "select", "label": "Organization type", "required": true, "options": [{"value": "foundation", "label": "Foundation / grantmaker"}]}
    ]}
  ],
  "answers": {"org": "Green Fund", "orgType": "foundation", "workflows": ["eligibility", "scoring"], "rounds": 2},
  "step": 0,
  "organization": "Green Fund",
  "can_manage": true
}
```

| Key | Notes |
|---|---|
| `schema` | The form: sections with fields. **Build the page from it**, so a changed question needs no frontend release. Labels are English; translate by section key, field id and option value, and use the label when there is no translation. |
| `answers` | `{field id: value}`. `{}` when nothing is known. Starts from the account and organization, the website request (`country` from its time zone when nothing else says it), the other form's answers, and for an organization already working here its own activity. |
| `step` | The section the draft was saved on (0-based). 0 when there is no editable draft. |
| `organization` | Name of the caller's organization. |

Field keys:

| Key | Notes |
|---|---|
| `id`, `type`, `label` | `type`: `text`, `email`, `tel`, `textarea`, `number`, `date`, `select`, `checks` (several of `options`), `break` (a heading inside the section, no answer). |
| `required` | Present (`true`) when required. Hidden questions are never required. |
| `options` | `[{value, label}]` for `select` and `checks`. |
| `when` | `{field, in: […]}`: show only when the answer to `field` is (or contains) one of `in`. |
| `min`, `max`, `step` | Numbers. Whole numbers unless `step` is 0.5. |
| `max_length` | Texts: 300 (`text`, `tel`), 190 (`email`) or 3000 (`textarea`). |
| `hint`, `full`, `autocomplete` | Presentation: help text, full width, browser autofill. |

### What the form starts with

The first source that has a value wins, per question. Everything stays editable.

1. The draft, else the answers that were sent (while the request is open).
2. The account and organization: name, type, country, regions, sector, contact, phone.
3. The short website form: program type and needs.
4. The answers of the organization's other or earlier request.
5. The organization's activity on Tujitume in the last 12 months: programs, applications, busiest month, awards, team, reviewers, rounds.

## PUT /requests/{type}/draft

| Field | Required | Type |
|---|---|---|
| `answers` | must be present | object, may be empty |
| `step` | no | integer 0–20 |

200 → `{"draft_saved_at": "…", "reference": "LEAD-2026-000001"}`. Unknown fields and unusable values are dropped without an error; nothing is required. The first save opens the request when there is none.

## DELETE /requests/{type}/draft

200 → the `GET /requests/{type}` data, with the answers it starts from. A request that was already sent keeps its sent answers.

## POST /requests/{type}

| Field | Required | Type |
|---|---|---|
| `answers` | yes | object |
| `acknowledged` | yes | `true` (the customer confirms that they have checked the answers) |

201 → "Thank you. Your request was sent." with the `GET /requests/{type}` data (`state: "submitted"`).

What happens:

- The answers become the request staff see. The scope is written from them, unless staff already edited it.
- The customer is thanked by email the first time. Staff are told every time.
- An organization that has no type or sector yet gets the ones from the form.

### Rules for answers

| Type | Accepted |
|---|---|
| `text`, `tel` | ≤ 300 characters. HTML is removed. |
| `email` | valid, ≤ 190 characters. |
| `textarea` | ≤ 3000 characters. |
| `number` | 0–100,000,000 unless `min`/`max` say otherwise; whole, or halves where `step` is 0.5. |
| `date` | `YYYY-MM-DD`. |
| `select` | one of the option values. |
| `checks` | an array of option values. |

Answers to questions that are hidden by `when` are dropped.

## Errors

| HTTP | `errors.code` | When |
|---|---|---|
| 401 | — | Not signed in. |
| 403 | `forbidden` | Not an organization member. |
| 403 | `not_account_admin` | A member without the administrator role tries to write. |
| 404 | — | Other `type`, or the module is off. |
| 409 | `request_locked` | Draft or send after staff started on the request (`in_review`, `proposal_sent`, `accepted`). |
| 422 | `acknowledgement_required` | `acknowledged` is missing. |
| 422 | `validation_failed` | `errors.fields`: `{field id: ["message"]}`. |
| 422 | — | `answers` missing or not an object: `{message, errors: {answers: […]}}`. |
| 429 | — | Rate limit. |

```json
{"success": false, "message": "Please check the form.", "errors": {"code": "validation_failed", "fields": {"country": ["This is required."], "rounds": ["Enter a number between 0 and 20."]}}}
```

---

## Fields: pilot

Required fields are marked with `*`. Option values only; the labels come in `schema`.

### Organization (`organization`)

| Field | Type | Question | Values |
|---|---|---|---|
| `org` * | text | Organization name |  |
| `orgType` * | select | Organization type | `foundation`, `ngo`, `enterprise_support`, `accelerator`, `government`, `corporate`, `financial`, `investor`, `other` |
| `country` * | text | Country |  |
| `sector` | text | Sector |  |
| `contact` * | text | Your name |  |
| `email` * | email | Work email |  |
| `phone` | tel | Phone |  |
| `role` | text | Your role in the decision |  |

### Program (`program`)

| Field | Type | Question | Values |
|---|---|---|---|
| `programType` | select | Program type | `accelerator`, `impact`, `government`, `sme`, `corporate`, `foundation`, `other` |
| `activePrograms` | number | Programs running at the same time | 0–1,000 |
| `objectives` | textarea | Program objectives |  |
| `start` | date | Expected start date |  |
| `durationMonths` | number | Duration (months) | 1–120 |

### Volume (`volume`)

| Field | Type | Question | Values |
|---|---|---|---|
| `applications` | number | Applications expected | 0–10,000,000 |
| `beneficiaries` | number | Beneficiaries | 0–10,000,000 |
| `reviewers` | number | Reviewers | 0–10,000,000 |
| `users` | number | Team members using the platform | 0–10,000,000 |
| `documents` | number | Documents per application | 0–10,000,000 |
| `milestones` | number | Milestones per beneficiary | 0–10,000,000 |

### Workflow (`workflow`)

| Field | Type | Question | Values |
|---|---|---|---|
| `workflows` | checks | Which steps do you need? | `eligibility`, `scoring`, `disbursement`, `supplier`, `verification`, `reporting` |
| `rounds` | number | Review rounds | 0–20 |

### Technology (`technology`)

| Field | Type | Question | Values |
|---|---|---|---|
| `technology` | checks | Which of these do you need? | `data_migration`, `identity_checks`, `payment_rails`, `sso`, `reporting_exports` |
| `integrations` | textarea | Systems to connect |  |

### AI (`ai`)

| Field | Type | Question | Values |
|---|---|---|---|
| `aiFeatures` | checks | Which AI features interest you? | `ai_reviews`, `document_analysis`, `ocr`, `summaries` |
| `aiVolume` | text | Expected AI volume |  |

### Support (`support`)

| Field | Type | Question | Values |
|---|---|---|---|
| `support` | checks | Which support do you need? | `training`, `implementation_support`, `dedicated_account_management` |
| `responseExpectation` | text | Response time you expect |  |
| `notes` | textarea | Anything else we should know |  |

## Fields: proposal

Shown when: **(F)** `workflows` contains one of `milestones`, `disbursement`, `supplier`, `prerelease`, `midchecks`, `audits`. **(AI)** `reviewMode` is `assisted`, `first_pass`, `explore` or `advise`.

### Organisation (`organisation`)

| Field | Type | Question | Values |
|---|---|---|---|
| `org` * | text | Organisation name |  |
| `orgType` * | select | Organisation type | `foundation`, `ngo`, `enterprise_support`, `accelerator`, `government`, `corporate`, `financial`, `investor`, `other` |
| `country` * | text | Primary country of operation |  |
| `regions` | text | Other countries or regions |  |
| `sector` | text | Sectors or communities served |  |
| `contact` * | text | Your full name |  |
| `email` * | email | Work email |  |
| `role` * | text | Role / job title |  |
| `decisionRole` | select | Role in this decision | `final`, `budget`, `lead`, `technical`, `researching`, `other` |
| `problem` * | textarea | What would you most like to improve? |  |

### Usual capacity (`capacity`)

| Field | Type | Question | Values |
|---|---|---|---|
| `period` * | select | Reporting period for portfolio totals | `12m`, `3m`, `1m`, `custom` |
| `months` * | number | Number of months in custom period | 1–120. Shown when `period` is `custom` |
| `basis` * | select | What are these figures based on? | `actual`, `typical`, `forecast` |
| `periodNote` | text | Period or context |  |
| `programs` | number | Distinct programs managed in this period | 0–100,000,000 |
| `cycles` | number | Total application intake cycles in this period | 0–100,000,000 |
| `concurrent` | number | Most programs active at the same time | 0–100,000,000 |
| `duration` | number | Typical program duration, in months | 0–100,000,000, halves |
| `applications` | number | Total applications in this period | 0–100,000,000 |
| `awards` | number | New awardees / beneficiaries in this period | 0–100,000,000 |
| `peakMonth` | number | Applications in your busiest single month | 0–100,000,000 |
| `peakReview` | number | Most applications under review at once | 0–100,000,000 |
| `activeBeneficiaries` | number | Most beneficiaries monitored at once | 0–100,000,000 |
| `growth` | number | Expected application growth over the next 12 months (%) | 0–10,000 |
| `seasonality` | textarea | Seasonal peaks or unusual volumes |  |

### Workflows (`workflows`)

| Field | Type | Question | Values |
|---|---|---|---|
| `programTypes` | checks | Types of programs you manage | `grants`, `accelerator`, `loans`, `investment`, `scholarships`, `community`, `other` |
| `workflows` | checks | Workflows needed | `intake`, `eligibility`, `scoring`, `rounds`, `awards`, `milestones`, `disbursement`, `supplier`, `prerelease`, `midchecks`, `audits`, `reporting` |
| `staff` | number | Internal users needing access | 0–100,000,000 |
| `reviewers` | number | External reviewers needing access | 0–100,000,000 |
| `rounds` | number | Typical review rounds per application | 1–20 |
| `reviewsPerApp` | number | Reviewers assigned per application | 1–1,000 |
| `variability` | select | How similar are your program workflows? | `same`, `shared`, `different`, `undefined` |
| `approvals` | textarea | Approval structure or special rules |  |
| `milestones` | number | Typical milestones per awardee | 0–100,000,000. Shown when (F) |
| `payments` | number | Disbursement transactions per reporting period | 0–100,000,000. Shown when (F) |
| `verificationActions` | number | Verification / audit actions per reporting period | 0–100,000,000. Shown when (F) |
| `verificationMode` | select | How is verification usually performed? | `desk`, `field`, `both`, `undefined`. Shown when (F) |
| `fieldOwner` | select | Who carries out field verification? | `own`, `partner`, `help`, `na`. Shown when (F) |
| `supplierNeeds` | textarea | Supplier payment requirements | Shown when `workflows` contains `supplier` |
| `reporting` | textarea | Reporting and impact requirements |  |

### AI & systems (`ai`)

| Field | Type | Question | Values |
|---|---|---|---|
| `reviewMode` | select | Preferred application review approach | `human`, `assisted`, `first_pass`, `explore`, `advise` |
| `aiTasks` | checks | AI assistance you would like to explore | `eligibility`, `summaries`, `scoring`, `documents`, `ocr`, `reports`. Shown when (AI) |
| `aiApplications` | number | Applications needing AI per reporting period | 0–100,000,000. Shown when (AI) |
| `documents` | number | Typical documents per application | 0–100,000,000 |
| `pages` | number | Typical pages per document | 0–100,000,000 |
| `scans` | select | How often are documents scanned or photographed? | `rarely`, `some`, `most`, `unknown` |
| `languages` | text | Application and document languages |  |
| `aiControl` | select | Preferred control when AI credits run out | `approval`, `pause`, `recharge`, `payg`, `advise`. Shown when (AI) |
| `systems` | text | Tools you use today |  |
| `integrations` | checks | Connections or technical needs | `crm`, `accounting`, `payments`, `identity`, `sso`, `bi`, `api`, `branding` |
| `integrationDetails` | textarea | System names and integration expectations |  |
| `migration` | select | Data migration needed? | `none`, `active`, `history`, `unsure` |
| `records` | number | Approximate records to migrate | 0–100,000,000. Shown when `migration` is `active` or `history` |
| `dataNeeds` | textarea | Data, access or security requirements |  |

### Rollout & support (`rollout`)

| Field | Type | Question | Values |
|---|---|---|---|
| `readiness` * | select | What are you looking for? | `broad`, `pilot`, `scope` |
| `initialScope` * | select | Initial coverage | `one`, `selected`, `full`, `discovery` |
| `initialPrograms` | number | Programs in the initial rollout | 0–100,000,000 |
| `initialApps` | number | Applications expected in the initial rollout | 0–100,000,000 |
| `initialMonths` | number | Initial rollout / pilot period, in months | 1–120 |
| `start` | date | Target go-live date |  |
| `initialWorkflows` | textarea | Priority workflows for the first phase |  |
| `success` * | textarea | What would make this successful? |  |
| `support` | checks | Implementation & ongoing support | `configuration`, `migration`, `admin_training`, `staff_training`, `reporting`, `account_manager`, `launch` |
| `response` | select | Support availability needed | `business`, `extended`, `weekend`, `discovery` |
| `supportContext` | textarea | Time zones, training size or response expectations |  |
| `procurement` | select | Procurement / approval stage | `exploring`, `business_case`, `budget_approved`, `formal`, `ready` |
| `budget` | text | Indicative software budget & currency |  |
| `constraints` | textarea | Procurement deadlines or other constraints |  |
