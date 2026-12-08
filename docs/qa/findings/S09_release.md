## Fund release (S9)

### F-900 · Critical · BUG · Paybill and till payouts never release the milestone
- **Step:** S9.2 (now passes; workaround S9.2w removed).
- **Status:** FIXED in the working tree (8 Dec 2026, with Test Mode). `LiprPaymentService::toPaybill/toTill` take the milestone id; milestone payouts (`ProgramDisbursementService`) send it with the `/lipr-callback/transfer-to-supplier` result URL, as mobile and wallet payouts do. Withdrawals keep the generic callback. Test: `CriticalFixesTest.php`.
- **Expected:** when LIPR confirms the payout to S1's paybill, M1 is `released`, its disbursement `completed`.
- **Actual:** paybill/till payouts are started without the milestone callback and without `metadata.listingId`; LIPR's answer goes to the generic `/lipr-callback`, which does not touch the milestone. M1 stays `processing` / `disbursing` and the disbursement stays `processing` for ever. Mobile and wallet payouts use `/lipr-callback/transfer-to-supplier` (`routes/api.php:30`) and work.
- **Workaround in the flow:** S9.2w posts the same result to `/lipr-callback/transfer-to-supplier` with the listingId (see DECISIONS.md).
- **Impact:** every milestone paid to a paybill or till supplier is stuck; the next milestone never opens.
- **Suggested fix:** start paybill/till payouts with the transfer-to-supplier callback URL and the milestone id.

### F-901 · Medium · BUG · The "confirm receipt" email reaches only suppliers with a Tujitume account, and its link is wrong
- **Step:** S9.2c (KNOWN).
- **Actual:** the confirm email is sent only when the supplier is linked to a user account (S1 has none in A.8). Where it is sent, the link misses `/v1` in the API path.
- **Impact:** most suppliers can never confirm receipt; `supplier_confirmed` stays 0 in reports.
- **Suggested fix:** email the supplier's directory address and build the link from the named route.

### F-902 · High · BUG · A reversal does not give the money back to the program wallet
- **Steps:** S9.4d (reverse APP-002's M1), S9.4e (KNOWN: balance stays 573,900).
- **Expected:** balance back to 999,900 (amount + fee), total_disbursed back to 100.
- **Actual:** the reversal only moves numbers between `total_reserved` (+400,000) and `total_disbursed` (−400,000) (`ProgramDisbursementController.php:330-370`, same pattern in mark-failed at :291). `balance` is not restored and the 26,000 fee is not handled. The milestone goes back to `processing`.
- **Impact:** the program shows less money than it has; a retry would charge the wallet a second time.
- **Suggested fix:** on reversal add amount + fee back to `balance` and take it off `total_disbursed`; leave `total_reserved` alone.

### F-903 · Low · BUG · The escrow check is case-sensitive outside MySQL
- **Steps:** S9.1 (KNOWN: 422 "Funds not yet in escrow"), workaround S9.1w.
- **Actual:** release-funds looks for the escrow payment with status `completed` or `SUCCESSFUL` (`ProgramDisbursementController.php:419-421`); the callback stores LIPR's `Successful`. MySQL (`utf8mb4_unicode_ci`) ignores case, so production works; SQLite and any case-sensitive collation do not.
- **Suggested fix:** store one normalised status (for example `completed`) when the callback lands.

### F-904 · Medium · BUG · Escrow releases never show in the program wallet
- **Step:** S9.2b (KNOWN: total_disbursed stays 100).
- **Actual:** releases from escrow do not change `total_disbursed` or `total_reserved`; `total_reserved` is only raised at activation (`ProgramMilestoneController.php:181`) and never lowered by a release.
- **Impact:** the dashboard's "committed" and "disbursed" figures are wrong for escrow-funded programs.
- **Suggested fix:** decide whether escrow belongs in the program wallet totals; if yes, move reserved → disbursed when a release lands.

### Notes
- **Fee (ISSUE-22):** paying the applicant from the program wallet charges amount + 6.5% fee (26,000 on 400,000) to the program; supplier payouts from escrow carry `fee_amount` 0.
- **NEG-20:** release by the applicant, by OtherCorp's PO, before approval, to an inactive supplier and with too little wallet money → all refused (403 / 422). A duplicate success callback changes nothing.
- **F-801** (M2 opened without its MPRV) shows again in S9.2e; see the S8 findings.
