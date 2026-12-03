# Commercial Module — Open Questions (Gate 1)

**All questions answered 2026-11-30: "approve defaults" (recommended default for every item). Answers are recorded in DECISIONS.md.**

Q-STAFF (permissions), Q-ROLES and Q-INTAKE were superseded on 2026-12-03: see D-016 to D-018 in [DECISIONS.md](DECISIONS.md).

## Blocking structure questions (new, from discovery)

### Q-CONFLICT — committed merge-conflict markers · answered (default)
Found: `ProgramApplicationController.php:543-547` (commit `573b2de`) does not parse.
Options: (a) I fix it as `if (! $knockedOut) AiReviewDispatcher::safely($application, false, Auth::id());` (b) you fix it.
Recommended: (a). This is a core file, so it needs your approval.

### Q-STAFF — staff console and permissions · answered (default)
Found: platform staff are rows in `admins` (session guard, Blade panel at `/admin`), with no roles at all. They are not type-7 users. The React app has no admin console.
Options:
- (a) Build the staff console as Blade pages in the existing admin panel. Add a `commercial_staff_permissions` table (admin_id × manage|approve|finance), seeded so existing admins get `manage`.
- (b) Build a new admin area in the React app, with sanctum auth for admins.
Recommended: (a). It reuses the existing login and layout and sits next to Demo Requests. The four-eyes rule needs at least two admins holding `approve`.

### Q-INTAKE / Q-QUOTE — existing demo-request flow and calculator · answered (default)
Found: `POST /contact/request-demo` already takes pilot and proposal requests. `ProposalQuote` (floats, no AI credits, no approvals) already prices them in the admin.
Recommended:
- Keep the endpoint and add `POST /api/v1/public/commercial/leads` with the seven qualification areas.
- Pilot and proposal submissions on the old endpoint also create a lead (seam S9).
- Retire the old quote calculator for new quotes. Old quotes stay read-only and there is a link to "Open in Commercial".

### Q-SUBGATE — active contract counts as a plan · answered (default)
Found: `SubscriptionAccess` returns 402 for program organizations that have no Silver/Gold/Platinum row.
Recommended: seam S7, where an `active` commercial contract satisfies `active()`. Silver/Gold/Platinum stays for entrepreneur and investor accounts.

### Q-PDF — server PDF library · answered (default)
Found: no server-side PDF library; PDFs are made in the browser today.
Options: (a) add `dompdf/dompdf`, and store files privately on S3 with temporary URLs (b) HTML web view plus browser print.
Recommended: (a).

### Q-MPESA — M-Pesa payment scope (requirement 13) · answered (default)
Recommended:
- New `Commercial\Org\CommercialMpesaController@initiate_payment`, using the same LIPR STK URL with the platform wallet.
- Dedicated signed callback `/api/lipr-callback/commercial`, plus a status poll.
- It is used to pay commercial invoices: the subscription, implementation fee and bundle invoices.
- The KES amount comes from a USD→KES rate snapshot stored on the invoice (STK amount = `ceil`, whole shillings).
- Fees: does the customer pay the M-Pesa gateway and platform fee gross-up (`CheckoutAmountCalculator::mpesa`), or does Tujitume absorb it? Recommended: absorb it (an invoice is the amount owed). Please confirm.

### Q-AMARI — is Amari chat metered? · answered (default)
Found: Amari is logged in `amari_usage_logs` and labelled "not billed".
Recommended: meter it as `usage_class=system`, non-billable, with cost recorded. Add the seam later, not in the MVP.

### Q-UNITS — what one review consumes · answered (default)
Recommended: `application_review` is charged per application (one charge per successful review). Chunk, repair and failed calls are cost-only and roll into that event's loaded cost. OCR and extraction are metered at cost 0 (local) and charge 0 credits unless policy says otherwise.

## Seeded questions (Appendix B)

| ID | Question | Recommended default |
|---|---|---|
| Q-CREDIT | Credit unit | 1 credit = 1.00 USD of prepaid-rate value |
| Q-MARGIN / Q-MINSUB | min_gross_margin_pct, impl_target_margin_pct, contingency_pct, minimum subscription (USD and KES) | **No default is invented.** Approval stays blocked until you set them. 50% is a starting point only. |
| Q-ALLOC | Allocation basis | pct_of_direct cost, trued up per period. **Percentages are needed from you** (the golden example implies 10/60 ≈ 16.7% and 15/60 = 25%, plus OCR at 15/60). |
| Q-REFCOST | Reference loaded cost per action, while AI runs on free tiers | A paid-provider-equivalent reference. **Values are needed per action type.** |
| Q-ROLES | Who prepares and who approves; four-eyes? | Yes, four-eyes: the approver ≠ the preparer |
| Q-PAYRAILS | Invoice-only, or checkout? | Invoices. Manual recording plus M-Pesa STK per requirement 13. Bundles create an invoice. Auto-recharge is hidden (no stored M-Pesa method). |
| Q-TAX / Q-FX | Tax rules; base currency | USD base. KES shown below at a snapshot rate. Tax lines are policy-driven, default none until finance decides. FX source: cached frankfurter rate stored in `commercial_fx_rates`. |
| Q-EXPIRY | Credit validity and rollover | No default; a required contract field |
| Q-RETRY | Do retries, failures and internal tests cost credits? | 0 credits |
| Q-UNCONTRACTED | Organizations with no contract | Allow, and meter in shadow |
| Q-IMPORTAI | Is import AI billable? | Metered, non-billable |
| Q-ACCEPT | Acceptance | Both: a click-to-accept link (name/time/IP) and manual by staff |
| Q-WEBSITE | Where is the marketing site? | In `tujitume-frontend` (landing pages). The forms go there. |
| Q-REFUND | Refunds for unused prepaid credits | No refunds by default. Staff can make a `refund` ledger entry with approval. |
| Q-CONTROLDEFAULT | Default control and account admin | admin_approval. Account admin = org owner or super_admin (10001). |
| Q-PAUSEBEHAVIOR | Notify immediately near the deadline? | Yes |
| Q-INTERNALORG | No internal/test org flag exists | Add `commercial_org_flags` (module table, `is_internal`), not a core column |
