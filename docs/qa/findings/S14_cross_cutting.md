## Cross-cutting checks (S14, flow:verify)

### F-1400 · Low · DOC-MISMATCH · The old module name is still in email links and the industry list
- **Step:** none (found while reading the notification code for S10 – S12 mails).
- **Actual:**
  - Links in program emails and in-app notifications use frontend route names that still carry the old module name: the
    applicant's monitoring link (`dashboard.entrepreneur.…Dealroom.monitoring`), the PO's deal room link
    (`dashboard.…Org.dealroom.monitoring`) and every coach link (`dashboard.reviewer…Org.*`), in
    `app/Service/Notification/ProgramNotificationService.php:397-512` and `:1155-1379`. The links work today because the
    frontend keeps the same route names.
  - The first row of the industry seed (`database/seeders/ProgramIndustrySeeder.php:13`, id 1) is named after the old
    module, so it shows in the program industry list.
- **Expected:** the product is now called "programs"; users should not see the old name, and route names should match.
- **Suggested fix:** rename the industry row (data change) and, together with the frontend, rename the route names while
  keeping the old ones as aliases for links already sent.

### F-1401 · Low · BUG · Coach payments do not keep their M-Pesa reference
- **Step:** flow:verify `reviewer orders paid once`; S12.2c (wallet ledger).
- **Actual:** when a coach payment succeeds, the callback marks the order paid but stores no reference
  (`app/Http/Controllers/Mpesa/MpesaCallbackController.php:485-497`). Nothing writes `leg1_reference` / `leg2_reference`,
  yet the wallet ledger reads them (`app/Http/Controllers/Program/ProgramReportController.php:223`), so every coach and
  site-visit payment row shows an empty reference. A payment cannot be traced from the order to M-Pesa, and the
  integrity check cannot match each paid order to its callback.
- **Expected:** a paid order keeps the reference of each payment leg; the ledger row shows it.
- **Suggested fix:** save the reference id in the callback's update (and the first leg's reference when it is sent).

### F-1402 · Critical · SECURITY · Any signed-in user can read every application of any round
- **Step:** TenantIsolationTest sweep; ISO-14a (now passes: 403).
- **Status:** FIXED in the working tree (8 Dec 2026, with Test Mode). the three lists check `ProgramAccess::owns` (standard 403 otherwise). Test: `CriticalFixesTest.php`.
- **Steps to reproduce:** sign in as `po@othercorp.test` (another organization) and call
  `GET /api/v1/programs/rounds/{HFF round 2}/applications/active` (also `/advanced`, `/not_selected`).
