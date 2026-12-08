## Milestone completion (S10)

### F-1000 · Low · DOC-MISMATCH · After the last milestone the application is "in_monitoring", not "completed"
- **Step:** S10.3f (KNOWN), S10.3g (today).
- **Expected (S10):** APP-001 is `completed` once M3's final approval is approved.
- **Actual:** the owner decision of 27 Nov (`app/Service/Program/ApplicationCompletion.php`) adds a monitoring stage: `in_monitoring` until every M&E checkpoint is verified or the PO closes monitoring, then `completed`. S11 covers that.
- **Suggested fix:** update the design document (the code follows the newer decision).

### F-1001 · Low · SPEC-GAP · Nothing ever marks a program "completed"
- **Step:** S10.4 (N/A).
- **Actual:** no code sets `programs.status = completed`; the only automatic change is `closed` (`app/Console/Commands/UpdateProgramStatus.php:49`). The dashboard counts `completed` programs, so that count is always 0 unless set by hand.
- **Suggested fix:** decide when a program is complete (all awardees completed?) and set it there.

### Notes
- **NEG-21:** completion before release → 422; the applicant or a team editor approving → 403 (only the program creator decides); rejecting without a reason → 422; deciding an already-rejected attempt → 422.
- **Resubmission:** the rejected attempt stays with its reason (attempt 1); the resubmission is attempt 2.
- **M3** was paid from escrow to the applicant's own wallet (W2W, `recipient_type` business_owner) after the applicant set up a wallet with `/api/v1/lipr-onboard`. Without a wallet the release answers 422 with a clear message.
