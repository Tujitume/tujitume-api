<?php

namespace App\Service\AiReview;

use App\Models\Auth\User;
use App\Models\Programs\Rounds\RoundRequiredDocument;
use App\Modules\Commercial\Support\Hooks;

/**
 * The AI check of one required document: is the file what it says it is (a business plan, a CV…), for this applicant,
 * and a real document rather than a template or a sample?
 *
 *   verified    it is: the document is marked verified, by the AI system user, with the AI's reason as the note
 *   flagged     something is off: the document stays pending with the AI's reason, and a person verifies or rejects it
 *   unreadable  the file could not be read (or is an identity document, which AI never reads): a person checks it
 *
 * The AI never rejects a document, and never changes one a person has already verified or rejected. The file is read
 * locally (DocumentExtractor); only its redacted text goes to the provider, under the same privacy gate as a review.
 */
class DocumentVerifier
{
    private const MAX_CHARS = 6000;
    private const OUTPUT_TOKENS = 400;

    public function __construct(
        private DocumentExtractor $extractor,
        private ProviderRouter $router,
        private RateGovernor $governor,
        private PrivacyGate $gate,
        private Redactor $redactor,
    ) {
    }

    /**
     * @return array{verdict:string, reason:string}
     *
     * @throws AiUnavailableException when no provider can be used (switched off, no consent, credits, busy)
     */
    public function check(RoundRequiredDocument $document, ?User $by = null): array
    {
        $document->loadMissing(['application.program', 'round']);
        $application = $document->application;
        $program = $application?->program;
        if (! $application || ! $program) {
            throw new AiUnavailableException(null, 'unavailable');
        }
        // A demo's applicants are never sent to the AI
        if (\App\Service\Demo\DemoWorld::isDemoRound($document->round)) {
            throw new AiUnavailableException(null, 'demo');
        }

        $extraction = $this->extractor->extract('round_document', (int) $document->id, (string) $document->file_path, (string) $document->document_type, (string) ($document->original_filename ?: $document->document_type));

        // An unchanged file the AI already looked at is not sent again
        if ($document->ai_verdict && $document->ai_file_hash && $document->ai_file_hash === $extraction->file_hash) {
            return ['verdict' => $document->ai_verdict, 'reason' => (string) $document->ai_reason];
        }

        if (! in_array($extraction->status, ['ok', 'ocr_ok'], true) || trim((string) $extraction->text_content) === '') {
            $reason = match ($extraction->status) {
                'excluded' => 'Identity and verification documents are never read by AI. Check this one yourself.',
                'too_large' => 'The file is larger than the AI can read. Check this one yourself.',
                'unsupported' => 'The AI cannot read this file type. Check this one yourself.',
                default => 'The AI could not read this file (it may be scanned, damaged or password protected). Check this one yourself.',
            };

            return $this->save($document, 'unreadable', $reason, $extraction->file_hash);
        }

        // Pre-flight: credits and contract, the same way a review is paused (a message, never a charge)
        $organizationId = $this->gate->organizationFor($program)?->id;
        if (app()->bound(Hooks::AI_ACTION_GATE) && ($blocked = app(Hooks::AI_ACTION_GATE)($organizationId, 'document_analysis'))) {
            throw new AiUnavailableException(null, 'credits', false, null, $blocked);
        }

        $applicantName = trim((string) $application->contact_person_name);
        $text = $this->redactor->redact(mb_substr((string) $extraction->text_content, 0, self::MAX_CHARS), $applicantName ?: null);
        $flags = DocumentFlags::of((string) $extraction->text_content);
        $messages = $this->messages($document, (string) ($application->startup_name ?? ''), $text, $flags);

        $response = $this->call(new LlmRequest($messages, $this->schema(), self::OUTPUT_TOKENS), $program, $document, $by);
        $json = $response->json ?? [];
        $verdict = ($json['verdict'] ?? null) === 'verified' ? 'verified' : 'flagged';
        $reason = trim(mb_substr((string) ($json['reason'] ?? ''), 0, 500)) ?: ($verdict === 'verified' ? 'The document matches what was asked for.' : 'The AI was not sure this document is what was asked for.');
        // What code found in the text (it says it is a sample, it has template blanks) always needs a person
        if ($verdict === 'verified' && $flags) {
            $verdict = 'flagged';
            $reason = 'The AI found that '.implode('; ', $flags).'.';
        }

        return $this->save($document, $verdict, $reason, $extraction->file_hash);
    }

