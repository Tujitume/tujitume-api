## Escrow and MPRV (S8)

### F-801 · High · BUG · An agreed MPRV counts as an approved MPRV, so later milestones skip their MPRV
- **Steps:** S8.4a (KNOWN: 422), S8.4b (today), S9.2e (KNOWN).
- **Expected (S8.4):** M2's MPRV is submitted, rejected once, resubmitted and approved; M2's funds stay locked until then.
- **Actual:** `mprv_ready` means two things. Approving the pre-agreement's MPRV terms sets it (`MilestonePreAgreementController.php:214-223`), and the unlock of the next milestone reads it as "MPRV approved" (`MilestoneVerificationController.php:549-555`, `ProgramMilestone.php:118`). So when M1 is finished, M2 goes straight to `approved` / funds `approved`. Before that, M2's MPRV is refused with 422 "This milestone opens once Milestone 1 is complete." (`MilestoneVerificationController.php:100`). M2's MPRV can never be sent at a useful time.
- **Impact:** money for M2 (and any later milestone with MPRV) is released without its procurement check.
- **Suggested fix:** keep a separate flag for "terms agreed" and only open the funds after an approved MPRV verification.

### F-802 · Low · BUG · The payment status poll answers different words than the screens expect
- **Steps:** S8.1c (KNOWN: escrow answers `disbursing`, not `completed`), S9.1d (KNOWN: a running release answers `pending`, not `disbursing`).
- **Actual:** `/api/v1/lipr/disbursement-status` (`MpesaPollingController.php`) returns `pending` while a payout runs and does not report a funded escrow as `completed`. S9.2d (after the release) does answer `completed`.
- **Impact:** a screen that polls may spin or show the wrong state.
- **Suggested fix:** agree one status list with the frontend and return it for both escrow and releases.

### Notes
- **E-5:** escrow funded with 950,000 = `total_amount_requested`, which equals the plan total only because the dataset makes them equal. The escrow amount is not checked against the milestone plan.
- **NEG-19:** the applicant approving their own MPRV → 403; approving twice → 422.
- **S8.4c (N/A):** request-audit needs a project-manager account (user type 3); Appendix A.1 has none.
- **F-800** (MPRV before activation) is in the S7 findings.
