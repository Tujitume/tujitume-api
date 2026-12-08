<?php

namespace App\Service\AiReview;

use App\Models\Programs\Ai\ApplicationAiFinding;
use App\Models\Programs\Ai\ApplicationAiReview;
use App\Models\Programs\Rounds\ReviewerApplicationAssignment;
use App\Service\Program\RubricCalculator;

/** The pipeline for one review: extract -> deterministic checks -> AI analysis -> findings -> (score | notify). */
class AiReviewRunner
{
    public function __construct(
        private ReviewInputBuilder $inputs,
        private DeterministicChecker $checker,
        private AiReviewAnalyzer $analyzer,
        private AiScoringService $scoring,
        private AiReviewNotifier $notifier,
        private RubricCalculator $rubric,
    ) {
    }

    /** What the current run did, for usage metering (Commercial module seam); null until a run really starts. */
    private ?array $metered = null;

    /** @return array{release:?int} seconds to wait before running again, or null when finished */
    public function run(ApplicationAiReview $review): array
    {
        $this->metered = null;
        // Last guard for a review queued some other way: a demo's applicants are never sent to the AI
        if (\App\Service\Demo\DemoWorld::isDemoRound($review->round)) {
            $review->update(['status' => ApplicationAiReview::STATUS_FAILED, 'error' => 'AI review does not run in a demo.', 'attempts' => 99]);

            return ['release' => null];
        }
        $result = $this->process($review);
        // Commercial module seam: one usage event per run (never fails the review; the hook swallows its own errors)
        if ($this->metered !== null && app()->bound('commercial.ai_review_meter')) {
            $fresh = $review->fresh();
            app('commercial.ai_review_meter')($fresh, $this->metered + ['status' => $fresh->status]);
        }

        return $result;
    }

    private function process(ApplicationAiReview $review): array
    {
        $review->loadMissing(['application', 'round.program.owner']);
        $application = $review->application;
        $round = $review->round;
        $program = $round?->program;

        // Nothing to do when the review no longer applies
        if (! $application || ! $round || ! $program || ! $round->usesAi() || $review->status === ApplicationAiReview::STATUS_STALE
            || $round->status === 'finalized' || (int) $application->current_round_id !== (int) $round->id) {
            return ['release' => null];
        }
        if ($review->input_hash !== $this->inputs->quickHash($application, $round)) {
            $review->update(['status' => ApplicationAiReview::STATUS_STALE]);

            return ['release' => null];
        }

        $review->update(['status' => ApplicationAiReview::STATUS_EXTRACTING, 'started_at' => now(), 'attempts' => $review->attempts + 1]);

        // Commercial module seam: AI credits pre-flight. Out of credits means waiting (paused_credits), never failed; the
        // attempt is given back and the review resumes by itself when credits arrive (PausedWork / ai-reviews:sweep).
        if (app()->bound('commercial.ai_review_gate') && ($pause = app('commercial.ai_review_gate')($review))) {
            $review->update(['status' => ApplicationAiReview::STATUS_PAUSED_CREDITS, 'error' => $pause['pause'], 'attempts' => max(0, $review->attempts - 1)]);

            return ['release' => null];
        }
        $this->metered = ['ai_called' => false, 'documents' => []];

        // 1. Extract documents locally, 2. deterministic checks (always saved, even if AI fails)
        try {
            $input = $this->inputs->build($application, $round);
        } catch (\Throwable $e) {
            return $this->fail($review, 'Application content could not be prepared.');
        }
        $this->metered['documents'] = array_map(fn ($d) => array_intersect_key($d, array_flip(['file_hash', 'method', 'status', 'page_count'])), $input['documents'] ?? []);
        $deterministic = $this->checker->check($round, $input);
        $notes = ['notes' => $input['notes'], 'documents' => array_map(fn ($d) => ['label' => $d['label'], 'status' => $d['status'], 'method' => $d['method'], 'pages' => $d['page_count']], $input['documents']), 'issues' => $input['extraction_issues']];
        $review->update([
            'status' => ApplicationAiReview::STATUS_ANALYZING, 'deterministic_checks' => $deterministic['checks'],
            'missing_items' => $deterministic['missing_items'], 'extraction_notes' => $notes, 'prompt_version' => config('ai_review.prompt_version'),
        ]);

        // 3. AI analysis
        $withScores = true;
        $this->metered['ai_called'] = true;
        try {
            $out = $this->analyzer->analyze($review, $round, $program, $input, $withScores);
        } catch (AiUnavailableException $e) {
            foreach ($this->analyzer->authFailures as $provider) $this->notifier->authError($round, $provider);
            if ($e->wait !== null && ! $e->authError) {
                // Quota or rate limit: wait, never fail the application
                $review->update(['status' => ApplicationAiReview::STATUS_QUEUED, 'attempts' => max(0, $review->attempts - 1)]);

                return ['release' => max(30, $e->wait + random_int(0, 20))];
            }
            // No provider will become usable by itself: keep the deterministic report and flag it.
            // The AI gave nothing (no consent, no provider, switched off, rejected key…), so no credits are charged.
            $this->metered['ai_called'] = false;
            $review->update([
                'status' => ApplicationAiReview::STATUS_NEEDS_ATTENTION,
                'error' => $e->authError ? 'The AI provider rejected its credentials.' : match ($e->reason) {
                    'too_large' => 'This application has more content than the AI provider can read at once, so the AI could not score it. Only the automatic checks ran. You can score it yourself, or press Run again later.',
                    'quota', 'daily_requests', 'requests_per_minute', 'tokens_per_minute' => 'The AI provider is busy or has reached its limit for now. Only the automatic checks ran. Press Run again in a few minutes.',
                    'disabled' => 'AI review is switched off on this platform. Only the automatic checks ran.',
                    'no_provider' => 'No AI provider is set up for this organization. Only the automatic checks ran.',
                    'no_consent' => 'Your organization has not yet confirmed that applicant data may be sent to the AI provider. Only the automatic checks ran. Confirm it in the AI review panel, then press Run again.',
                    default => 'The AI provider could not be reached. Only the automatic checks ran. Press Run again in a few minutes.',
                },
                'completed_at' => now(),
            ]);

            return ['release' => null];
        } catch (\UnexpectedValueException $e) {
            return $this->fail($review, 'The AI answer could not be used. '.$e->getMessage());
        } catch (\Throwable $e) {
            \Log::warning('AI review failed', ['review_id' => $review->id, 'class' => get_class($e)]);

            return $this->fail($review, 'The AI review hit an unexpected error.');
        }

        $this->store($review, $out, $input);
        $rubricIssues = $out['rubric_issues'] ?? [];

        // 4. After ready
        if ($round->isAiOnly()) {
            $result = $this->scoring->scoreApplication($review->fresh(), $application->fresh(), $round);
            if (! $result['scored']) {
                $review->update(['status' => ApplicationAiReview::STATUS_NEEDS_ATTENTION, 'error' => $result['reason']]);
            }
        }
        // ISSUE-35: the AI answer did not fit the rubric even after one repair (scores capped / missing ones at 0)
        if ($rubricIssues) {
            $review->update([
                'status' => ApplicationAiReview::STATUS_NEEDS_ATTENTION,
                'error' => 'The AI scores did not fully fit the rubric, so they were capped to each range (and any missing criterion recorded as 0). Check them before relying on this review: '.implode('; ', array_slice($rubricIssues, 0, 3)).'.',
            ]);
        }
        if (! $round->isAiOnly()) {
            // The person this application is assigned to is told (batched, so a long run is a few notices, not one each).
            // With nobody assigned, it is the program owner's to review.
            $reviewerId = ReviewerApplicationAssignment::where(['round_id' => $round->id, 'application_id' => $application->id])->value('reviewer_id')
                ?: $this->notifier->owner($round)?->id;
            if ($reviewerId) $this->notifier->reportReady($round, (int) $reviewerId);
        }

        return ['release' => null];
    }

