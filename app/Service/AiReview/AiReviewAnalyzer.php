<?php

namespace App\Service\AiReview;

use App\Models\Programs\Ai\ApplicationAiReview;
use App\Models\Programs\Ai\ApplicationDocumentExtraction;
use App\Models\Programs\Program;
use App\Models\Programs\Rounds\ProgramRound;

/** Runs the model call(s): redact, fit to the provider's budget (map-reduce), validate, repair once, verify quotes. */
class AiReviewAnalyzer
{
    /** Providers that rejected our key during this run (the caller tells the owner once). */
    public array $authFailures = [];

    /** Maximum tokens kept for a normal report; small provider limits get a proportional reserve. */
    private const MAX_OUTPUT_RESERVE = 2500;

    public function __construct(
        private ProviderRouter $router,
        private RateGovernor $governor,
        private PrivacyGate $gate,
        private ReviewPromptBuilder $prompts,
        private ResponseValidator $validator,
        private QuoteVerifier $verifier,
        private Redactor $redactor,
    ) {}

    /**
     * @return array{data:array, findings:array, quality:array, usage:array, provider:string, model:string, notes:array}
     *
     * @throws AiUnavailableException
     */
    public function analyze(ApplicationAiReview $review, ProgramRound $round, Program $program, array $input, bool $withScores): array
    {
        $usage = ['tokens_in' => 0, 'tokens_out' => 0, 'calls' => 0];
        $notes = [];
        $this->redactor->lastCount = 0;
        $name = $input['applicant_name'] ?? null;

        // 1. Redacted blocks: answers whole, documents by page
        $blocks = [];
        foreach ($input['sources'] as $source) {
            if ($source['type'] === 'answer') {
                $isName = ScoreGuard::kind((string) $source['label']) === 'name';
                $blocks[] = ['type' => 'answer', 'id' => $source['id'], 'label' => $source['label'], 'text' => $isName ? $this->redactor->describeName((string) $source['text']) : $this->redactor->redact($source['text'], $name)];
            } else {
                // What a reviewer would notice about the document at a glance (it says it is fictional, has a placeholder email...), told to the model with its label
                $flags = DocumentFlags::of((string) ($source['text'] ?? ''));
                $label = $source['label'].($flags ? ' (notes: '.implode('; ', $flags).')' : '');
                foreach ($source['pages'] ?? [1 => $source['text']] as $page => $text) {
                    if (trim($text) === '') {
                        continue;
                    }
                    $blocks[] = ['type' => 'document', 'id' => $source['id'], 'label' => $label, 'page' => $page, 'text' => $this->redactor->redact($text, $name)];
                }
            }
        }

        // 2. Fit the provider budget; too big means map (cached per-document digests) then reduce
        $limit = $this->tokenLimit($program);
        $reserveOut = $this->outputReserve($limit);
        $budgetChars = $this->budgetChars($limit, $reserveOut);
        $totalChars = array_sum(array_map(fn ($b) => mb_strlen($b['text']), $blocks));
        $messagesProbe = $this->prompts->review($program, $round, $input, [], $withScores);
        $overhead = mb_strlen(json_encode($messagesProbe));
        $available = max(2000, $budgetChars - $overhead);

        if ($totalChars > $available) {
            $notes[] = 'The application was too long for one pass, so documents were summarised first (map-reduce).';
            $blocks = $this->mapReduceBlocks($blocks, $input, $program, $review, $available, $usage, $notes);
        }
        $blocks = $this->trimToFit($blocks, $available, $notes);

        // 3. Reduce / single pass. The wrappers around each block and the JSON escaping add to the size that the character count above does not
        // see, so measure the real request and trim the content until it fits the provider's limit (a request that can never fit is refused, not delayed).
        for ($i = 0; $i < 6; $i++) {
            $messages = $this->prompts->review($program, $round, $input, $blocks, $withScores);
            $estimate = (int) ceil(mb_strlen(json_encode($messages)) / 3.3) + $reserveOut;
            if ($estimate <= $limit) {
                break;
            }
            $kept = array_sum(array_map(fn ($b) => mb_strlen($b['text']), $blocks));
            $blocks = $this->trimToFit($blocks, max(1200, $kept - (int) (($estimate - $limit + 150) * 3.3)), $notes);
        }
        $notes = array_values(array_unique($notes));
        // Each criterion with its top score, so the reply is checked against the rubric (ISSUE-35)
        $rubric = app(\App\Service\Program\RubricCalculator::class);
        $criteria = collect($round->scoring_criteria ?? [])->map(fn ($c) => ['name' => (string) ($c['name'] ?? ''), 'max' => $rubric->maxScoreFor($c)])->all();
        $schema = $this->prompts->schema($withScores, array_column($criteria, 'name'));
        $repairs = 0;
        // The reply format and room the repair below asks with (a second try without the format keeps it off)
        $format = $schema;
        $room = $reserveOut;

        $response = $this->call(new LlmRequest($messages, $schema, $reserveOut), $program, $review, $usage);
        // A reply cut off at the token limit is never a whole report, even when part of it reads as JSON
        if ($response->json === null || $response->finishReason === 'length') {
            // Cut off, or no JSON at all (the model got stuck repeating itself). Showing it that reply again only repeats
            // the problem, so ask afresh: without the reply-format constraint (a model can loop inside it) and with more room.
            $this->noteUnusable($response, $review);
            $repairs++;
            $promptTokens = (int) ceil(mb_strlen(json_encode($messages)) / 3.3);
            $room = min(2 * $reserveOut, max($reserveOut, $limit - $promptTokens - 100));
            $format = null;
            $retry = [...$messages, ['role' => 'user', 'content' => 'Reply with one JSON object only, in the requested shape. No other text, no code fences.']];
            $response = $this->call(new LlmRequest($retry, null, $room), $program, $review, $usage);
            if ($response->json === null || $response->finishReason === 'length') {
                $this->noteUnusable($response, $review);

                throw new \UnexpectedValueException('The model did not return a valid report after a second try: '.($response->finishReason === 'length' ? 'the reply was cut off at the token limit' : 'reply is not a JSON object'));
            }
        }
        $result = $this->validator->validate($response->json, $criteria, $withScores);
        // ISSUE-35: an answer that does not fit the rubric is sent back once, like an invalid one
        if ($result['errors'] || $result['rubric_issues']) {
            $repairs++;
            $first = $result;
            try {
                $response = $this->call(new LlmRequest($this->prompts->repair($messages, $response->text, array_merge($result['errors'], $result['rubric_issues'])), $format, $room), $program, $review, $usage);
                $result = $this->validator->validate($response->json, $criteria, $withScores);
            } catch (AiUnavailableException $e) {
                throw $e;
            } catch (\Throwable $e) {
                // The repair could not be had: keep the first answer when it was only off the rubric
                if ($first['errors']) throw $e;
                $result = $first;
            }
            // A repair that is worse (unusable) than a first answer that only missed the rubric: keep the first
            if ($result['errors'] && ! $first['errors']) $result = $first;
        }
        if ($result['errors']) {
            throw new \UnexpectedValueException('The model did not return a valid report after one repair: '.implode('; ', array_slice($result['errors'], 0, 3)));
        }
        // Still off the rubric after the repair: the scores are capped / zero-filled, and the review needs a person
        $rubricIssues = $result['rubric_issues'];

        // A name, email and phone number are checked in code, whatever the model made of the masked value
        if ($withScores) {
            $result['data']['scores'] = app(ScoreGuard::class)->apply($result['data']['scores'], $round, $input);
        }

        // 4. Verify every quote against the locally extracted source text
        $sources = collect($input['sources'])->all();
        $docMeta = collect($input['documents'])->keyBy('extraction_id');
        $findings = [];
        $cited = 0;
        $verified = 0;
        foreach ($result['data']['findings'] as $f) {
            $isSourced = in_array($f['source_type'], ['answer', 'document'], true);
            $ok = false;
            $ref = null;
            if ($isSourced) {
                $cited++;
                $ref = ['type' => $f['source_type'], 'id' => $f['source_id'], 'page' => $f['page']];
                $src = $this->verifier->find($ref, $sources);
                $ok = $src ? $this->verifier->verify($f['quote'], $ref, $sources) : false;
                if ($ok) {
                    $verified++;
                }
                $ref['label'] = $src['label'] ?? null;
                if ($f['source_type'] === 'document' && $docMeta->has($f['source_id'])) {
                    $d = $docMeta[$f['source_id']];
                    $ref += ['file_path' => $d['path'], 'document_source_type' => $d['source_type'], 'document_source_id' => $d['source_id']];
                } elseif ($f['source_type'] === 'answer') {
                    $ref += ['response_id' => $f['source_id']];
                }
            }
            $findings[] = $f + ['quote_verified' => $ok, 'source_ref' => $ref];
        }

        $quality = [
            'verified_quote_ratio' => $cited ? round($verified / $cited, 3) : 1.0,
            'cited_findings' => $cited, 'verified_findings' => $verified,
            'schema_repairs' => $repairs, 'redactions' => $this->redactor->lastCount,
        ];

        return [
            'data' => $result['data'], 'findings' => $findings, 'quality' => $quality, 'usage' => $usage,
            'rubric_issues' => $rubricIssues,
            'provider' => $response->provider, 'model' => $response->model, 'notes' => $notes,
        ];
    }

