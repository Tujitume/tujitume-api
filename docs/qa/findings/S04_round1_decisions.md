## Round 1 decisions and Round 2 submissions (S4)

### F-401 · Low · BUG · Document review: no notice to the applicant, and a rejection without a note is a server error
- **Steps:** S4.2b (KNOWN: no email), S4.2c (KNOWN: 500).
- **Expected:** the applicant is told when a document is rejected; a rejection without a note → 422.
- **Actual:** verify and reject send nothing (`app/Http/Controllers/Program/Rounds/RoundDocumentController.php:205-281`); a missing `verification_notes` is caught by `catch (\Exception)` and answers 500 `Something went wrong`.
- **Impact:** applicants never learn that a document must be replaced; the PO sees a server error instead of "add a note".
- **Suggested fix:** let the ValidationException through (422) and notify the applicant on reject.

### F-402 · Low · SPEC-GAP · Accepting from the application page does not reset the Round 2 state
- **Step:** S4.3b (KNOWN), S4.3c.
- **Expected:** after acceptance: knockout `pending`, `average_score` null, `is_eligible_to_advance` false.
- **Actual:** `POST …/applications/{id}/accept` (the path the UI uses) keeps `knockout_status` `passed` from Round 1 (`ProgramApplicationController.php:623-719`). The bulk "advance" path (`ProgramRoundController@advanceManual`) does reset it. Only the program creator can accept (PERM-4.1); team editors get 403.
- **Impact:** small; the Round 2 knockout is evaluated again on the first Round 2 answer.
- **Suggested fix:** use the same reset in both paths.

### F-403 · Low · BUG · The rejection reason typed in the UI is lost
- **Step:** S4.4b (KNOWN), S4.4c.
- **Expected:** the reason ("revenue below program minimum") is stored.
- **Actual:** the API reads `notes`; the UI sends `reason` (`tujitume-frontend/src/pages/dashboard/program-org/applications/application-detail/RightSidebar.jsx:221`), so the history says "Manually rejected" (`ProgramRoundController.php:1772-1781`).
- **Suggested fix:** accept `reason` as an alias, or send `notes` from the UI.

### F-404 · Medium · BUG · AI criteria stay editable after publishing, and a partial update wipes them
- **Step:** S4.7b (KNOWN), S4.7c; workaround S4.7w saves the full criteria again.
- **Expected:** the AI criteria are locked once the round is published (like `review_method`).
- **Actual:** `ai_review_config` is never locked (`app/Service/AiReview/AiRoundSettings.php:81-93`), and a PATCH with only `instructions` replaces the whole object: dimensions, keywords and desired responses are gone.
- **Impact:** applicants already reviewed and those reviewed later are judged on different criteria; one partial save silently removes the round's AI criteria.
- **Suggested fix:** lock it after publish, or merge partial updates.

### F-405 · Low · TEST-ISSUE · Round answers sent inside the Round 2 submission fail on SQLite
- **Step:** NEG-12c0 (KNOWN on SQLite).
- **Actual:** `ApplicationRoundResponse::upsert(…, ['application_id','round_id','question_id'])` names a conflict target that is not a unique index (the index is `(application_id, question_id)`); MySQL ignores the target, SQLite refuses → 500 (`app/Service/Program/RoundHelperService.php:174-178`). The UI saves answers one by one first (the flow does the same), so production on MySQL is not affected.
- **Suggested fix:** use the real unique key as the conflict target (works on both).

### F-406 · Medium · SPEC-GAP · A knocked-out applicant can change the knockout answer and continue
- **Step:** S4.8d (KNOWN), S4.8e.
- **Expected (NEG-12):** answering a knockout question "No" knocks the applicant out.
- **Actual:** the knockout is re-evaluated on every answer; changing "No" to "Yes" while the round is open clears it and the submission goes through (`app/Service/Program/KnockoutEvaluator.php:10-66`, `RoundQuestionController@submitAnswer`).
- **Impact:** knockout questions only stop applicants who do not try again.
- **Suggested fix:** decide the rule; if final, keep `failed` once recorded (or lock knockout answers after a fail).
