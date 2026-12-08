## Round 2 review (S5)

### F-500 · High · BUG · Round 2 applications are never dealt to coaches who accepted before they arrived
- **Step:** S5.1 (KNOWN); workaround S5.1w + S5.1a (the coaches accept again).
- **Expected:** once the seven Round 2 applications are submitted, load balancing deals them to the accepted coaches A, B and C.
- **Actual:** distribution runs only inside `POST rounds/{round}/reviewers/accept` (`RoundReviewerController.php:250-345` → `assignApplicationsToReviewer`, lines 765-807). A, B and C accepted in S2, before any application existed, so nothing was assigned. Nothing assigns on Round 2 submit, publish or advance (`ProgramApplicationController.php:623`, `ApplicationRoundProgressController.php:270`, `ProgramRoundController.php:1814-1929`).
- **Impact:** in a normal program (coaches invited and accepting at set-up) no coach ever gets a Round 2 application; their lists stay empty and only the PO can score.
- **Suggested fix:** run the distribution when applications enter the round (advance / submit), not only on accept.

### F-501 · Medium · BUG · Load balancing gives 3/3/1, not a near-even 3/2/2
- **Step:** S5.1b (KNOWN; actual A 3, B 3, C 1).
- **Expected:** seven applications over three coaches with caps 3/3/2 → 3/2/2 (max difference 1).
- **Actual:** the code splits into chunks of `ceil(7/3) = 3` in acceptance order (`RoundReviewerController.php:906-921`); `max_apps_assigned` is never read. Each acceptance also re-deals the unstarted ones, so A was told "7", then "4", then "3" applications.
- **Suggested fix:** deal round-robin (or least-loaded first) and respect each coach's cap; send one notice after the final deal.

### F-502 · Medium · BUG · Coaches are never told their AI reports are ready
- **Step:** S5.2f (KNOWN), S5.2g.
- **Expected:** each coach gets one "AI Review Reports Ready" notice per batch for their applications.
- **Actual:** the notice goes to whoever holds the application when its report finishes; with nobody assigned (F-500) it goes to the PO. The first report is sent alone at once, the other six only when the hourly sweep runs (`AiReviewNotifier.php:22-43`, `AiReviewsSweep.php:75-79`). The counter lives in the cache for one day: if the sweep does not run within a day the batched notices are lost.
- **Suggested fix:** notify coaches when applications are assigned to them if their reports are already ready; keep the batch counter until it is sent.

### F-503 · Low · BUG · The "not enough funds" 422 loses the amounts
- **Step:** NEG-13c (KNOWN); NEG-13b passes (422, the PO is told).
- **Expected:** 422 with `required`, `available` and `shortfall`.
- **Actual:** the controller returns them (`RoundReviewerController.php:655-678`), but the `program.response` middleware keeps only `success`, `message`, `errors` (`StandardizeProgramMutationResponse.php:36-45`). Amounts are compared without currency conversion (C's "100 USD" fee is checked as KES 100).
- **Suggested fix:** pass extra keys through (or put them in `errors`); convert the fee currency.

### F-504 · Medium · BUG · A score above the criterion's range is accepted
- **Step:** NEG-14c (KNOWN: 201; S5.6 then overwrites it with the A.7 score).
- **Expected:** 150 on a 0-100 criterion → 422.
- **Actual:** validation only has `min:0` (`ApplicationScoreController.php:94-101`); the total can exceed 100 (106.3 here) and counts in the average and the advance decision.
- **Suggested fix:** validate each score against the criterion's `score_range`.

### Notes (no new finding)
- **Credits (S5.3):** 20 per review + 2 per page, reserve → release → consume per review, class `customer`, free-tier flag, raw cost 0, 70% alert once. Without OCR tools APP-005's image-only plan is not read and not charged (242 credits instead of 252); the report says so (S5.2d). The period maths that drives the alerts counts the expired starter credits as used (S5.3b, **F-108**): with OCR installed the 85% alert would fire at 252 real credits.
- **Q-REVSCORE (NEG-14g):** a coach cannot score an application assigned to someone else (403). The program creator can score any application in the round without an assignment until finalize (S5.6b).
- **Scoring 422s inside an open transaction:** `ApplicationScoreController@store` returns the "Missing scores for criteria" 422 after `DB::beginTransaction()` without a rollback. Harmless with one request per connection; it would leak under a long-running worker (Octane, queues).
- **Re-scoring does not re-deliver** (S5.7c): after "request modification" the coach must press Deliver (S5.7d); the PO then gets "Business Coach Work Submitted for Review", not the first "Round Scoring Complete" notice.
- **NEG-13 set-up** drains the program wallet directly: there is no endpoint to move money out of a program wallet.