    // ── budget & chunking ─────────────────────────────────────────────────────

    /** The smallest context or tokens-per-minute limit among the providers this program may use. */
    private function tokenLimit(Program $program): int
    {
        $tokens = PHP_INT_MAX;
        foreach ($this->gate->allowedProviders($program) as $p) {
            $cfg = config("ai_review.providers.{$p}");
            $tokens = min($tokens, (int) $cfg['context_tokens'], (int) $cfg['limits']['tpm']);
        }

        return $tokens === PHP_INT_MAX ? 6000 : $tokens;
    }

    private function outputReserve(int $limit): int
    {
        return min(self::MAX_OUTPUT_RESERVE, max(1200, (int) floor($limit * 0.25)));
    }

    private function budgetChars(int $limit, int $reserveOut): int
    {
        return max(2500, (int) (($limit - $reserveOut - 400) * 3.3));
    }

    private function trimToFit(array $blocks, int $available, array &$notes): array
    {
        $used = 0;
        $out = [];
        $cut = false;
        foreach ($blocks as $b) {
            $len = mb_strlen($b['text']);
            if ($used + $len > $available) {
                $room = $available - $used;
                if ($room > 300) {
                    $b['text'] = mb_substr($b['text'], 0, $room);
                    $out[] = $b;
                    $used = $available;
                }
                $cut = true;

                continue;
            }
            $out[] = $b;
            $used += $len;
        }
        if ($cut) {
            $notes[] = 'Some content was cut to fit the AI provider limits.';
        }

        return $out;
    }

