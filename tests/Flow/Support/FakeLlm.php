<?php

namespace Tests\Flow\Support;

use App\Service\AiReview\LlmClient;
use App\Service\AiReview\LlmException;
use App\Service\AiReview\LlmRequest;
use App\Service\AiReview\LlmResponse;

/**
 * The flow's AI provider: deterministic, schema-valid answers per application (Appendix A.7), no network.
 *
 *  - The application is recognised by its business name in the prompt (FixtureTexts::BUSINESSES).
 *  - Scores follow the A.7 "AI scores" table, in the order of the round's criteria; other applications get 70s.
 *  - Findings quote the generated documents verbatim (quote verification passes). APP-003 also cites one sentence
 *    that is in no document (quote_verified=false) and gets an inconsistency finding.
 *  - APP-004's first review reply is not JSON (the analyzer's one repair is exercised).
 *  - An armed error (FakeLlmState::armError, or the text "error-once" in the application) fails one call.
 *  - Token counts are reported (about 4 characters per token) so metering looks real; nothing is charged.
 */
class FakeLlm implements LlmClient
{
    /** A.7 AI scores, in criterion order (weights 30/20/20/20/10). */
    public const AI_SCORES = [
        'APP-001' => [86, 80, 88, 90, 84],
        'APP-002' => [80, 76, 78, 78, 74],
        'APP-004' => [76, 74, 73, 78, 68],
        'APP-007' => [76, 74, 72, 78, 74],
        'APP-003' => [66, 64, 68, 66, 62],
        'APP-006' => [64, 60, 66, 60, 62],
        'APP-005' => [60, 58, 60, 60, 56],
    ];

    public const DEFAULT_SCORE = 70;

    public const MODEL = 'flow-fake-model';

    private string $name = 'groq';

    public function as(string $provider): static
    {
        $clone = clone $this;
        $clone->name = $provider;

        return $clone;
    }

    public function provider(): string
    {
        return $this->name;
    }

    public function model(): string
    {
        return self::MODEL;
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        $prompt = self::promptText($request);
        $ref = self::detectRef($prompt);
        $kind = str_contains($prompt, 'Extract concise facts') ? 'map' : (str_contains($prompt, 'Your reply was invalid') ? 'repair' : 'review');
        if ($request->vision) {
            $kind = 'vision';
        }

        $armed = $ref ? FakeLlmState::takeError($ref) : null;
        if (! $armed && $ref && $kind === 'review' && stripos($prompt, 'error-once') !== false && FakeLlmState::once("error-once:{$ref}")) {
            $armed = LlmException::SERVER_ERROR;
        }
        if ($armed) {
            FakeLlmState::log(['provider' => $this->name, 'ref' => $ref, 'kind' => $kind, 'result' => "error:{$armed}"]);
            throw new LlmException($armed, "flow fake provider: scripted {$armed}", $armed === LlmException::RATE_LIMITED ? 60 : null, 500);
        }

        $json = match ($kind) {
            'map' => self::facts($prompt),
            'vision' => ['text' => ''],
            default => self::review($prompt, $ref),
        };
        $text = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($kind === 'review' && $ref === 'APP-004' && FakeLlmState::once('invalid-json:APP-004')) {
            // Schema-repair path: the first answer is not JSON at all
            $text = 'Sure! Here is my review: the business looks strong overall (scores to follow).';
            $json = null;
        }

        $tokensIn = (int) ceil(mb_strlen(json_encode($request->messages)) / 4);
        $tokensOut = (int) ceil(mb_strlen($text) / 4);
        FakeLlmState::log(['provider' => $this->name, 'ref' => $ref, 'kind' => $kind, 'result' => $json === null ? 'invalid_json' : 'ok', 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut]);

        return new LlmResponse($text, $json, $tokensIn, $tokensOut, 'stop', $this->name, self::MODEL,
            ['prompt_tokens' => $tokensIn, 'completion_tokens' => $tokensOut, 'total_tokens' => $tokensIn + $tokensOut, 'cost' => 0],
            'flow-'.substr(sha1($text.microtime()), 0, 12), 5);
    }

    public static function promptText(LlmRequest $request): string
    {
        return collect($request->messages)->map(fn ($m) => is_array($m['content'] ?? null) ? json_encode($m['content']) : (string) ($m['content'] ?? ''))->implode("\n");
    }

    public static function detectRef(string $prompt): ?string
    {
        foreach (FixtureTexts::BUSINESSES as $ref => $name) {
            if (stripos($prompt, $name) !== false) {
                return $ref;
            }
        }
        // The redactor may hide a word that is also the applicant's name; the first word is distinctive enough
        foreach (FixtureTexts::BUSINESSES as $ref => $name) {
            $first = explode(' ', $name)[0];
            if (strlen($first) > 4 && preg_match('/\b'.preg_quote($first, '/').'\b/i', $prompt)) {
                return $ref;
            }
        }
        if (preg_match('/\bAPP-\d{3}\b/', $prompt, $m)) {
            return $m[0];
        }

        return null;
    }

