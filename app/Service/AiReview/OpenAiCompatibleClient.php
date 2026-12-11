<?php

namespace App\Service\AiReview;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** One chat-completions client for every provider; providers differ only by config. */
class OpenAiCompatibleClient implements LlmClient
{
    /** Settings a provider/model refused in this process, keyed 'provider|model' (see refusedSettings). */
    private static array $refused = [];

    public function __construct(private string $name, private array $cfg)
    {
    }

    public function provider(): string { return $this->name; }

    public function model(): string { return (string) ($this->cfg['model'] ?? ''); }

    public function complete(LlmRequest $request): LlmResponse
    {
        $model = $request->vision && ! empty($this->cfg['vision_model']) ? $this->cfg['vision_model'] : $this->model();
        $messages = $request->messages;

        if ($request->images) {
            $last = array_pop($messages);
            $parts = [['type' => 'text', 'text' => is_array($last['content']) ? json_encode($last['content']) : (string) $last['content']]];
            foreach ($request->images as $image) {
                $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $image]];
            }
            $messages[] = ['role' => $last['role'], 'content' => $parts];
        }

        // Most providers take max_tokens and temperature 0; newer OpenAI models take max_completion_tokens and only their
        // default temperature (config: max_tokens_param, temperature => null)
        $payload = [
            'model' => $model,
            'messages' => $messages,
            (string) ($this->cfg['max_tokens_param'] ?? 'max_tokens') => min($request->maxTokens, (int) ($this->cfg['max_output_tokens'] ?? $request->maxTokens)),
        ];
        $temperature = array_key_exists('temperature', $this->cfg) ? $this->cfg['temperature'] : 0;
        if ($temperature !== null) {
            $payload['temperature'] = $temperature;
        }

        // Provider-specific fields from config (for example reasoning_effort)
        $payload = array_merge($payload, (array) ($this->cfg['extra'] ?? []));

        if ($request->jsonSchema && ! empty($this->cfg['supports_json_schema'])) {
            $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'review', 'strict' => false, 'schema' => $request->jsonSchema]];
        } elseif ($request->jsonSchema && ! empty($this->cfg['supports_json_mode'])) {
            $payload['response_format'] = ['type' => 'json_object'];
        }
        if ($request->jsonSchema && empty($this->cfg['supports_json_schema'])) {
            // Strict instruction for providers without schema support
            $payload['messages'][] = ['role' => 'user', 'content' => 'Reply with a single JSON object only. No prose, no code fences.'];
        }

        // A setting this provider refused before (in this process) is not sent again
        $payload = $this->adapt($payload, self::$refused[$this->name.'|'.$model] ?? []);

        $startedAt = microtime(true);
        for ($attempt = 0; ; $attempt++) {
            try {
                $response = Http::withToken((string) ($this->cfg['api_key'] ?? ''))
                    ->acceptJson()
                    ->connectTimeout((int) config('ai_review.timeouts.connect', 10))
                    ->timeout((int) config('ai_review.timeouts.request', 90))
                    ->post(rtrim((string) $this->cfg['base_url'], '/').'/chat/completions', $payload);
            } catch (ConnectionException $e) {
                throw new LlmException(LlmException::SERVER_ERROR, 'Provider unreachable.');
            }
            if ($response->successful()) {
                break;
            }

            // A 400 that names one of our optional settings (response format, token limit name, temperature, reasoning effort)
            // is sent again once without it, so a provider with a different API shape still answers instead of failing the review
            $fixes = $response->status() === 400 && $attempt < 2 ? $this->refusedSettings((string) $response->body(), $payload) : [];
            if (! $fixes) {
                throw $this->classify($response->status(), (string) $response->body(), $response->header('Retry-After'));
            }
            $key = $this->name.'|'.$model;
            self::$refused[$key] = array_values(array_unique([...(self::$refused[$key] ?? []), ...$fixes]));
            $payload = $this->adapt($payload, $fixes);
        }

        $data = $response->json() ?? [];
        $text = (string) ($data['choices'][0]['message']['content'] ?? '');

        return new LlmResponse(
            $text,
            $this->parseJson($text),
            (int) ($data['usage']['prompt_tokens'] ?? 0),
            (int) ($data['usage']['completion_tokens'] ?? 0),
            $data['choices'][0]['finish_reason'] ?? null,
            $this->name,
            (string) ($data['model'] ?? $model),
            (array) ($data['usage'] ?? []),
            isset($data['id']) ? (string) $data['id'] : null,
            (int) round((microtime(true) - $startedAt) * 1000),
        );
    }

    /**
     * Which of our optional settings a 400 error names: 'json_schema' (fall back to JSON mode), 'response_format'
     * (no format at all), 'max_tokens' (use the other name), 'temperature' and 'reasoning_effort' (leave them out).
     */
    private function refusedSettings(string $body, array $payload): array
    {
        $lower = strtolower($body);
        $fixes = [];
        if (isset($payload['response_format']) && (str_contains($lower, 'response_format') || str_contains($lower, 'json_schema') || str_contains($lower, 'json schema') || str_contains($lower, 'structured output'))) {
            $fixes[] = ($payload['response_format']['type'] ?? null) === 'json_schema' && ! empty($this->cfg['supports_json_mode']) ? 'json_schema' : 'response_format';
        }
        // The limit's NAME is switched only when the error says it is not supported (a too-large value is a different error)
        $limit = isset($payload['max_completion_tokens']) ? 'max_completion_tokens' : 'max_tokens';
        $unsupported = (bool) preg_match('/unsupported|not supported|does not support|unknown|unrecognized|not permitted|extra (fields|inputs)|not allowed|instead/', $lower);
        if ($unsupported && (str_contains($lower, $limit) || ($limit === 'max_tokens' && str_contains($lower, 'max_completion_tokens')))) {
            $fixes[] = 'max_tokens';
        }
        if (array_key_exists('temperature', $payload) && str_contains($lower, 'temperature')) {
            $fixes[] = 'temperature';
        }
        if (isset($payload['reasoning_effort']) && (str_contains($lower, 'reasoning_effort') || str_contains($lower, 'reasoning effort'))) {
            $fixes[] = 'reasoning_effort';
        }

        return $fixes;
    }

    /** The payload without (or with the other form of) the refused settings. */
    private function adapt(array $payload, array $fixes): array
    {
        foreach ($fixes as $fix) {
            if ($fix === 'json_schema' && ($payload['response_format']['type'] ?? null) === 'json_schema') {
                $payload['response_format'] = ['type' => 'json_object'];
                $payload['messages'][] = ['role' => 'user', 'content' => 'Reply with a single JSON object only. No prose, no code fences.'];
            } elseif ($fix === 'response_format' && isset($payload['response_format'])) {
                if (($payload['response_format']['type'] ?? null) === 'json_schema') {
                    $payload['messages'][] = ['role' => 'user', 'content' => 'Reply with a single JSON object only. No prose, no code fences.'];
                }
                unset($payload['response_format']);
            } elseif ($fix === 'max_tokens') {
                [$from, $to] = isset($payload['max_completion_tokens']) ? ['max_completion_tokens', 'max_tokens'] : ['max_tokens', 'max_completion_tokens'];
                if (isset($payload[$from])) {
                    $payload[$to] = $payload[$from];
                    unset($payload[$from]);
                }
            } elseif ($fix === 'temperature' || $fix === 'reasoning_effort') {
                unset($payload[$fix]);
            }
        }

        return $payload;
    }

    /** Tolerant JSON parsing: strips code fences and finds the outermost object. */
    public function parseJson(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') return null;
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);
        $decoded = json_decode($text, true);
        if (is_array($decoded)) return $decoded;

        // The outermost object; when text before it holds a brace too (a sentence of reasoning), each later '{' is tried
        $end = strrpos($text, '}');
        $start = strpos($text, '{');
        for ($tries = 0; $start !== false && $end !== false && $start < $end && $tries < 50; $tries++) {
            $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
            if (is_array($decoded)) return $decoded;
            $start = strpos($text, '{', $start + 1);
        }

        return null;
    }

    private function classify(int $status, string $body, ?string $retryAfter): LlmException
    {
        $retry = $retryAfter !== null && is_numeric($retryAfter) ? (int) ceil((float) $retryAfter) : null;
        $lower = strtolower($body);

        return match (true) {
            $status === 429 && (str_contains($lower, 'quota') || str_contains($lower, 'per day') || str_contains($lower, 'daily'))
                => new LlmException(LlmException::QUOTA_EXHAUSTED, 'Provider quota exhausted.', $retry, $status),
            $status === 429 => new LlmException(LlmException::RATE_LIMITED, 'Provider rate limit reached.', $retry, $status),
            // DeepInfra answers 402 "You need positive balance" when the prepaid balance is empty
            $status === 402 || str_contains($lower, 'positive balance') || str_contains($lower, 'insufficient balance')
                => new LlmException(LlmException::PAYMENT_REQUIRED, 'The provider account has no balance left.', $retry, $status),
            in_array($status, [401, 403], true) => new LlmException(LlmException::AUTH_ERROR, 'Provider rejected the API key.', null, $status),
            $status === 404 || (str_contains($lower, 'model') && (str_contains($lower, 'not found') || str_contains($lower, 'does not exist') || str_contains($lower, 'decommissioned')))
                => new LlmException(LlmException::MODEL_NOT_FOUND, 'Provider does not know this model.', null, $status),
            $status >= 500 => new LlmException(LlmException::SERVER_ERROR, 'Provider error.', $retry, $status),
            default => new LlmException(LlmException::BAD_REQUEST, 'Provider refused the request.', null, $status),
        };
    }
}
