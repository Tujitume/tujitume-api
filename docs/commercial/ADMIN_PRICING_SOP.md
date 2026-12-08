# How we handle a request

For Tujitume staff using the Commercial console (`/admin/commercial`). One admin can do everything here. Almost everything fills itself in: you check it and press the green button.

| Step | Where | What you do |
|---|---|---|
| 1 | **Pricing settings** | Fill in the numbers. Once. |
| 2 | **Requests → To do** | Open the request. |
| 3 | **Check the price and send the proposal** | Check, change what you like, send. |
| 4 | — | Wait. The customer accepts by themselves. |
| 5 | **Launch the contract** | Press Launch. |
| 6 | **Invoices & payments** | M-Pesa: nothing. Bank transfer: Record payment. |

## 1. Pricing settings (once)

Open **Pricing settings** and fill in every field:

| Field | What to enter |
|---|---|
| One hour of setup work, One hour of support | What an hour costs us, not what we charge. |
| One application review | What one AI review costs with a paid AI provider, not the free tier. |
| Safety margin on costs (%) | Added to every cost first. |
| Margin on setup (%) | What we keep of the setup fee. |
| Lowest margin on a subscription (%) | What we keep of the monthly price, at least. |
| Lowest subscription per month (USD) | Below this the console warns you. |
| Longest pilot price (months) | How long a lower first price may last. |
| AI credits valid for (days) | |
| When AI credits run out | The usual choice. *Ask the account administrator* is recommended. |
| KES for one USD | Refreshed every day by itself. |

Press **Save and use**. The green line "Everything is set" means you are done.

Change a number whenever you like: new prices use it, running contracts keep theirs. Until everything is filled in, prices stay empty and no proposal can be sent. "Advanced: cost tables and versions" is rarely needed.

## 2. Open Requests → To do

The number next to **Commercial** in the menu is the number of requests waiting for you.

| List | What is in it |
|---|---|
| To do | The next step is yours. The green button says what it is. |
| Waiting for the customer | They have to fill in the form, or accept the proposal. |
| Running | The contract is running. |
| Closed | Closed requests and ended contracts. |

By then the customer has done their part: they sent the short form on the website ("Start a Pilot" or "Request a Proposal"), got an email with a link, chose a password and sent the full form. Most of that form was filled in for them. You get an email when they send it.

On the request page:

- **What the customer asked for** shows their answers. A yellow note is a number to confirm with them.
- **Scope** is filled in from the answers. The customer reads these texts in the proposal, so change what you like. Custom development goes under *More*, one line each with its hours.
- A request under *Waiting for the customer*: they do not open the link? Press **Send the link again**. They prefer to talk? **Price it without the form**.

Then press **Check the price and send the proposal** (or **Save and calculate the price** under the scope).

## 3. Check the price and send

Everything is filled in: setup fee, subscription, AI credits, dates and extra lines.

1. Look at the boxes at the top: first invoice, price every month, margins.
2. Change any price. Everything is calculated again by itself. **Use it** puts the recommended price back.
3. Optional: a **pilot price** for the first months, with an end date. It goes back to the normal price by itself.
   Optional: **AI cost of one review for this customer**. Blank uses the standard from Pricing settings. Set it higher when they send many or long documents per application (USD 0.70 → 1.4 credits a review). Credits, price and margin update by themselves, and their contract keeps this rate.
4. Integrations, custom work and anything the customer pays *every month* on top (weekend support, for example) are **extra lines** with their own price. They are never hidden in the subscription.
5. Red, "Fix before sending": must be fixed. Yellow, "Below the standard": allowed. Write a reason if you like; it is kept on record.
6. Press **Save and send to the customer**. (**Save draft** keeps it for later.)

The customer gets an email with a link to the proposal. To see exactly what they read, open it under **Proposals**.

## 4. The customer accepts

They press *Accept* on the page. You get an email. The contract is prepared by itself with everything that was agreed.

When accepting they choose how to start: **a 7-day trial** (the usual: 25% of the credits until the first invoice is paid) or **pay the first invoice now** (no credits until it is paid, then all of them). The contract page shows their choice before you launch.

| If… | Do this on the proposal page |
|---|---|
| they lost the email | **Send it again**, or **Copy the customer's link** |
| they want a change | **Change it (new version)**. Their link shows the new version once you send it. |
| it expired (after 30 days) | **Price it again** |
| they accepted by email or on paper | **They accepted another way…** → **Record the acceptance** |

## 5. Launch

Open the contract from **To do** and press **Launch**. The customer gets the first invoice (setup fee, extra lines, and the first month, quarter or year), due in 7 days, and 25% of their AI credits for those 7 days. Paying the invoice gives the rest of the credits; not paying it pauses AI until it is paid (`COMMERCIAL_ENFORCEMENT=enforce`). If they chose to pay first, they get no credits at launch: they pay the invoice in "Billing & AI usage" and all the credits are added then. The page shows the amount before you press.

Without AI credits (AI paused) the customer cannot switch a round to AI-assisted or AI-only review; rounds already on AI keep it.

Something is missing? It is listed under "Before you can launch". Most often the customer has not opened their account yet: press **Send the link again** there.

The customer still has another plan (for example the pilot)? Wait until it is over, or press **End it and launch this one now**.

## 6. Payment

- **M-Pesa:** the customer pays in their "Billing & AI usage" page. It is recorded by itself.
- **Bank transfer:** **Invoices & payments → To be paid → Record payment**. The amount is filled in.

Later invoices go out by themselves. AI credits for each period are added by themselves too. When you end a contract, the pay-as-you-go use that is left is invoiced.

## Good to know

- **Credits.** The customer is warned at 70, 85 and 100%. To add or correct credits, open the contract → **Credits: give, correct, history**. AI work that waits for credits continues by itself; nothing is lost.
- **Time.** Log the hours you spend under **More** on the request. Mark work that happens every month: it feeds the renewal.
- **Review and renewal.** You get an email a week before the review date. Open the contract → **Pilot review and renewal** → **Open the review report**, then **Prepare the renewal proposal**. It is filled in from how the period went; check the price and send it as in step 3. The pilot price is never carried over. Launch the new contract after the current one has ended.
- **Wrong email address**, or "already has another kind of account": **More** → change the contact email → **Save** → **Send the link again**.
- **Close a request:** **More** → write the reason → **Close this request**. It can be opened again.
- **Demo Requests** shows pilot and proposal requests with an "Open in Commercial" button. Demo and general requests stay there.
- **Never possible:** unlimited AI usage, a discount for the whole contract, changing a proposal after it was sent (it becomes a new version).

## With a second approver

`COMMERCIAL_SINGLE_ADMIN=false` brings back the second person. What changes:

| Permission | Who | Can |
|---|---|---|
| `manage` | Sales, account managers | Requests, prices, proposals, contracts, time, reports. |
| `approve` | At least two people | Approve or return proposals, pricing settings, cost rates and credit corrections. Never their own work. |
| `finance` | Finance | Pricing settings, cost tables, invoices, payments. |

- Permissions are given on the server: `php artisan commercial:staff someone@tujitume.com approve`.
- The button is **Save and submit for approval**. Another person opens **Approvals** and approves, asks for changes or rejects. Then press **Send to the customer**.
- Everything below the standard needs a reason and an end date before it can be submitted. The **Concessions** tab lists them.
- Back to one admin: a proposal that still waits can be edited or sent by any admin.
- Credit corrections wait for approval, and so do changed margins and limits and the credit rate card. Hourly costs, the cost of an AI action and the exchange rate are used at once.
