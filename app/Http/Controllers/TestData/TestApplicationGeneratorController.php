<?php

namespace App\Http\Controllers\TestData;

use App\Http\Controllers\Controller;
use App\Models\Programs\Rounds\ProgramRound;
use App\Service\Misc\ErrorLogService;
use App\Service\Program\ProgramAccess;
use App\Service\TestMode\TestApplicationGenerator;
use App\Service\TestMode\TestMode;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Test Mode: "Generate applications" on a round (POST /api/v1/programs/test-data/generate-applications).
 *
 * Only while Test Mode is on (Admin › Test Mode, and TEST_MODE_ALLOWED on the server), and only for the program's own
 * team (F-1407: it used to be open to any signed-in user, in production too, and used random real applicants'
 * accounts). Applications are made through the real apply path by applicant accounts of the tester's mailbox
 * (name+01@domain ...), see TestApplicationGenerator.
 *
 * Body: round_id, num_applications (1..max), email (mailbox; default: Admin › Test Mode's, then the caller's own),
 * size (small|medium|large|mixed, default mixed), password (for new accounts; default: a random one, returned once).
 */
class TestApplicationGeneratorController extends Controller
{
    public function generateApplications(Request $request)
    {
        if (! TestMode::enabled()) {
            return response()->json(['message' => 'Test Mode is off. An admin can switch it on in Admin › Test Mode.'], 403);
        }

        $max = max(1, (int) config('test_mode.max_applications', 50));
        $validated = $request->validate([
            'round_id' => 'required|integer|exists:program_rounds,id',
            'num_applications' => 'required|integer|min:1|max:'.$max,
            'email' => 'nullable|email|max:120',
            'size' => 'nullable|in:small,medium,large,mixed',
            'password' => 'nullable|string|min:8|max:72',
        ]);

        $round = ProgramRound::with('program')->findOrFail($validated['round_id']);
        $program = $round->program;
        // The program's own team only (a Viewer is stopped by the program middleware: this writes)
        (new ProgramAccess())->authorizeProgramOwner($request->user(), $program);

        // A web request may take a while (each application is a real submission); a console run (tests) keeps its own limit
        if (! app()->runningInConsole()) {
            @set_time_limit(900);
        }
        $batch = (string) Str::uuid();
        $generator = new TestApplicationGenerator($request->user(), $batch);
        $size = $validated['size'] ?? 'mixed';

        try {
            if ((int) $round->round_number === 1) {
                $email = $validated['email'] ?? TestMode::settings()['email'] ?? $request->user()->email;
                $password = $validated['password'] ?? $this->password();
                $result = $generator->firstRound($round, (int) $validated['num_applications'], (string) $email, $size, $password);
                $made = count($result['applications']);

                return response()->json([
                    // `success` keeps this shape through the program routes' response middleware, so a refusal still lists its reasons
                    'success' => $made > 0,
                    'message' => $made > 0
                        ? "Generated {$made} of {$validated['num_applications']} applications for {$round->round_name}."
                        : 'No application was generated. '.($result['errors'][0] ?? ''),
                    'data' => [
                        'round_id' => $round->id,
                        'round_name' => $round->round_name,
                        'program_id' => $program->id,
                        'program_title' => $program->program_title,
                        'batch' => $batch,
                        'mailbox' => $email,
                        'accounts_created' => $result['accounts_created'],
                        // Shown once so the tester can sign in as these applicants (accounts made before keep their password)
                        'password' => $result['accounts_created'] > 0 ? $password : null,
                        'applications_generated' => $made,
                        'applications' => $result['applications'],
                        'errors' => $result['errors'],
                    ],
                ], $made > 0 ? 201 : 422);
            }

            $result = $generator->laterRound($round, (int) $validated['num_applications']);
            $made = count($result['applications']);
            if ($result['waiting'] === 0) {
                return response()->json(['message' => 'No generated application is waiting in this round. Generate applications in round 1, decide them and finalize the round so some advance here, then run this again.'], 422);
            }

            return response()->json([
                'success' => $made > 0,
                'message' => $made > 0 ? "Submitted {$made} generated applications in {$round->round_name}." : 'No generated application could be submitted. '.($result['errors'][0] ?? ''),
                'data' => [
                    'round_id' => $round->id,
                    'round_name' => $round->round_name,
                    'program_id' => $program->id,
                    'program_title' => $program->program_title,
                    'batch' => $batch,
                    'waiting_for_submission' => $result['waiting'],
                    'applications_generated' => $made,
                    'applications' => $result['applications'],
                    'errors' => $result['errors'],
                ],
            ], $made > 0 ? 201 : 422);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['round_id' => $round->id, 'test_mode' => true]);

            return response()->json(['message' => 'Generating applications failed: '.$e->getMessage()], 500);
        }
    }

    /** A password new test accounts can sign in with: letters, digits and a symbol (the app's password rules). */
    private function password(): string
    {
        return 'Test-'.Str::upper(Str::random(3)).random_int(1000, 9999).Str::lower(Str::random(3));
    }
}
