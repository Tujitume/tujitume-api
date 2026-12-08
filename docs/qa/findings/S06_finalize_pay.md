## Finalize Round 2 and Business Coach payments (S6)

### F-600 · Medium · BUG · Winners have no award date and an award of 0 after finalize (E-4, Q-AWARDEDAMT)
- **Steps:** S6.1e and E-4 (KNOWN).
- **Expected:** at finalize each winner gets `awarded_at`, and `awarded_amount` is the award.
- **Actual:** `awarded_amount` = sum of the application's milestones, which do not exist yet → **0**; `$app->awarded_at = now()` is commented out (`ProgramRoundController.php:1110-1119`). Both are filled only at funding activation (`ProgramMilestoneController` activate, ~723-729). The "awarded" email therefore says "awarded you funding" with no amount.
- **Impact:** reports, exports and the deal room show KES 0 and no award date for every winner until each funding plan is activated.
- **Suggested fix:** set `awarded_at` at finalize; take the award from the program's amount per business (or the requested amount) and update it at activation.

### F-601 · Low · BUG · A winner cut by the cap is recorded as "low avg score"
- **Step:** S6.1d (KNOWN). Selection itself is right: APP-006 (67.2, 6th above 65) is not selected because of the cap of 5.
- **Actual:** every not-selected application gets the note "low avg score" (`ProgramRoundController.php:1148-1163`), so APP-006's history and any message built from it give the wrong reason.
- **Suggested fix:** record "above the threshold but outside the top {max_advancing}" for cap drops.

### F-602 · Low · BUG · "Awardees selected" is sent twice to the whole team
- **Step:** S6.1f (KNOWN: 2 emails to the PO).
- **Actual:** `program.awarded` is sent inside `finalizeScoredRound` (`ProgramRoundController.php:1171`) and again by `RoundFinalizationService::sendFinalizationNotifications` (line 58).
- **Suggested fix:** send it in one place.

### F-603 · Low · SPEC-GAP · Paying a coach without a payout wallet answers 200, not 422
- **Step:** NEG-16a (KNOWN), NEG-16a2.
- **Expected (NEG-16):** 422.
- **Actual:** 200 "No payment could be sent. Baraka Mutua has no LIPR wallet set up yet…", the order stays `unpaid`, and the coach gets "Set up payouts to receive your payment" (`ReviewerPaymentService.php:95,120-128`). After `POST /api/v1/lipr-onboard` (S6.2c) the retry works. The behaviour is reasonable; the design and the UI should agree on it.

### F-604 · Medium · SPEC-GAP / BUG · Coach payment is one wallet transfer; the leg-2 route is broken
- **Steps:** S6.2i (KNOWN: 500); the payment itself passes (S6.2d-S6.2g, NEG-16b-e).
- **Expected (S6.2):** STK from the PO's phone (254700000001) → callback 1 → W2W → callback 2; polling pending → leg1_processing → completed.
- **Actual:** one LIPR W2W transfer from the organization's main account to the coach's wallet (`ReviewerPaymentService.php:21-160`, `LiprW2W.php:131-171`). No STK, no phone, no second leg; `leg1_processing` is never set. `POST /api/lipr-callback/reviewer-payment-leg2` (`routes/api.php:38`) points to a method that does not exist: a correctly signed call answers **500** (`BadMethodCallException`).
- **Also:** the success callback does not check that a payment was started and debits the program wallet by the **callback** amount, not the order fee (`MpesaCallbackController.php:459-552`); the coach's "100 USD" fee is paid as KES 100 (F-210).
- **Suggested fix:** update the design to the one-leg flow and delete the leg-2 route (or implement it); in the callback, only accept a `pending` order and use the order's fee.

### Notes
- **NEG-15:** finalizing again → 422 "Round already finalized"; Round 1 (finalized in S4.6) → the same 422; a team viewer → 403; OtherCorp → 403; a score after finalize → 422.
- **Finalize timing:** refused on the last review day (S6.0, D+130), allowed from the next day (S6.1, D+131).
- **Approve:** works after finalize; A and B (fee 0) are approved but never paid (F-210).
- **Duplicate success callback** (NEG-16d): "Already processed", wallet debited once, one transaction pair.
