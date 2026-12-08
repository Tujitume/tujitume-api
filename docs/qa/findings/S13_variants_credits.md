## AI-only program, credits, commercial reports and assignment variants (S13, S13M, S13V)

### F-1300 · Medium · BUG · The last pilot invoice bills a full month past the contract end, and the contract never ends
- **Step:** S13.0d (KNOWN: the invoice for the period from 28 May runs to 27 June; the contract ends 29 May).
- **Expected:** the last invoice stops at the contract end (or is pro-rated), and the contract moves to `ended` after its end date.
- **Actual:**
  - `InvoiceBuilder::runDue` invoices any period that starts on or before `end_date` (`app/Modules/Commercial/Billing/InvoiceBuilder.php:150`). The period end is always start + 1 month − 1 day (`:194`), so 2 days of contract are billed as a full month (120,000).
  - Nothing ends a contract after its end date. Only the staff `end` action does (`app/Modules/Commercial/Pricing/ContractService.php:227`). The contract stays `active`.
  - After the end date no included credits are given (`app/Modules/Commercial/Credits/AllotmentService.php:48`) and no invoices are raised (`InvoiceBuilder.php:150`). AI stops once the old credits run out, and nothing tells staff the term is over.
- **Impact:** the customer is overcharged for the last pilot month. After the term, the account runs on with no billing and no AI credits until staff notice. The flow needed a manual end-date change (S13.0h) to continue.
- **Suggested fix:** cap the last period at `end_date` (pro-rate it). End or flag contracts past their end date (a daily task plus a staff notice), or require a renewal decision before the end.

### F-1301 · Medium · BUG · Quarterly included credits expire two days before the next quarter's arrive
- **Step:** S13.0i (KNOWN: the credits of the quarter from 28 Aug expire 2027-11-25 23:59:59; the next quarter starts 28 Nov).
- **Actual:** the expiry is the earlier of the period end and start + `validity_days` (`AllotmentService.php:75-84`). With `validity_days: 90` and a 92-day quarter, the credits lapse on 25 Nov. The proposal's credit terms allow this mix (quarterly, 90 days).
- **Impact:** for two days every quarter the customer has no included credits. AI pauses unless they hold a bundle.
- **Suggested fix:** let included credits last to the period end (keep `validity_days` for bundles), or refuse validity shorter than the usage period in the calculator.

### F-1302 · Low · SPEC-GAP · E-7 (human score replaces the AI score) cannot happen in an AI-only round
- **Step:** E-7a (KNOWN: 422). E-7b passes on today's behaviour.
- **Expected (design E-7):** before finalize, the PO adds a human score for APP-006 (70.6), which replaces the AI rows and changes the ranking.
- **Actual:** hand scores are refused in AI-only rounds: "This round is scored by the AI only, so scores cannot be entered or changed by hand." (`app/Http/Controllers/Program/Rounds/ApplicationScoreController.php:45`). APP-006 keeps 62.6.
- **Impact:** none if the refusal is intended; the design and the product disagree on who has the last word in AI-only rounds.
- **Suggested fix:** confirm the rule. If the PO should be able to overrule, allow human rows in AI-only rounds and let them take precedence. Otherwise update the design.

### F-1303 · Medium · BUG · The renewal advice compares monthly use with the quarterly allowance
- **Step:** S13.6c (KNOWN: suggestion `lower_allowance` with value 38, "38.2 credits/month is well below the included 300").
- **Actual:** the average is per month (`app/Modules/Commercial/Pricing/RenewalAdvisor.php:42, 49`) but the included credits are per period, here a quarter (`:48, 76`). The suggested value (38) is a monthly figure offered as the new quarterly allowance (`:81, 84`).
- **Impact:** for quarterly contracts the advice under-sizes the allowance by about 3×. A heavy user (for example 120 a month, 360 a quarter against 300) is never told to raise it.
- **Suggested fix:** turn the average into credits per usage period (× 3 for quarterly) before comparing, and say "per quarter" in the message.