- **Expected:** 403 (only the program's own team).
- **Actual:** 200 with every application of the round: business, contact person, email, phone, revenue, requested amount,
  scores and (not_selected) the review notes. The three actions have no access check at all
  (`app/Http/Controllers/Program/ApplicationRoundProgressController.php:428-497`; routes `routes/api/v1/programs.php:209-211`).
  Anyone can open an organization account, so anyone can read them. The frontend does not use these routes.
- **Suggested fix:** check `ProgramAccess::owns($round->program)` (as `publishRound` in the same file does), or remove the
  routes.

### F-1404 · Critical · SECURITY · Supplier bank and M-Pesa details of any milestone are readable by anyone signed in
- **Step:** TenantIsolationTest sweep; ISO-14c (now passes: 403), ISO-14c2 (the applicant: no payment details), ISO-14c3 (the PO: with them).
- **Status:** FIXED in the working tree (8 Dec 2026, with Test Mode). `ProgramSupplierController::index` calls `authorizeMilestone` (the application's people) and hides the paybill, till, M-Pesa, wallet and bank fields from everyone but the program team. Test: `CriticalFixesTest.php`.
- **Steps to reproduce:** as `po@othercorp.test`, `GET /api/v1/programs/milestones/{HFF milestone}/suppliers`.
- **Expected:** 403 (only the program team and the applicant).
- **Actual:** 200 with the milestone's suppliers and their full directory record: legal name, contact, phone, email,
  M-Pesa paybill / till / account reference, bank account number, branch and SWIFT code
  (`app/Http/Controllers/Program/ProgramSupplierController.php:21-29`; `SupplierDirectory` hides no field).
- **Suggested fix:** the same access check as the milestone itself; return payment details only to the program team.

### F-1405 · Low · BUG · Resource routes that do nothing or always crash
- **Step:** TenantIsolationTest sweep (any caller gets the same answers).
- **Actual:** `apiResource` registers methods the controllers do not implement:
  - empty methods answer 200 with an empty body and do nothing: `show`, `update`, `destroy` of
    `milestones/{milestone}/disbursements/{disbursement}` (`ProgramDisbursementController.php:113-133`),
    `milestones/{milestone}/verifications/{verification}` (`MilestoneVerificationController.php:299-318`) and `update`,
    `destroy` of `milestones/{milestone}/deal-room/{deal_room}` (`ProgramDealRoomController.php:178-189`);
  - 500 "method does not exist": `index` and `store` of `milestones/{milestone}/disbursements`, `show` of
    `rounds/{round}/questions/{question}`, `show` / `update` of `rounds/{round}/reviewers/{reviewer}`;
  - 500 type errors on the nested forms `rounds/{round}/questions/{question}` (update, destroy) and
    `{program}/rounds/{round}` (update, destroy), whose controllers expect the shallow form;
  - `GET milestones/{milestone}/deal-room/{deal_room}` always crashes: the action binds `$document` but the route
    parameter is `{deal_room}` (`ProgramDealRoomController.php:143-148`).
- **Expected:** routes that are not used are not registered (`->only([...])`); the rest answer 403/404/422.
- **Suggested fix:** limit each `apiResource` to the methods that exist.

### F-1406 · Low · BUG · Refused requests answered as "Something went wrong" (500)
- **Step:** TenantIsolationTest sweep.
- **Actual:** `POST programs/applications/{application}/planning-mode` without `planning_mode` answers 500: the
  validation error is caught by `catch (\Exception)` (`ProgramApplicationController.php:790-820`).
  `PATCH programs/milestones/templates/{id}` for a milestone that is not a template answers 500 the same way
  (`findOrFail` inside `try`, `ProgramMilestoneController.php:420-432`). Both are logged as errors.
- **Expected:** 422 with the field error; 404.
- **Suggested fix:** let `ValidationException` and `ModelNotFoundException` pass through (`catch` them first and rethrow).

### F-1407 · Critical · SECURITY · Any signed-in user can add generated applications to any program, in production too
- **Step:** ISO-14d, PERM-14a (now pass: 403); ISO-14dw (W-09) finds nothing to clean up.
- **Status:** FIXED in the working tree (8 Dec 2026, with Test Mode). the generator works only while Test Mode is on (Admin › Test Mode, and `TEST_MODE_ALLOWED` on the server) and only for the program's own team; it applies through the real apply path with accounts of the tester's own mailbox (plus addressing), never real applicants' accounts, and stores files on S3 like real uploads. Test: `tests/Feature/Programs/TestDataGeneratorTest.php`.
- **Steps to reproduce:** as `po@othercorp.test`, `POST /api/v1/programs/test-data/generate-applications`
  `{round_id: <HFF round 1>, num_applications: 1}`.
- **Expected:** 403, and the endpoint absent from production.
- **Actual:** 201 "Successfully generated 1 test applications": an application is created in the other organization's program for a randomly chosen real applicant
  account (any `user_type_id = 1`), with generated answers. There is no owner check, and the production block is
  commented out on purpose (`app/Http/Controllers/TestData/TestApplicationGeneratorController.php:47-53`; route
  `routes/api/v1/programs.php:401-403`).
- **Suggested fix:** allow it only to the program owner (or platform staff), never use real applicants' accounts, and
  keep it off in production.
- **Files outside storage:** the generated PDFs are written straight into the web root
  (`public/files/programApps/{program}/rounds/{round}/`, `createDummyDocument`, `TestApplicationGeneratorController.php:425-440`),
  not through a storage disk, so they are public and the sandbox cannot redirect them; the flow's clean-up step deletes them.
- **Also:** an applicant reaches the same code; with `num_applications: 0` the validation error comes back as 500
  ("The num applications field must be at least 1."), so validation runs before any access check.
