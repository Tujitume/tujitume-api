# How we price a pilot

This SOP is for Tujitume staff using the Commercial console (`/admin/commercial`). The price can vary by customer, but the method does not. Everyone uses the same calculator and the same approval process, and the software only recommends. You decide the prices, and someone else approves them.

## 0. Roles

| Permission | Who | Can |
|---|---|---|
| `manage` | Sales / account managers. All existing admins have it. | Leads, scoping, calculator, proposals (prepare and send), contracts, time entries, reports. |
| `approve` | Commercial lead (at least two people). | Approve, reject or request changes on proposals and concessions. Approve policies, rate cards, cost rates, allocation rules and credit adjustments. You can never approve your own work. |
| `finance` | Finance | Cost catalog, staff rates, AI cost rates, allocation rules, policy drafts, rate cards, invoices, payments, FX. |

Assign permissions from the server:

```
php artisan commercial:staff someone@tujitume.com approve
```

## 1. Before the first proposal (one time, finance + approver)

1. **Policy & rate cards → Edit draft.** The seeded draft deliberately has no business numbers. Set:
   - minimum gross margin %
   - implementation target margin %
   - contingency %
   - minimum subscription (USD / month)
   - default credit validity (days)

   Then click *Request approval*. Another approver approves it in **Approvals**. Until then the calculator still works, but every proposal shows `policy_values_missing` and cannot be approved.
2. **Costing → Action types.** Set the reference loaded cost per unit for each billable action (start with `application_review`). Use the paid-provider-equivalent cost, not today's free-tier cost.
3. **Policy & rate cards → Derive draft rate card**, then request approval. The formula is credits per unit = reference cost × prepaid factor ÷ credit value.
4. **Costing →** enter:
   - staff rates (implementation, support, …)
   - platform cost items, with their allocation driver
   - allocation rules (retries/storage/monitoring and billing/support, as % of direct cost)

   AI cost rates and allocation rules need approval.

## 2. Lead → scoping

1. Leads arrive from the website "Start a Pilot" and "Request a Proposal" forms, or from pilot/proposal demo requests. The customer already received the standard auto-reply. No price was given.
2. Open the lead and read the seven qualification areas. Move it through *contacted → discovery*.
3. After the discovery call, **save a scope version**. Include:
   - summary
   - minimum pilot outcome
   - included / excluded items and third-party dependencies
   - normal / high / exceptional AI review volumes
   - every custom development item

   Custom items must get their own priced line. The calculator blocks the proposal (`custom_dev_bundled_in_subscription`) if they don't.
4. Agree the AI control the customer wants when credits run out. Administrator approval is the recommended default.

## 3. Calculator → proposal

1. Open **Calculator** from the lead.
2. Enter:
   - implementation hours by role
   - your implementation fee
   - normal monthly subscription
   - an optional pilot price with an exact expiry date
   - included credits per period, and support hours per month
   - bundle(s): factor 2.00 is standard. 1.75–2.00 is volume pricing and needs a binding commitment and an approved concession.
   - control mode (and cap, for capped PAYG)
   - credit validity and rollover
   - scenario volumes
3. Click **Calculate**. Read:
   - recommended implementation fee and subscription floor (with cost base)
   - markup vs margin per factor
   - scenarios (credits needed, overage, margin, what happens at exhaustion)
   - first-invoice examples
   - violations (`block` must be fixed; `needs_approval` needs a concession)
4. For every `needs_approval` item, add a concession line: `violation_code | reason | expires YYYY-MM-DD | strategic reason`. Concessions are always time-limited and recorded. A pilot discount normally lasts 3 to 6 months.
5. Write the customer texts: pilot scope, renewal method. Click **Save as proposal draft**.
6. Check the **customer preview** on the proposal page. It must never show costs, factors or margins (the system guarantees this).
7. Click **Submit for approval**.

## 4. Approval (another person)

- The approver opens **Approvals**, reviews the internal guardrails, the margin snapshot and the concessions, then chooses *Approve*, *Request changes* or *Reject*, with a comment.
- An approved proposal is frozen. *Edit* creates version 2 and supersedes version 1.

## 5. Send → acceptance → contract → launch

1. **Send to customer.** This emails a link (`/proposal/<token>`) and creates the PDF. KES amounts use the rate on the send date.
2. The customer clicks *Accept*, which records name, time and IP. If they accepted by email or on paper, use *Record acceptance*.
3. **Create contract.** Link the customer's Tujitume organization and set the start date.
4. Complete the **launch checklist**:
   - control selected (never unlimited)
   - billing contact
   - organization linked
   - rate card pinned
   - credit validity and rollover set
5. Click **Launch**. This:
   - allots the included credits
   - issues the first invoice (implementation fee + first subscription period)
   - creates the pilot review task

   The customer can pay with M-Pesa from Billing & AI usage, or finance records a bank payment.

## 6. During the pilot

- **Metering:** runs from day one, even for free credits.
- **Alerts:** the customer sees 70 / 85 / 100% alerts.
- **When credits run out (with enforcement on for the organization):**
  - admin approval: the customer's account administrator gets one request to approve a bundle or a limited PAYG continuation.
  - AI work waits as `paused_credits`. It never fails, and it resumes on its own.
- **Time:** log implementation, support and custom work hours on the lead or contract. Mark recurring custom work, because it feeds the renewal.
- **Pilot price:** reverts to normal on the expiry date automatically. To extend it you need a new approved concession; nothing extends it silently.

## 7. Pilot review (60–90 days) and renewal

1. A week before the review date you get an email. Open the contract and click **Pilot review report**. It covers:
   - scope vs actual usage
   - credits used vs allotted
   - AI economics
   - support hours vs assumed
   - concessions in force
2. Complete the review with outcome notes.
3. Click **Draft renewal**. The advisor suggests:
   - raising or lowering the allowance based on actual use
   - repricing support when it was underpriced
   - dropping unused features
   - turning recurring custom work into priced add-on lines

   It never carries over the pilot discount. Edit the draft and submit it through the normal approval.

## Concession policy (summary)

Anything below standard is a recorded, time-limited, approved concession, made by someone other than the preparer. This covers:
- a factor below ×2.00 prepaid or ×2.25 PAYG
- volume pricing (×1.75–2.00 with a commitment; below ×1.75 only as a strategic override)
- a subscription below the minimum
- margin below the floor
- an implementation fee below the recommendation
- a pilot discount, or a pilot discount longer than 6 months

Lifetime discounts and unlimited usage are never allowed.
