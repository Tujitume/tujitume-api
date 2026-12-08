## Commercial onboarding (S1)

### F-100 · Low · SPEC-GAP · No-price auto-reply is sent only after the private request form
- **Step:** S1.1r (KNOWN)
- **Steps to reproduce:** `POST /api/v1/contact/request-demo` with `request_type: proposal` for a new email.
- **Expected (design):** the requester gets the no-price auto-reply ("Thank you for your interest") with the request.
- **Actual:** only the set-password email (`commercial.request_link`) is sent. The auto-reply (`commercial.lead_received`) goes out when the customer submits the private request form (`POST /api/v1/commercial/org/requests/proposal`). `app/Modules/Commercial/Intake/CustomerRequests.php:101-119`, `app/Modules/Commercial/Pricing/LeadService.php` (notifySubmitted).
- **Impact:** a requester who never sets a password never receives the auto-reply.
- **Suggested fix:** confirm which is intended; if the design stands, send `lead_received` from `RequestAccounts::open`.

### F-101 · Low · SPEC-GAP · Website request throttle is 10 a minute, not 5
- **Step:** NEG-1.5 (KNOWN), NEG-1.5a shows today's behaviour.
- **Steps to reproduce:** send 11 requests to `POST /api/v1/contact/request-demo` from one IP within a minute.
- **Expected:** the 6th request gets 429.
- **Actual:** the 11th gets 429 (`throttle:10,1,request-demo`, `routes/api/v1/public.php:108`).
- **Impact:** a bot can open twice as many unclaimed accounts per IP as designed.
- **Suggested fix:** `throttle:5,1,request-demo` if 5 is the decision.

### F-102 · Low · SPEC-GAP · A duplicate request is refused (409), not flagged
- **Step:** NEG-1.3 (KNOWN), NEG-1.3a.
- **Steps to reproduce:** send the same proposal request twice for one email.
- **Expected:** the second is accepted and flagged as a duplicate within 24 h.
- **Actual:** 409 `request_already_open` while a lead of the same source is open; no time window, no flag; the link is re-sent after 10 minutes (`app/Modules/Commercial/Intake/RequestAccounts.php:62-69,210-224`).
- **Impact:** none for data quality (better than the design); the design and the help text should say so.
- **Suggested fix:** update the design.

### F-103 · Low · SPEC-GAP · The first staff scope is version 2
- **Step:** S1.3b (KNOWN), S1.3c.
- **Expected:** staff create scope v1.
- **Actual:** the customer's form submit already creates an automatic scope v1 (`app/Modules/Commercial/Intake/AutoScope.php:22-30`); the staff scope is v2.
- **Impact:** none; the console shows two versions.
- **Suggested fix:** update the design (or label the automatic scope "from the request form").

### F-104 · Low · SPEC-GAP · Sending an unapproved proposal answers 409
- **Step:** NEG-2.6 (KNOWN), NEG-2.6a.
- **Expected:** 422.
- **Actual:** 409 `proposal_not_approved` (`app/Modules/Commercial/Pricing/ProposalService.php:170-172`, default status of `Responds::domain`).
- **Impact:** the frontend must handle 409 here.
- **Suggested fix:** map `proposal_not_approved` to 422 in `ErrorCatalog::STATUS`, or update the design.

### F-105 · Low · SPEC-GAP · The contract is created on acceptance; "create contract" answers 409
- **Step:** S1.9 (KNOWN), S1.9a.
- **Expected:** staff create the contract after acceptance (201, pending, checklist shows the missing org link).
- **Actual:** `commercial.contracts.auto_create` creates it when the customer accepts; `POST /contracts` → 409 `contract_exists`. Its organization is already linked (the website request opened the account), so the checklist is complete (`app/Modules/Commercial/Pricing/ContractService.php:41-101`).
- **Impact:** none; the console flow differs from the design.
- **Suggested fix:** update the design.

### F-106 · Low · SPEC-GAP · Workspace slug is the full organization name, and the account is opened by the request
- **Step:** S1.10 (KNOWN), S1.10d.
- **Expected:** the PO registers user, organization and workspace `hff` after the contract.
- **Actual:** the website request already opened user, organization and workspace; the PO only sets a password (`POST /api/v1/organization-invitations/accept`, no token returned). Workspace slug = `Str::slug(org)` = `harvest-forward-foundation` (`app/Modules/Commercial/Intake/RequestAccounts.php:273-296`).
- **Impact:** none functional; workspace URLs are long.
- **Suggested fix:** update the design or let the customer pick the slug.

### F-107 · Medium · SPEC-GAP · Launch gives 75 starter credits for 7 days; first invoice due in 7 days
- **Step:** S1.11 (KNOWN), S1.11a.
- **Expected:** launch allots the 300 included credits; the first invoice is due in 14 days.
- **Actual:** launch allots 25% (75 credits, expiring after 7 days) until the first invoice is paid; the invoice is due in 7 days (`app/Modules/Commercial/Credits/AllotmentService.php:43-73`, `app/Modules/Commercial/Billing/InvoiceBuilder.php:100-125`, `config/commercial.php` `starter`).
- **Impact:** a customer who pays late has AI paused after 75 credits, and under `enforce` AI pauses with `invoice_overdue` after day 7.
- **Suggested fix:** confirm the starter rule with the business and update the design and the customer copy.

### F-108 · Medium · BUG · After the first payment the period shows 75 of 375 credits used
- **Step:** S1.12 (KNOWN), S1.12a.
- **Steps to reproduce:** launch a contract with 300 included credits, record the full payment of the first invoice without using any AI, `GET /api/v1/commercial/org/credits`.
- **Expected:** available 300, used 0, total 300.
- **Actual:** available 300, used 75, total 375: the expired starter allotment's `credits_total` counts in the period total but not in the remaining credits (`app/Modules/Commercial/Credits/ThresholdAlerts.php:25-39`, `AllotmentService.php:118-126`, `CreditLedger.php:149-168`).
- **Impact:** the customer sees 20% used on day one; the 70/85/100% alerts fire 75 credits early.
- **Suggested fix:** exclude the replaced starter allotment from the period total (or count only its consumed credits).

### F-109 · Low · SPEC-GAP · Invoice emails go only to account admins with a password, never to the billing email
- **Step:** S1.11 (the invoice email reaches po@hff.test only because the PO claimed the account in S1.10b).
- **Expected:** invoices go to the contract's billing contact.
- **Actual:** `billing_email` is required by the launch checklist but never used to send; `CommercialNotifier` skips users without a password (`app/Modules/Commercial/Notifications/CommercialNotifier.php:97-104`, `InvoiceBuilder.php:100-125`).
- **Impact:** a customer who has not set a password gets no invoice, alert or reminder email.
- **Suggested fix:** also send customer billing emails to `billing_email`.

### F-110 · Low · SPEC-GAP · There is no `document_page` credit action
- **Step:** S1.3g (KNOWN); workaround S1.3w makes `document_analysis` billable at 2 credits per page.
- **Expected (A.2):** the rate card has `application_review` 20 and `document_page` 2 credits.
- **Actual:** metering emits `document_analysis` / `ocr_page`, both non-billable by default (migration `2026_12_01_000004_seed_commercial_reference_data.php:19-34`); `usage_period` cannot equal the contract term (monthly, quarterly or annual only).
- **Impact:** document pages are free unless staff make those actions billable.
- **Suggested fix:** decide whether document pages are billed and name the action in the design.
