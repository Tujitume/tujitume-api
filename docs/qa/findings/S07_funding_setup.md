## Funding setup (S7)

### F-700 · Low · BUG · An unknown planning mode answers 500 (Q-PLANNING)
- **Step:** S7.1b (KNOWN). Values are `locked` (default) and `hybrid`.
- **Actual:** the ValidationException is caught by `catch (\Exception)` → 500 "Something went wrong" (`ProgramApplicationController.php:790-823`).
- **Suggested fix:** let validation errors through (422).

### F-701 · Low · SPEC-GAP · A till supplier needs an account reference
- **Step:** S7.3b (KNOWN: 422), workaround S7.3b2.
- **Expected (A.8):** S2 is a till with only the till number.
- **Actual:** `mpesa_account_reference` is `required_if:payment_method,mpesa_till` (`SupplierDirectoryController.php:294-299`). Phone and email are required for every supplier.
- **Suggested fix:** confirm with the business whether tills need a reference; update the form or the rule.

### F-702 · Low · DOC-MISMATCH · An applicant's pre-agreement comment makes the agreement "submitted", not "pending"
- **Step:** S7.4b (KNOWN); S7.5c also shows `submitted` after the applicant answers a rejection.
- **Actual:** the first applicant comment creates the agreement as `submitted` (waiting for the PO); `pending` only when the PO comments first (`MilestonePreAgreementController.php:52-61`). Approve and reject need `submitted`.
- **Suggested fix:** update the design wording (the behaviour is consistent).

### F-703 · Medium · SPEC-GAP · A twice-rejected agreement does not block anything
- **Steps:** NEG-18b, NEG-18c (KNOWN). NEG-18a passes (`final_rejected`, count 2).
- **Expected (NEG-18):** commenting afterwards → 422; activation blocked, naming the milestone.
- **Actual:** the comment answers 200 (status stays `final_rejected`), and activation succeeds: `final_rejected` counts as settled (DECISION-8, `ProgramMilestoneController.php:696-699`); only the applicant's own submit-plan is blocked. A project-manager audit is requested instead.
- **Impact:** a plan can go live with a milestone whose verification terms were never agreed.
- **Suggested fix:** decide the rule (block or audit-only) and align the design and the UI.

### F-704 · Low · SPEC-GAP · Submitting the plan twice answers 400, not 422
- **Step:** S7.7b (KNOWN). Message: "The funding plan is not awaiting applicant submission."

### F-705 · Medium · SPEC-GAP · Activation leaves milestones "pending" and funds "locked"
- **Steps:** S7.8d (KNOWN), S7.8e (today).
- **Expected (S7.8):** milestone `status=approved`, `fund_release_status=pending`.
- **Actual:** status is not changed (`pending`); `fund_release_status` is `approved` only for a first milestone without MPRV, otherwise `locked` (`pending` is not an enum value) (`ProgramMilestoneController.php:712-721`). Activation also does not require `awaiting_owner_review`.
- **Suggested fix:** update the design to the real states (or set them as designed).

### F-706 · Low · BUG · Editing an activated milestone answers 500
- **Step:** S7.8g (KNOWN; nothing is changed).
- **Actual:** the update looks the milestone up with `is_template = true`; an activated one is not found and the ModelNotFound is caught as a generic exception → 500 (`ProgramMilestoneController.php:432`), before the "Funding setup is completed" 403 is reached.
- **Suggested fix:** check the setup status first, or let the 404 through.

### F-800 · High · BUG · An MPRV can be submitted before the plan is activated (NEG-19)
- **Step:** NEG-19a (KNOWN: 201 on APP-001's M3 template).
- **Actual:** the verification store has no activation check (`MilestoneVerificationController.php:44-126`). The milestone becomes `submitted` with `mprv_ready=0`, which also undoes the pre-agreement's ready flag.
- **Impact:** approving such an MPRV before activation is lost: activation resets `fund_release_status` to `locked` and the milestone can stay locked.
- **Suggested fix:** refuse verifications on template milestones (422).

### Notes
- **E-4 final value (S7.8f):** after activation APP-001's `awarded_amount` is 950,000 and `awarded_at` is set (see F-600 for the value at finalize).
- **NEG-17:** paybill without an account, an inactive supplier, a quote above the milestone and budget items above the milestone all → 422.
- **Q-FUNDSTATUS:** not_started → in_progress (first template) → awaiting_applicant_revision (PO sends) → awaiting_owner_review (applicant submits) → awaiting_applicant_revision (PO requests changes) → awaiting_owner_review → completed (activation). `revision_requested` is never written.
- **S7.9:** APP-002, APP-004 and APP-007 got 50/50 plans without MPRV (M1 funds `approved` at once); APP-003 was activated by NEG-18c with its M1 still needing an MPRV.