    private function save(RoundRequiredDocument $document, string $verdict, string $reason, ?string $hash): array
    {
        $document->forceFill(['ai_verdict' => $verdict, 'ai_reason' => $reason, 'ai_checked_at' => now(), 'ai_file_hash' => $hash])->save();
        // Only a pending document changes: a person's verify or reject always stands
        if ($verdict === 'verified' && $document->verification_status === 'pending') {
            $document->markAsVerified(AiSystemUser::get()->id, 'Checked by AI: '.$reason);
        }

        return ['verdict' => $verdict, 'reason' => $reason];
    }

    private function messages(RoundRequiredDocument $document, string $business, string $text, array $flags): array
    {
        $system = 'You check documents uploaded to a funding application. Decide whether the document is what the program asked for, '
            .'for this applicant, and a real filled-in document (not a blank template, a sample or an unrelated file). '
            .'Personal details in the text are masked; that is expected and is not a problem. '
            .'Answer "verified" only when the content clearly is the requested kind of document. Otherwise answer "flagged". '
            .'Give one short plain sentence as the reason, saying what the document is. Reply with JSON only.';
        $user = "Requested document: {$document->document_type}\n"
            .($business !== '' ? "Applicant business: {$business}\n" : '')
            .($document->original_filename ? "File name: {$document->original_filename}\n" : '')
            .($flags ? 'Notes found in code: '.implode('; ', $flags)."\n" : '')
            ."Document text (may be cut):\n<<<\n{$text}\n>>>\n"
            .'Reply as {"verdict": "verified" | "flagged", "reason": "..."}';

        return [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]];
    }

    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'verdict' => ['type' => 'string', 'enum' => ['verified', 'flagged']],
                'reason' => ['type' => 'string'],
            ],
            'required' => ['verdict', 'reason'],
            'additionalProperties' => false,
        ];
    }

    /** One small call, with failover to the next provider; usage is logged (and metered) as a document check. */
    private function call(LlmRequest $request, \App\Models\Programs\Program $program, RoundRequiredDocument $document, ?User $by): LlmResponse
    {
        $skip = [];
        $est = (int) ceil(mb_strlen(json_encode($request->messages)) / 3.3) + $request->maxTokens;
        $organizationId = $this->gate->organizationFor($program)?->id;
        $workspaceId = $program->organization_id ? \App\Models\Organizations\Workspace::where('organization_id', $program->organization_id)->value('id') : null;
        $context = [
            'user_id' => $by?->id, 'workspace_id' => $workspaceId, 'program_id' => $program->id, 'round_id' => $document->round_id,
            'application_id' => $document->application_id, 'operation' => 'document_check',
        ];

        for ($i = 0; $i < 3; $i++) {
            $pick = $this->router->pick($program, $est, $skip);
            if (! $pick['client']) {
                throw new AiUnavailableException($pick['wait'], $skip ? 'provider_unavailable' : ($pick['reason'] ?? 'unavailable'));
            }
            $client = $pick['client'];
            try {
                $response = $client->complete($request);
                app(AiUsageTrackingService::class)->recordUsage($context + ['provider' => $client->provider()], [
                    'provider' => $response->provider, 'model' => $response->model, 'request_id' => $response->requestId,
                    'usage' => $response->rawUsage ?: ['input_tokens' => $response->tokensIn, 'output_tokens' => $response->tokensOut], 'duration_ms' => $response->durationMs,
                ]);
                $this->governor->reconcile($client->provider(), $est, $response->tokensIn + $response->tokensOut, $response->model, null, $organizationId, $response->tokensIn, $response->tokensOut);
                if (! is_array($response->json)) {
                    $decoded = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $response->text)), true);
                    if (is_array($decoded)) {
                        $response->json = $decoded;
                    }
                }

                return $response;
            } catch (LlmException $e) {
                app(AiUsageTrackingService::class)->recordUsage($context, ['provider' => $client->provider(), 'model' => $client->model(), 'status' => 'failed', 'error_message' => $e->getMessage()]);
                $this->governor->refund($client->provider(), $est);
                $skip[] = $client->provider();
                $this->governor->cooldown($client->provider(), match ($e->kind) {
                    LlmException::QUOTA_EXHAUSTED => max($e->retryAfter ?? 0, 3600),
                    LlmException::RATE_LIMITED => max($e->retryAfter ?? 0, 60),
                    LlmException::AUTH_ERROR => 3600,
                    default => (int) config('ai_review.provider_cooldown_seconds'),
                });
            }
        }

        throw new AiUnavailableException(null, 'provider_unavailable');
    }
}
