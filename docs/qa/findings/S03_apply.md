## Applicants apply (S3)

### F-300 · Low · SPEC-GAP · There is no Round 1 draft on the server
- **Step:** S3.2 (KNOWN). S3.2b–S3.2d test the signed link of the uploaded pitch deck instead (works, then expires after 45 minutes).
- **Expected:** partial answers and the pitch deck can be saved as a draft before submitting.
- **Actual:** the apply endpoint submits at once; the UI keeps the Round 1 draft in the browser only (`tujitume-frontend/src/pages/dashboard/entrepreneur/programs/discover/apply/useProgramApplication.js:26-28`). Files can only be sent with the submission.
- **Impact:** a draft is lost when the applicant changes device or clears the browser.
- **Suggested fix:** decide whether server drafts are needed; otherwise update the design.

### F-301 · Medium · SPEC-GAP · The minimum match score refuses applications instead of flagging them
- **Step:** S3.5L (KNOWN), S3.5La; workaround S3.5w / S3.5w2 (the PO removes the minimum while the four apply, then sets it back).
- **Expected (A.3, E-3):** the match score is advisory: all ten applications are stored; those under 60 are flagged `below_threshold`.
- **Actual:** an application under the minimum is refused with 422 "Your match score of 50% is below this program's minimum of 60%, so the application cannot be submitted." (`app/Http/Controllers/Program/ProgramApplicationController.php:483-490`). With the design data APP-004, APP-006, APP-008 and APP-009 cannot apply, and APP-009 is refused before its knockout answer is even evaluated.
- **Impact:** applicants the PO might still accept (APP-004 and APP-006 reach Round 2 in the design) are turned away by a number.
- **Suggested fix:** confirm the rule with the business; if advisory, store the application and keep `below_threshold`.

### F-302 · High · SECURITY · An applicant's round history shows other applicants' answers and documents
- **Step:** ISO-3.1 (KNOWN).
- **Steps to reproduce:** as applicant01, `GET /api/v1/programs/applications/{own id}/rounds-history`.
- **Expected:** only the applicant's own data.
- **Actual:** each round is loaded with `answers`, `uploadedDocuments` (with signed links), `scores` and `reviewers` (emails, fees) of every application in that round (`ProgramApplicationController.php:263-291`, relations in `app/Models/Programs/Rounds/ProgramRound.php:126-177`). The response contained other applicants' answers.
- **Impact:** any applicant can read competitors' business answers and download their pitch decks and business plans; reviewer identities and fees leak.
- **Suggested fix:** constrain the relations to the application (`where application_id = …`) and drop reviewer data for applicants.

### F-002 (also seen in S3) · applicant-facing program and application JSON carry the scoring set-up
- **Steps:** S3.1c (get_program: `wallet`, `scoring_criteria` weights, knockout `disqualify_if`), S3.6b (my-applications `current_round`). See F-002 in the S2 findings.

### F-204 (also seen in S3) · there are no `application_fields`
- **Step:** S2.3 (KNOWN): the applicant preview has Round 1 questions instead of program fields. See F-204.

### F-303 · High · BUG · An applicant can apply twice to the same program (working tree only)
- **Step:** NEG-10d (KNOWN), cleaned up by S3.6w (W-09).
- **Steps to reproduce:** APP-002, who has already applied, sends the same application again while Round 1 is open.
- **Expected:** 409 "You already have an active application for this program."
- **Actual:** 201 and a second application row. The 409 is commented out in the **uncommitted** change to
  `app/Http/Controllers/Program/ProgramApplicationController.php:441-445`; the committed code (HEAD) returns 409.
- **Impact if committed:** one business can hold several applications in a program, be scored and awarded twice.
- **Action:** do not commit the commented-out line (or restore it before release).

### F-304 · Medium · SPEC-GAP · An organization user can apply to a program
- **Step:** NEG-10e (KNOWN), cleaned up by S3.6w (W-09).
- **Steps to reproduce:** OtherCorp's PO (`po@othercorp.test`, user type 4) submits an application to HFF's program.
- **Expected:** 403: applications come from business owners (or guests).
- **Actual:** 201, an application under the organization user's account. `store_application` checks no user type
  (`ProgramApplicationController.php:321-372`).
- **Suggested fix:** refuse signed-in users who are not business owners (decide whether a program's own team may apply).

### F-305 · Low · BUG · An answer that is not one of the question's options is accepted
- **Step:** NEG-10g (KNOWN), cleaned up by S3.6w (W-09).
- **Steps to reproduce:** apply with the counties answer `["Nakuru", "Mining"]` ("Mining" is not an option).
- **Expected:** 422 naming the question and the unknown option.
- **Actual:** 201; the answer is stored as sent and "Mining" earns no points. Only the required-answer and knockout
  checks look at `round_answers` (`ProgramApplicationController.php:388-435`).
- **Suggested fix:** check choice answers against the question options (the match-score code already knows them).