    private function store(ApplicationAiReview $review, array $out, array $input): void
    {
        $review->findings()->where('author_type', 'ai')->where('status', 'open')->delete();
        foreach ($out['findings'] as $f) {
            ApplicationAiFinding::create([
                'review_id' => $review->id, 'author_type' => 'ai', 'dimension' => $f['dimension'], 'polarity' => $f['polarity'],
                'title' => $f['title'], 'body' => $f['body'], 'confidence' => $f['confidence'], 'status' => 'open',
                'source_type' => $f['source_type'], 'source_ref' => $f['source_ref'], 'page' => $f['page'], 'quote' => $f['quote'],
                'quote_verified' => $f['quote_verified'],
            ]);
        }

        $mapped = $this->scoring->map($review->round, $out['data']['scores'], $review->round->isAiOnly());
        $missing = array_values(array_unique(array_merge($review->missing_items ?? [], $out['data']['missing_items'])));

        $review->update([
            'status' => ApplicationAiReview::STATUS_READY, 'provider' => $out['provider'], 'model' => $out['model'],
            'summary' => $out['data']['summary'], 'suggested_scores' => $out['data']['scores'],
            'suggested_total' => $mapped['ok'] ? $mapped['total'] : null, 'missing_items' => $missing,
            'quality' => $out['quality'], 'usage' => $out['usage'], 'error' => null, 'completed_at' => now(),
            'extraction_notes' => array_merge($review->extraction_notes ?? [], ['notes' => array_values(array_unique(array_merge($input['notes'], $out['notes'])))]),
        ]);
    }

    private function fail(ApplicationAiReview $review, string $message): array
    {
        $max = (int) config('ai_review.retries');
        if ($review->attempts < $max) {
            $review->update(['status' => ApplicationAiReview::STATUS_QUEUED, 'error' => $message]);
            $backoff = config('ai_review.backoff_seconds');

            return ['release' => ($backoff[min($review->attempts - 1, count($backoff) - 1)] ?? 600) + random_int(0, 15)];
        }
        $review->update(['status' => ApplicationAiReview::STATUS_FAILED, 'error' => $message, 'completed_at' => now()]);

        return ['release' => null];
    }
}