    /** Replace long documents with cached digests so answers + facts fit one reduce call. */
    private function mapReduceBlocks(array $blocks, array $input, Program $program, ApplicationAiReview $review, int $available, array &$usage, array &$notes): array
    {
        $answers = array_values(array_filter($blocks, fn ($b) => $b['type'] === 'answer'));
        $docsById = [];
        foreach ($blocks as $b) {
            if ($b['type'] === 'document') {
                $docsById[$b['id']][] = $b;
            }
        }

        $answerChars = array_sum(array_map(fn ($b) => mb_strlen($b['text']), $answers));
        $perDoc = max(800, (int) (($available - $answerChars) / max(1, count($docsById))));
        $out = $answers;
        // Include the full map prompt in the estimate. Previously only document characters were budgeted, so a
        // 6k-token Amari limit could reject the request before extraction summaries were even produced.
        $limit = $this->tokenLimit($program);
        $mapOutput = min(1200, max(700, (int) floor($limit * 0.18)));
        $mapOverhead = mb_strlen(json_encode($this->prompts->map('D0', '')));
        $mapContentBudget = max(1200, (int) (($limit - $mapOutput - 300) * 3.3) - $mapOverhead);
        $perChunk = max(1200, min((int) ($available * 0.8), $mapContentBudget));

        foreach ($docsById as $id => $pages) {
            $ext = ApplicationDocumentExtraction::find($id);
            $facts = $ext?->digest['facts'] ?? null;
            if ($facts === null) {
                $facts = [];
                $text = collect($pages)->map(fn ($p) => "[page {$p['page']}]\n{$p['text']}")->implode("\n");
                foreach (str_split($text, $perChunk) as $chunk) {
                    $resp = $this->call(new LlmRequest($this->prompts->map("D{$id}", $chunk), $this->prompts->mapSchema(), $mapOutput), $program, $review, $usage);
                    foreach (($resp->json['facts'] ?? []) as $fact) {
                        if (is_array($fact) && is_string($fact['fact'] ?? null)) {
                            $facts[] = ['fact' => mb_substr($fact['fact'], 0, 300), 'page' => $fact['page'] ?? null, 'quote' => mb_substr((string) ($fact['quote'] ?? ''), 0, 300)];
                        }
                    }
                }
                $ext?->update(['digest' => ['facts' => $facts]]);
            }
            $lines = [];
            foreach ($facts as $f) {
                $lines[] = (isset($f['page']) ? "p.{$f['page']}: " : '').$f['fact'].(! empty($f['quote']) ? ' — "'.$f['quote'].'"' : '');
            }
            $out[] = ['type' => 'document', 'id' => $id, 'label' => $pages[0]['label'].' (summary of facts)', 'text' => mb_substr(implode("\n", $lines), 0, $perDoc)];
        }

        return $out;
    }