    /** @return array<int, array{type:string,id:string,label:string,page:?int,text:string}> */
    public static function blocks(string $prompt): array
    {
        // review blocks: id="D12 | Pitch deck | page 3"; map chunks: id="D12"
        preg_match_all('~<applicant_data id="([AD])(\d+)(?: \| ([^"]*?))?(?: \| page (\d+))?">\s*(.*?)\s*</applicant_data>~s', $prompt, $m, PREG_SET_ORDER);

        return array_map(fn ($b) => [
            'type' => $b[1] === 'A' ? 'answer' : 'document', 'id' => $b[1].$b[2], 'label' => $b[3] ?? '',
            'page' => ($b[4] ?? '') !== '' ? (int) $b[4] : null, 'text' => $b[5] ?? '',
        ], $m);
    }

    /** @return array<int, array{name:string,max:float}> criteria as listed in the prompt */
    public static function criteria(string $prompt): array
    {
        preg_match_all('~^- "([^"]+)" \(score 0 to ([\d.]+)~m', $prompt, $m, PREG_SET_ORDER);

        return array_map(fn ($c) => ['name' => $c[1], 'max' => (float) $c[2]], $m);
    }

    private static function review(string $prompt, ?string $ref): array
    {
        $business = $ref ? (FixtureTexts::BUSINESSES[$ref] ?? 'The business') : 'The business';
        $table = self::AI_SCORES[$ref] ?? [];
        $scores = [];
        foreach (self::criteria($prompt) as $i => $c) {
            $raw = $table[$i] ?? self::DEFAULT_SCORE;
            $score = $c['max'] > 0 && $c['max'] != 100.0 ? round($raw / 100 * $c['max'], 2) : $raw;
            $scores[] = [
                'criterion' => $c['name'], 'score' => min($score, $c['max'] ?: $score), 'max' => $c['max'],
                'rationale' => "The applicant gives clear evidence for {$c['name']}, so this earns {$score} of {$c['max']}.",
            ];
        }

        $blocks = self::blocks($prompt);
        $findings = [];
        $traction = self::firstBlock($blocks, 'traction');
        if ($traction) {
            $findings[] = self::finding('traction', 'strength', 'Farmers already onboarded', 'The pitch deck reports early traction with farmers and a cold chain partner.', $traction, self::sentence($traction['text'], 'farmers onboarded'));
        }
        $revenue = self::firstBlock($blocks, 'Revenue grew');
        if ($revenue) {
            $findings[] = self::finding('business_viability', 'strength', 'Revenue is growing', 'The business plan shows revenue growth over two years.', $revenue, self::sentence($revenue['text'], 'Revenue grew'));
        }
        if ($ref === 'APP-003') {
            $plan = $revenue ?? self::firstBlock($blocks, 'business plan') ?? ($blocks[0] ?? null);
            if ($plan) {
                // In no document: quote verification must mark it unverified
                $findings[] = self::finding('market_opportunity', 'strength', 'County supply contracts', 'The plan claims supply contracts with county governments.', $plan, FixtureTexts::FABRICATED_QUOTE);
            }
            if ($revenue) {
                $findings[] = self::finding('business_viability', 'inconsistency', 'Revenue does not match the stated stage',
                    'The business plan reports KES 3.4M revenue, which does not match the early stage given in the answers. Please check.', $revenue, self::sentence($revenue['text'], 'Revenue grew'));
            }
        }
        if (! $findings && ($any = collect($blocks)->first(fn ($b) => mb_strlen($b['text']) > 20))) {
            $findings[] = self::finding('program_alignment', 'info', 'Answer reviewed', 'The applicant answered this question.', $any, self::sentence($any['text'], ''));
        }

        return [
            'summary' => "{$business} serves smallholder farmers and shows evidence of traction. The application is complete enough to score; check the missing items listed.",
            'scores' => $scores,
            'missing_items' => ['Audited financial statements were not provided.'],
            'findings' => $findings,
        ];
    }

    private static function facts(string $prompt): array
    {
        $facts = [];
        foreach (self::blocks($prompt) as $b) {
            $page = $b['page'];
            // map chunks look like "[page 2]\ntext [page 3]\ntext": alternating page number / text
            foreach (preg_split('~\[page (\d+)\]~', $b['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
                if (ctype_digit(trim($part))) {
                    $page = (int) trim($part);

                    continue;
                }
                $text = trim($part);
                if ($text !== '') {
                    $facts[] = ['fact' => mb_substr($text, 0, 120), 'page' => $page, 'quote' => mb_substr($text, 0, 200)];
                }
            }
        }

        return ['facts' => $facts];
    }

    private static function firstBlock(array $blocks, string $needle): ?array
    {
        foreach ($blocks as $b) {
            if ($b['type'] === 'document' && stripos($b['text'], $needle) !== false) {
                return $b;
            }
        }

        return null;
    }

    /** A verbatim sentence of the block that contains $needle (or its first sentence). */
    private static function sentence(string $text, string $needle): string
    {
        $sentences = preg_split('/(?<=[.!?])\s+/', trim($text)) ?: [trim($text)];
        foreach ($sentences as $s) {
            if ($needle === '' || stripos($s, $needle) !== false) {
                return mb_substr(rtrim($s, '.'), 0, 280);
            }
        }

        return mb_substr(rtrim($sentences[0], '.'), 0, 280);
    }

    private static function finding(string $dimension, string $polarity, string $title, string $body, array $block, string $quote): array
    {
        return [
            'dimension' => $dimension, 'polarity' => $polarity, 'title' => $title, 'body' => $body, 'confidence' => 'medium',
            'source_type' => $block['type'], 'source_id' => $block['id'], 'page' => $block['page'], 'quote' => $quote,
        ];
    }
}
