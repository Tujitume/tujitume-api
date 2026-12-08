## Monitoring and evaluation (S11)

### F-1100 · Medium · SPEC-GAP · A site-visit fee cannot be set in USD (Q-CURRENCY)
- **Step:** S11.4b (KNOWN: currency `KES`).
- **Expected (A.9):** coach fee 80 USD.
- **Actual:** the assign call has no currency; the order takes the program's currency (KES), so the coach is paid KES 80. The wallet check and the payment use the number as it is, with no conversion (`SiteVisitController.php:53, 90-91`; `ReviewerPaymentService.php:62, 106`).
- **Impact:** a coach agreed in USD is paid about 1/130 of the fee.
- **Suggested fix:** confirm the business rule; either accept a currency and convert, or label the fee field with the program currency in the UI.

### F-1101 · Medium · BUG · Filing a site-visit report undoes a verified checkpoint
- **Step:** S11.5c (KNOWN: CP1 `submitted`, it was `verified` in S11.3c).
- **Actual:** the visit submit sets the checkpoint back to `submitted` (`SiteVisitController.php:388-409`) whatever its state. Approving the visit sets it to `verified` again; sending the visit back sets it to `changes_requested` (the applicant then sees a change request they did not get from the PO).
- **Impact:** a verified checkpoint can flip back; an application could leave "completed" logic in a wrong state if the visit is never approved.
- **Suggested fix:** keep the applicant's checkpoint status separate from the visit status, or only move it forward.

### Notes
- **Respondent default:** a checkpoint with `require_site_visit: true` is given to the site-visit officer unless `respondent: applicant` is sent (`MEController.php:102`); the flow sends it. `should_notify_applicant` is required whenever `require_site_visit` is sent.
- **Create response** has no `status` key; the list shows `{value: pending, label: Pending, color: neutral}`.
- **Accept first:** the coach must accept the visit before filing the report (NEG-23b → 422). The design has no accept step.
- **Payment:** one wallet transfer from the organization's LIPR account to the coach and one callback; no STK leg. A duplicate callback changes nothing. The program wallet goes 573,900 → 573,820, total_disbursed 100 → 180.
- **NEG-22 / NEG-23:** invalid type 422; applicant, team viewer and OtherCorp cannot create checkpoints (403); change request without a note 422; the applicant cannot verify (403); site visit on a checkpoint that does not need one 422; another coach cannot file the report (403); the generic order approval is refused for a site visit (422); a coach cannot list another coach's visits (403).