    // ── provider call with failover ───────────────────────────────────────────

    private function call(LlmRequest $request, Program $program, ApplicationAiReview $review, array &$usage): LlmResponse
    {
        $skip = [];
        $kinds = [];
        $refused = null;
        $est = (int) ceil(mb_strlen(json_encode($request->messages)) / 3.3) + $request->maxTokens;
        $organizationId = $this->gate->organizationFor($program)?->id;

        for ($i = 0; $i < 6; $i++) {
            $pick = $this->router->pick($program, $est, $skip);
            if (! $pick['client']) {
                if ($skip) {
                    // Every provider tried refused this request itself: waiting will not change that
                    if ($refused && ! array_diff($kinds, [LlmException::BAD_REQUEST])) {
                        throw new \UnexpectedValueException('The provider refused the request: '.$refused->getMessage());
                    }
                    // Only limits (rate / quota / an empty prepaid balance) are worth waiting for; outages and bad keys will not fix themselves
                    $onlyLimits = $kinds && ! array_diff($kinds, [LlmException::RATE_LIMITED, LlmException::QUOTA_EXHAUSTED, LlmException::PAYMENT_REQUIRED]);
                    $wait = $onlyLimits ? collect($skip)->map(fn ($p) => $this->governor->cooldownRemaining($p))->filter()->min() : null;
                    throw new AiUnavailableException($wait ?: null, $this->authFailures ? 'auth_error' : ($onlyLimits ? 'quota' : 'provider_unavailable'), (bool) $this->authFailures, $this->authFailures[0] ?? null);
                }
                throw new AiUnavailableException($pick['wait'], $pick['reason'] ?? 'unavailable');
            }

            $client = $pick['client'];
            try {
                $response = $client->complete($request);
                $program->loadMissing('organization');
                $workspaceId = $program->organization_id ? \App\Models\Organizations\Workspace::where('organization_id', $program->organization_id)->value('id') : null;
                app(AiUsageTrackingService::class)->recordUsage([
                    'user_id' => $review->initiated_by_user_id, 'workspace_id' => $workspaceId,
                    'program_id' => $program->id, 'round_id' => $review->round_id, 'application_id' => $review->application_id,
                    'evaluation_run_id' => $review->id, 'operation' => 'review', 'provider' => $client->provider(),
                ], ['provider' => $response->provider, 'model' => $response->model, 'request_id' => $response->requestId,
                    'usage' => $response->rawUsage, 'duration_ms' => $response->durationMs]);
                $this->governor->reconcile($client->provider(), $est, $response->tokensIn + $response->tokensOut, $response->model, $review->id, $organizationId, $response->tokensIn, $response->tokensOut);
                $usage['tokens_in'] += $response->tokensIn;
                $usage['tokens_out'] += $response->tokensOut;
                $usage['calls']++;

                return $response;
            } catch (LlmException $e) {
                app(AiUsageTrackingService::class)->recordUsage([
                    'user_id' => $review->initiated_by_user_id, 'program_id' => $program->id, 'round_id' => $review->round_id,
                    'application_id' => $review->application_id, 'evaluation_run_id' => $review->id, 'operation' => 'review',
                ], ['provider' => $client->provider(), 'model' => $client->model(), 'status' => 'failed', 'error_message' => $e->getMessage()]);
                $this->governor->refund($client->provider(), $est);
                $skip[] = $client->provider();
                $kinds[] = $e->kind;
                match ($e->kind) {
                    LlmException::AUTH_ERROR => $this->authFail($client->provider()),
                    LlmException::QUOTA_EXHAUSTED => $this->governor->cooldown($client->provider(), max($e->retryAfter ?? 0, 3600)),
                    LlmException::RATE_LIMITED => $this->governor->cooldown($client->provider(), max($e->retryAfter ?? 0, 60)),
                    // The account is out of credit (DeepInfra 402): the backups answer until someone tops it up
                    LlmException::PAYMENT_REQUIRED => $this->paymentRequired($client->provider(), $e),
                    // This provider refused this request (a different API, or too long for it): a backup may still take it
                    LlmException::BAD_REQUEST => $refused = $e,
                    default => $this->governor->cooldown($client->provider(), (int) config('ai_review.provider_cooldown_seconds')),
                };
            }
        }

        throw new AiUnavailableException(null, 'provider_unavailable');
    }

