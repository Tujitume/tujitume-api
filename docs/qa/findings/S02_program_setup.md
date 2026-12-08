## Program setup (S2)

### F-001 · Critical · SECURITY · Any signed-in user can hide or show any program
- **Step:** ISO-2.5 (now passes: 403), ISO-2.5a / ISO-2.5b (the PO still hides and shows it); also found by the TenantIsolationTest sweep.
- **Status:** FIXED in the working tree (8 Dec 2026, with Test Mode). `ProgramController::visibility` checks `ProgramAccess::owns` (owner and the organization's program team); a Viewer is still refused by the role check. Still a GET (the frontend does not call it); making it a POST is left for later. Test: `tests/Feature/Programs/CriticalFixesTest.php`.
- **Steps to reproduce:** sign in as a user of another organization (OtherCorp); `GET /api/v1/programs/visibility/{id}` with HFF's program id.
- **Expected:** 403; only the program's owner (or an editor of its organization) can change visibility.
- **Actual:** 200 `Visibility Changed.`; the program is hidden from the public listing. The handler toggles `visible` with no ownership check, and it is a GET, so a link or image tag can trigger it (`app/Http/Controllers/Program/ProgramController.php:782-808`; `ProgramMiddleware` only checks roles inside the caller's own organization).
- **Impact:** anyone with an account can hide every live program (applications stop) or publish hidden ones.
- **Suggested fix:** authorize with `ProgramAccess::owns`, and make it a POST/PATCH.

### F-002 · Medium · SECURITY · The applicant-facing program page shows the scoring set-up
- **Step:** S2.10g (KNOWN). Same data on `GET /api/v1/programs/get_program/{id}` (S3).
- **Steps to reproduce:** `GET /api/v1/public/programs/{publicId}` without signing in.
- **Expected (E-2):** no scoring, weights, targets or knockout answers in applicant-facing JSON.
- **Actual:** every round carries `scoring_criteria` with `weight`, `knockout_questions[].disqualify_if` (the answer that disqualifies), and the later rounds' questions are not passed through `applicantView()`, so they show `knockout_fail_value`, `match_points`, `match_answers` and `use_in_match_score` (`app/Http/Controllers/Program/PublicProgramPreviewController.php` `details`; `RoundCustomQuestion::applicantView()` is applied to Round 1 only).
- **Impact:** applicants can read which answer knocks them out and how criteria are weighted, and tune their answers.
- **Suggested fix:** serialize rounds for applicants with an allow-list (name, dates, disclosure, questions via `applicantView()`).

### F-200 · Low · SPEC-GAP · There is no Agriculture industry
- **Step:** S2.0i (KNOWN), S2.0ia.
- **Expected (A.3):** industry Agriculture.
- **Actual:** the seeded industries (`database/seeders/ProgramIndustrySeeder.php:12-27`) have no Agriculture; the flow uses "Development Programs".
- **Suggested fix:** add Agriculture (and Agribusiness) to the seeder, or update the design.

### F-201 · Low · SPEC-GAP · Creating a program answers 200, not 201
- **Step:** S2.1 (KNOWN), S2.1a.
- **Actual:** `ProgramController@store` returns 200 (`app/Http/Controllers/Program/ProgramController.php:323-328`). Rounds and questions answer 201.
- **Suggested fix:** return 201, or update the API notes.

### F-202 · Medium · SPEC-GAP · A new program is visible by default
- **Step:** S2.1b (KNOWN); workaround S2.1w.
- **Expected:** hidden until it is published.
- **Actual:** `visible` defaults to true (`ProgramController.php:270`). Together with F-206 a half-configured program appears in the public listing as soon as its last round is created.
- **Suggested fix:** default `visible` to false at create.

### F-203 · Low · SPEC-GAP · AI review can be chosen before the AI privacy acknowledgment
- **Step:** NEG-4a (KNOWN), NEG-4a-w.
- **Expected:** 422 `ai_privacy_ack_required` when a round is set to AI review without the organization's acknowledgment.
- **Actual:** accepted; the acknowledgment is only checked when an AI review runs (reviews then stop with `no_consent`). The string `ai_privacy_ack_required` does not exist (`app/Service/AiReview/AiRoundSettings.php:41-96`, `ProviderRouter.php:31-36`).
- **Impact:** a PO can publish an AI round and only learn at review time that no AI review will run.
- **Suggested fix:** check `organizations.ai_data_ack_at` when `review_method` is not manual (and at publish, see F-215).

### F-204 · Medium · SPEC-GAP · Program custom fields and info fields were removed; optional fields cannot be scored
- **Step:** S2.2 (KNOWN; `POST …/custom-fields` is 404), S2.2a, NEG-5d (not applicable).
- **Expected (S2.2):** 11 program fields with generated keys, 7 scoring factors with weights summing 100, 4 info fields with an info-values endpoint; NEG-5 limits (51st field).
- **Actual:** the tables were dropped (`database/migrations/2026_11_25_000001_drop_program_custom_fields_tables.php`). Scoring is done with Round 1 questions that carry `match_points` (sum ≤ 100) and `match_answers`; scored questions must be required (`app/Service/Program/RoundMatchScore.php:62-152`), so the design's optional scored fields (registration certificate, employees, smallholders) must become required questions. Info fields have no equivalent (the flow writes them into `program_description`). There is no limit on the number of questions.
- **Workaround in the flow:** seven required, scored Round 1 questions reproduce every A.5 match score exactly; "certificate provided" is a yes/no question plus an optional, unscored upload (DECISIONS.md).
- **Suggested fix:** update the design to the question-based model, or allow optional scored questions (scored 0 when unanswered).

### F-205 · Low · SPEC-GAP · Owner-review rounds always have an assignment method
- **Step:** S2.4b (KNOWN), NEG-6a (KNOWN), NEG-6a-w.
- **Expected:** `assignment_method` null on an owner-only round; setting one → 422.
- **Actual:** the column is NOT NULL with default `manual`; any method is accepted on an owner-only round (`database/migrations/2025_04_03_090813_create_program_rounds_table.php`, `ProgramRoundController.php:596-641`).
- **Impact:** none today (owner-only rounds ignore it).

### F-206 · Medium · SPEC-GAP · Creating the last round publishes the program
- **Step:** S2.4d (KNOWN), S2.4e.
- **Expected:** the program stays a draft until Round 1 is published.
- **Actual:** when `round_number == total_rounds`, the program status becomes `published` while every round is still a draft (`app/Http/Controllers/Program/Rounds/ProgramRoundController.php:703-706`). With the default `visible` (F-202) it is listed for applicants with "Applications are not open because the first round has not been published."
- **Suggested fix:** leave the program status alone here; publishing Round 1 already publishes the program.

### F-207 · Medium · BUG · Saving a round with its knockout questions duplicates them
- **Step:** S2.4g (KNOWN); workaround S2.4w deletes the copy.
- **Steps to reproduce:** `PATCH /api/v1/programs/rounds/{id}` with the same `knockout_questions` the round already has.
- **Expected:** one knockout question.
- **Actual:** a new knockout row each time: `knockout_questions.*.id` has no validation rule, so it is dropped and every item is inserted again (`ProgramRoundController.php:822-846`; `excludeUnvalidatedArrayKeys`).
- **Impact:** applicants must answer the same required knockout question twice or more; any client that re-sends the round form multiplies them.
- **Suggested fix:** validate `knockout_questions.*.id` and update rows that have one.

### F-210 · Medium · SPEC-GAP · Reviewer fees: internal reviewers are always unpaid, and orders are labelled KES
- **Step:** S2.7a (KNOWN), S2.7b.
- **Expected (A.1):** 100 USD for every reviewer.
- **Actual:** internal reviewers' fee is forced to 0 (`RoundReviewerController.php:1043-1085`); the external reviewer's order stores 100 with currency hard-coded `KES` although the assignment says `usd`. `fee_currency` must be lowercase (`'USD'` gives a 500 on SQLite because of the enum check).
- **Impact:** reviewer C would be paid KES 100 instead of USD 100 if the order currency is used for payment (checked in S6).
- **Suggested fix:** store the assignment currency on the order; decide whether internal reviewers can be paid.

### F-211 · High · BUG · Assigning the same external reviewer twice gives a server error
- **Step:** NEG-8d (KNOWN).
- **Expected:** 422 "already assigned".
- **Actual:** 500 `Something went wrong.`: the duplicate check exists for internal and third-party reviewers only; the insert then hits the unique `(round_id, user_id)` index (`RoundReviewerController.php:983-1041`).
- **Suggested fix:** apply the duplicate check to external reviewers.

### F-212 · High · BUG · A reviewer cannot decline an assignment (500), and the data is left half-changed
- **Step:** S2.8c (KNOWN), S2.8c-a.
- **Steps to reproduce:** assign an external reviewer, sign in as them, `POST /api/v1/programs/rounds/{round}/reviewers/decline`.
- **Expected:** 200; assignment and order declined; the PO is told.
- **Actual:** 500 `Method Illuminate\Database\Eloquent\Collection::update does not exist.` `RoundReviewer::reviewerOrder()` is a `hasMany`, so `$pivot?->reviewerOrder?->update(...)` fails (`RoundReviewerController.php:380`; `app/Models/Programs/Rounds/RoundReviewer.php:30`). The assignment row was already set to `declined` (no transaction), the order stays `pending`, and the PO gets no notification.
- **Impact:** declines show as errors; orders of declined reviewers stay open; the PO never learns to replace the reviewer.
- **Suggested fix:** `$pivot->reviewerOrder()->update([...])` inside a transaction.

### F-213 · Low · SPEC-GAP · The external reviewer invitation has no temporary password
- **Step:** S2.7c (KNOWN).
- **Expected:** a temporary password and a create-password link.
- **Actual:** an accept link only; the reviewer sets a password there (`app/Service/Account/RegisterService.php:658-758`). This is safer than the design.
- **Suggested fix:** update the design.

### F-215 · Medium · SPEC-GAP · Publishing does not check the AI privacy acknowledgment or the wallet
- **Step:** NEG-9d (not applicable: the check cannot fail).
- **Expected:** publishing an AI round without the acknowledgment → 422; (S4.7) wallet must cover reviewer fees.
- **Actual:** both checks are commented out (`app/Http/Controllers/Program/ApplicationRoundProgressController.php:343-364`).
- **Suggested fix:** restore them or update the design.

### F-216 · Low · SPEC-GAP · The review-method lock error is on `review_method`
- **Step:** S2.10e (KNOWN), S2.10f.
- **Expected:** 422 `review_method_locked`.
- **Actual:** 422 `errors.review_method: ["The review method cannot be changed after the round is published."]` (`app/Service/AiReview/AiRoundSettings.php:48-53`). `ai_review_config` itself is never locked.
- **Suggested fix:** update the design (the message is clear), or add a `code`.

### F-217 · Low · BUG · The PO never gets the "program published" notification
- **Step:** S2.10b (KNOWN).
- **Expected:** "Program Successfully Published" when the program goes live.
- **Actual:** the notice is sent only when a program update changes the status to `published` (`ProgramController.php:616-620`). Creating the last round already sets `published` silently (F-206), and publishing Round 1 sends nothing (`ApplicationRoundProgressController.php:392-402`), so the update path never fires.
- **Suggested fix:** send it when Round 1 is published.

### F-214 · Critical · BUG · Paying into the program wallet directly never credits it
- **Step:** S2.9 – S2.9d (now pass: credited once); the organization wallet then adds 999,000 (S2.9e – S2.9o) so the program still holds 1,000,000.
- **Status:** FIXED in the working tree (8 Dec 2026, with Test Mode). `deposit()` records the payment as pending for that wallet (purpose `program_wallet_deposit:{id}`); `deposit_status` accepts LIPR's `Successful` (any case), credits once under a lock, keeps a frozen or closed wallet's status, answers `{success, status: pending|completed|failed}`, refuses a reference made for something else (422) and is for the program owner only (as `deposit`). Test: `CriticalFixesTest.php`.
- **Steps to reproduce:** `POST /api/v1/programs/wallets/{wallet}/deposit` (STK), let M-Pesa confirm, then `POST …/deposit-status {reference_id}`.
- **Expected:** balance + amount, wallet `active`; failed payment → failed; duplicate callback idempotent.
- **Actual:** the callback stores LIPR's `transactionStatus` (`Successful`), but `deposit_status` credits only `processed` (other values throw, giving a 500); on `processed` it sets `$wallet->staus` (typo), which fails on save and rolls back; `failed` is compared case-sensitively; the response wrapper drops `status`, so the client only sees `{"message":"Request completed."}` (`app/Http/Controllers/Program/ProgramWalletController.php:167-240`, line 211). The M-Pesa payment is taken and never credited.
- **Impact:** customer money is collected with no wallet credit and no error the customer can act on.
- **Suggested fix:** remove the direct program-wallet deposit from the UI (the organization wallet path works) or fix `deposit_status` (status mapping, typo, response key).

### F-208 · Low · BUG · Unknown target options are dropped without a word
- **Step:** NEG-5b2 (KNOWN), NEG-5b2a deletes the test question.
- **Steps to reproduce:** add a scored checkbox question with options `[Nakuru, Kiambu]` and `match_answers {"Nakuru":5,"Mining":5}`.
- **Expected (NEG-5):** 422, "Mining" is not one of the options.
- **Actual:** 201; "Mining" is silently removed (`app/Service/Program/RoundMatchScore.php:556-580`, `continue` on an unknown option). Only when no valid option is left is the request refused (NEG-5b).
- **Impact:** a typo in a target answer (e.g. "Uasin Gishu" vs "Uasin-Gishu") quietly lowers every applicant's score.
- **Suggested fix:** refuse unknown options with 422 naming them.
