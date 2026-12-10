<?php

namespace App\Http\Controllers\TestData;

use App\Http\Controllers\Controller;
use App\Service\TestMode\AiReviewSimulation;
use App\Service\TestMode\TestMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Test Mode: "Simulate AI review" (see AiReviewSimulation). Only while Test Mode is on, and only for a program
 * organization's own accounts. Every application of a run is really reviewed by the AI provider: real tokens, real cost.
 *
 *   GET  /api/v1/programs/test-data/ai-simulations                     the limits, the expected cost and the team's runs
 *   POST /api/v1/programs/test-data/ai-simulations                     {count, confirm: true} starts a run
 *   POST /api/v1/programs/test-data/ai-simulations/{program}/applications   adds the next applications (a few per request)
 *   GET  /api/v1/programs/test-data/ai-simulations/{program}           where the run is: reviews, tokens, cost, projections
 */
class AiReviewSimulationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denied($request)) return $denied;
        $simulation = new AiReviewSimulation($request->user());
        $count = max(1, min(AiReviewSimulation::max(), (int) $request->query('count', 100)));

        return response()->json(['data' => [
            'max_applications' => AiReviewSimulation::max(),
            'chunk' => AiReviewSimulation::chunk(),
            'refusal' => $simulation->refusal(),
            'estimate' => $simulation->estimate($count),
            // Each document is read up to this many characters (AI_REVIEW_MAX_DOCUMENT_CHARS), so longer files cost no more
            'max_document_chars' => (int) config('ai_review.max_document_chars', 4000),
            'runs' => $simulation->runs(),
        ]])->header('Cache-Control', 'no-store');
    }

    public function start(Request $request): JsonResponse
    {
        if ($denied = $this->denied($request)) return $denied;
        $validated = $request->validate([
            'count' => 'required|integer|min:1|max:'.AiReviewSimulation::max(),
            // The person saw the cost warning and agreed: real applications go to a paid AI provider
            'confirm' => 'accepted',
        ]);
        $simulation = new AiReviewSimulation($request->user());
        // Set up for it, and the provider answers (a balance left, a key it accepts): one tiny call before anything is made
        if ($why = $simulation->refusal() ?? $simulation->preflight()) {
            return response()->json(['success' => false, 'message' => $why], 422);
        }

        $run = $simulation->start((int) $validated['count']);

        return response()->json([
            'success' => true,
            'message' => "Simulation started: {$run['count']} applications will be reviewed by the AI.",
            'data' => $simulation->status($run),
        ], 201);
    }

    public function addApplications(Request $request, int $program): JsonResponse
    {
        if ($denied = $this->denied($request)) return $denied;
        $simulation = new AiReviewSimulation($request->user());
        $run = AiReviewSimulation::find($program);
        if (! $run || ! $simulation->canSee($run)) {
            return response()->json(['success' => false, 'message' => 'Simulation not found.'], 404);
        }

        // A web request makes a few applications (files included) at a time; the page asks again until all are made
        if (! app()->runningInConsole()) {
            @set_time_limit(300);
        }
        $result = $simulation->addApplications($run, AiReviewSimulation::chunk());
        $status = $simulation->status(AiReviewSimulation::find($program) ?? $run);

        return response()->json([
            'success' => $result['made'] > 0 || ! $status['creating'],
            'message' => $result['errors'][0] ?? "Added {$result['made']} applications.",
            'data' => $status + ['made' => $result['made'], 'errors' => $result['errors']],
        ], $result['made'] > 0 || ! $status['creating'] ? 200 : 422);
    }

    public function show(Request $request, int $program): JsonResponse
    {
        if ($denied = $this->denied($request)) return $denied;
        $simulation = new AiReviewSimulation($request->user());
        $run = AiReviewSimulation::find($program);
        if (! $run || ! $simulation->canSee($run)) {
            return response()->json(['message' => 'Simulation not found.'], 404);
        }

        return response()->json(['data' => $simulation->status($run)])->header('Cache-Control', 'no-store');
    }

    /**
     * Test Mode must be on, and the caller must be a program organization account (owner or team member). A run costs
     * real money, so applicants, external reviewers and other account types cannot start one.
     */
    private function denied(Request $request): ?JsonResponse
    {
        if (! TestMode::enabled()) {
            return response()->json(['success' => false, 'message' => 'Test Mode is off. An admin can switch it on in Admin › Test Mode.'], 403);
        }
        if ((int) $request->user()?->user_type_id !== 4) {
            return response()->json(['success' => false, 'message' => 'Only a program organization team can run an AI review simulation.'], 403);
        }

        return null;
    }
}