    /**
     * Logs why a reply held no JSON (cut off, mostly blank, or prose), never its text: the reply can quote applicant data.
     */
    private function noteUnusable(LlmResponse $response, ApplicationAiReview $review): void
    {
        $chars = strlen($response->text);
        logger()->warning('ai-review: the AI reply held no usable JSON', [
            'review_id' => $review->id, 'provider' => $response->provider, 'model' => $response->model,
            'finish_reason' => $response->finishReason, 'tokens_out' => $response->tokensOut,
            'reasoning_tokens' => $response->rawUsage['completion_tokens_details']['reasoning_tokens'] ?? null,
            'reply_chars' => $chars, 'blank_share' => $chars ? round(1 - strlen((string) preg_replace('/\s+/', '', $response->text)) / $chars, 2) : null,
            'starts_with_brace' => str_starts_with(ltrim($response->text), '{'),
        ]);
    }

    private function paymentRequired(string $provider, LlmException $e): void
    {
        if (! $this->governor->cooldownRemaining($provider)) {
            logger()->warning('ai-review: the provider account has no balance; backups are used until it is topped up', ['provider' => $provider, 'status' => $e->status]);
        }
        $this->governor->cooldown($provider, max($e->retryAfter ?? 0, (int) config('ai_review.payment_cooldown_seconds', 900)));
    }

    private function authFail(string $provider): void
    {
        $this->authFailures[] = $provider;
        $this->governor->cooldown($provider, 3600);
    }
}