### F-1304 · Low · SPEC-GAP · Manual-assignment percentages are stored but never used
- **Step:** S13.8j (N/A). S13.8k and S13.8k2 assign 4 and 3 with two calls.
- **Expected (design S13.8):** one `assign-applications` call deals the applications by the coaches' percentages (A 60%, B 40%).
- **Actual:** `assign-applications` takes one coach and the PO's own list of applications (`app/Http/Controllers/Program/Rounds/RoundReviewerController.php:398-447`). The percentage is only checked to add up to 100 or less across coaches (`:1027-1034`). Nothing stops B getting 5 of 7, and `max_apps_assigned` is not checked either.
- **Impact:** the percentage field suggests an automatic split that does not happen.
- **Suggested fix:** either split by percentage (one call per round) or warn when a coach goes over their share. Otherwise drop the field from the manual mode screen.

### Notes
- **Reused finding:** S13.1a, S13.8a and S13.9a create programs and get 200, not 201 (F-201).
- **Scheduler catch-up:** the commercial daily tasks were not run during S0–S12, except the pilot price reminders added to S04/S05 (D+60, D+76, D+83: one mail each to the account administrator, nothing on D+80, nothing on a second run the same day; the pilot end date is not moved). S13.0 runs the tasks once at D+263: expired allotments, three pilot invoices, no thresholds. The quarter from 28 May got no included credits: the task did not run that day, and the catch-up only allots the current period.
- **Contract extension:** staff move the end date to 2028-05-27 (S13.0h) so the run can continue. This opens the current quarter's 300 credits and five invoices at the normal 1,500 (no automatic extension of the pilot price).
- **Credit numbers vs the design:** after APP-001, 288 of 300 are used (96%). This matches the design after the staff set-up adjustment of −268. The design's 36 credits per application assume document pages are charged again; in code, pages are charged once per file per organization (`app/Modules/Commercial/Metering/AiReviewMetering.php:105`). The pitch decks were already charged in S05, so each review costs 20. The six paused reviews cost 120, leaving 142 of 550 (design: 216 and 46).
- **Alerts after the bundle (Q-ALERTS):** 70% and 85% fire once each in the quarter (together, at 96%). Buying the bundle sends no new alert. The AI status then shows the 85% alert with "74.2% used" (550 credits in the quarter).
- **Costs:** every AI cost is 0 in this flow, because the fake provider reports the free tier and the failed call has no tokens. "Cost recorded" for a failure (E-6a2) cannot be shown. The reports show margin 100% with the free-tier note.
- **E-6c / E-6d (N/A):** the `retry` class needs a second run of a delivered review, and the rerun endpoint refuses a scored review. `internal_test` needs an internal or trial organization; the flow has none.
- **Reports (S13.4):** by customer, the 1,505,000 invoiced is launch 370,000 + 3 × 120,000 + 5 × 150,000 + the 25,000 bundle. The PO's usage page passes the E-1 check (no cost, provider, margin or policy data). The staff reports need the staff sign-in: the PO gets 401.
- **Controls (S13.7):** hard stop pauses with "credits used up". Capped pay-as-you-go runs on with no credits while the next review fits the cap. At a cap of 10.00 it pauses with `monthly_cap_reached`, the same as a hard stop. Auto-recharge is refused (422, `auto_recharge_unavailable`), as are a missing cap (`cap_required`) and changes by an editor or viewer (403 `not_account_admin`). Each change is in the audit log. `commercial.enforcement` defaults to `off` (`config/commercial.php:17`); the flow sets `enforce`.
- **Renewal draft (S13.6):** a draft proposal with no pilot price or discount end, the normal 1,500, no set-up lines, and the suggestions stored on it. Its term is as long as the contract (15 months after the S13.0h extension), starting 2028-05-28.
- **Round-robin (S13.9):** applications that arrive before any coach accepts wait. The first coach to accept (B) takes all of them; the second (A) gets none, with no re-deal. New applications then go to the least-loaded coach (A, twice). By the code, a tie goes to the earlier queue position (not hit here).
