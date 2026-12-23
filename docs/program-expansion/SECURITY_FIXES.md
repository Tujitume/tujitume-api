# Security batch: report

Done 2026-12-22, before Phase 1, as approved in Q-22 ([QUESTIONS.md](QUESTIONS.md)). Eight of the 25 problems in
[PERMISSION_MATRIX.md](PERMISSION_MATRIX.md) section 8 are fixed. The other 17 go in with the phase that touches them.
No database change. No frontend change: the app never called the routes that are now refused for the people it
refuses.

## What changed

| Id | Route | Before | Now |
|---|---|---|---|
| S-01 | `POST programs/program-milestone-release-bulk` | Any signed-in user could charge a card and release any organization's milestone money. | Only the program's creator, for every application in the request. All checks run before anything is charged. |
| S-15 | `GET /api/clear` | Anyone, not even signed in, could rebuild the config cache and wipe the app cache (which also resets rate limits). | The route is gone. Deploys already clear caches with `php artisan optimize:clear`. |
| S-02 | `POST programs/program-metadata` | Any signed-in user could overwrite the program labels and defaults that every organization shares. | Platform admins only (admin panel, or a type 7 admin account). |
| S-25 | Applications, program wallets, round lists, the organization wallet, round set-up | An external Business Coach (linked to the organization, not on its team) could open all of the organization's applications and money. | External coaches only reach the rounds they coach (that round's applications, as before). The team keeps all its access. |
| S-07 | `GET programs/store-watchlist/{id}`, `GET programs/get-watchlist` | Anyone could bookmark any application, then read it from the bookmark list, even from another organization. | Only applications of your own organization's programs. Old bookmarks of others are skipped. |
| S-08 | `POST event-update`, `PATCH/PUT events/{event}`, `POST event-activate`, `POST event-deactivate` | Any signed-in user could change or switch off anyone's event. | Only the person who created the event, the same rule as deleting it. |
| S-04 | `DELETE programs/rounds/{round}/reviewers/{reviewer}` | Removing one Business Coach removed every coach of the round. | Only the chosen coach is removed. A coach not on the round answers 404. |
| S-05 | `POST programs/rounds/{round}/applications/auto-score` | Wrote random scores on any server. | Only while Test Mode is on (Admin › Test Mode), and only for the program team. |

One more small fix in a function I changed: the event form's mistakes now answer 422 with the fields to fix. A
catch-all used to turn them into a 500 "Something went wrong" (D-020).

## Examples

**S-01.** Amina owns "Green Farms Accelerator" at Org A. Brian is signed in as an owner at Org B. Before, Brian could send
`POST programs/program-milestone-release-bulk` with Amina's application ids and any card token, and the milestones were
marked released. Now he gets `404 Application not found.` and nothing is charged. Carol, an Editor at Org A who did not
create the program, gets `403 Only the program owner can release funds.`

**S-25.** David is an external Business Coach invited by Org A. He coaches Round 1 of "Green Farms Accelerator".
- `GET programs/rounds/{round 1}/applications`: 200, as before.
- `GET programs/organization-wallet`: 403 (was 200 with Org A's balance).
- If he is not on any round of the program, `GET programs/applications/{id}`: 403 (was 200 with the applicant's data).

Org A's own team (owner, Super Admin, Editor, Viewer) sees exactly what it saw before.

**S-04.** Round 1 has coaches David and Esther. The owner removes David. Before, both were removed. Now only David is.

## Not changed on purpose

- Internal Business Coaches (team members with the coach role) still see what they saw. Limiting every coach to the
  applications assigned to them comes with Phase 1 (Q-14, oddities L5 and L6).
- A coach on any round of a program still sees that program's full application list (L6, Phase 1).
- An external coach can still read their organization's profile (`GET organizations/{id}`: name, address, contact).
  It holds no applicant or money data, and the coach screens use it.

## How it was checked

- New tests: `tests/Feature/Programs/SecurityBatchTest.php` (21 tests) and 1 new test in `ProgramMetadataTest.php`.
  They cover refusals (401/403/404/422), other organizations, the team keeping its access, and that refused calls
  change nothing.
- A sweep of every program `GET` route (107) as an external coach linked to the organization: none returns the
  organization's programs, applicants or money (only the organization profile above).
- Full API suite, flow suite and PHP 8.1 check: see "Results" below.

## Results

Run on a clean copy of the security batch alone (before any Phase 1 code), 2026-12-22:

| Check | Result | Before the batch |
|---|---|---|
| Full API suite (one process per file) | 276 files: 1,350 passed, 5 skipped, 0 failed (12,872 assertions) | 275 files: 1,328 passed, 5 skipped, 0 failed |
| Flow suite (`phpunit.flow.xml`) | 111 tests: 879 PASS, 0 FAIL, 86 KNOWN | the same |
| PHP 8.1.25 without mbstring and bcmath (the server) | 9 related files: 59 passed (441 assertions) | |

The 22 new passing tests are the 21 in `SecurityBatchTest` and the new refusal test in `ProgramMetadataTest`.

## Files

- `app/Service/Program/ProgramAccess.php`: new `isTeamMember()`; `ownsProgram()` counts only the team.
- `app/Service/Program/OrganizationMainWallet.php`: `canView()` counts only the team.
- `app/Service/Account/PlatformAdmin.php`: new, one place for "platform admin".
- `app/Http/Controllers/Program/ProgramController.php`: S-01, S-07.
- `app/Http/Controllers/Program/ProgramMetadataController.php`: S-02.
- `app/Http/Controllers/Program/Rounds/ProgramRoundController.php`: round set-up check (S-25).
- `app/Http/Controllers/Program/Rounds/RoundReviewerController.php`: S-04.
- `app/Http/Controllers/Program/ApplicationRoundProgressController.php`: S-05.
- `app/Http/Controllers/Misc/EventController.php`: S-08.
- `routes/api.php`: S-15.
- Tests: `tests/Feature/Programs/SecurityBatchTest.php` (new), `tests/Feature/Programs/ProgramMetadataTest.php`.

## Found during Phase 1

| Id | Route | Before | Now |
|---|---|---|---|
| S-16 | `POST resetPassword` | A team member's password reset set their membership back to active, whatever it was. A deactivated or offboarded person (or one who declined) could let themselves back in with "forgot password", because the code goes to their own inbox. | A reset activates only a pending invitation, which is what it was for. Deactivated and declined memberships come back only when the organization reactivates or re-invites them. The password itself still changes. Test: `tests/Feature/Auth/PasswordResetTest.php`. |
| S-17 | `PATCH organizations/team-members/{user}/status` (engine on) | An Admin could reactivate or re-invite a deactivated Super Admin, which gives Super Admin back without being one. | Giving access back follows the rules for giving roles (D-031). |
| S-18 | `POST access/ownership-transfer/{transfer}/confirm` (new in Phase 1) | Found before release: a wrong code was counted inside a transaction that the refusal rolled back, so the 5-tries limit never ran out (only the rate limit stopped guessing). | The count, the expiry and the cancel are saved before the refusal is sent. |

