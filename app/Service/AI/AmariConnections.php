<?php

namespace App\Service\AI;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Amari's AI connections (config services.amari): tried in order (services.amari.order: DeepInfra, then OpenAI, then
 * Groq) until one answers. A connection without a key is skipped. One that is rate limited (429) or out of credit (402)
 * rests for a while and the next answers; any other failure moves on to the next as well.
 *
 * The request is shaped for each connection: DeepInfra takes max_tokens, OpenAI's GPT-6 models take
 * max_completion_tokens and only their default sampling. A setting a connection refuses (an HTTP 400 that names it) is
 * sent again once without it, and left out for that connection for a day.
 *
 * 'groq' is the original connection (AMARI_AI_API_KEY, AMARI_AI_URL, AMARI_AI_MODEL). The prompt check of signed-out
 * questions always uses it: its prompt-guard model exists only on Groq.
 */
class AmariConnections
{
    /** Settings a connection may refuse; they are optional for an answer. */
    private const OPTIONAL = ['reasoning_effort', 'stream_options', 'top_p', 'temperature', 'stop'];

    /** @return array<int, array{name:string, key:string, url:string, model:string, public_model:string, max_tokens_param:string, sampling:bool}> */
    public static function usable(): array
    {
        $cfg = (array) config('services.amari');
        $out = [];
        foreach ((array) ($cfg['order'] ?? ['groq']) as $name) {
            $c = $name === 'groq'
                ? ['key' => $cfg['key'] ?? null, 'url' => $cfg['url'] ?? null, 'model' => $cfg['model'] ?? null, 'public_model' => $cfg['public_model'] ?? null, 'max_tokens_param' => 'max_completion_tokens', 'sampling' => true]
                : ($cfg['connections'][$name] ?? null);
            if (! is_array($c) || empty($c['key']) || empty($c['url']) || empty($c['model'])) continue;
            $out[] = [
                'name' => (string) $name,
                'key' => (string) $c['key'],
                'url' => (string) $c['url'],
                'model' => (string) $c['model'],
                'public_model' => (string) (($c['public_model'] ?? null) ?: $c['model']),
                'max_tokens_param' => (string) ($c['max_tokens_param'] ?? 'max_tokens'),
                'sampling' => (bool) ($c['sampling'] ?? true),
            ];
        }

        return $out;
    }

    public static function ready(): bool
    {
        return self::usable() !== [];
    }

    /** Seconds until one connection is free again when every one is resting; 0 when one can answer now. */
    public static function wait(bool $public): int
    {
        $waits = array_map(fn ($c) => self::resting($c, $public), self::usable());

        return $waits && min($waits) > 0 ? min($waits) : 0;
    }

    /** The label usage is recorded under: the model, with the connection's name in front unless it is the original one. */
    public static function label(array $connection, bool $public): string
    {
        $model = $public ? $connection['public_model'] : $connection['model'];

        return $connection['name'] === 'groq' ? $model : $connection['name'].':'.$model;
    }

    /**
     * Sends `$body` (an OpenAI-style chat request) through the first connection that answers.
     *
     * @return array{response: ?Response, connection: ?array, wait: ?int}
     *   response null: none answered; wait = seconds when every connection is resting (rate limits), null after errors
     */
    public static function send(array $body, bool $public, int $timeout, bool $stream = false): array
    {
        foreach (self::usable() as $c) {
            if (self::resting($c, $public) > 0) continue;
            $payload = self::shape($body, $c, $public);
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $response = Http::withToken($c['key'])->acceptJson()->withHeaders(['X-Title' => 'Amari'])
                        ->withOptions(['stream' => $stream])->timeout($timeout)->post($c['url'], $payload);
                } catch (ConnectionException) {
                    logger()->warning('amari: connection unreachable', ['connection' => $c['name']]);
                    continue 2;
                }
                if ($response->successful()) {
                    return ['response' => $response, 'connection' => $c, 'wait' => null];
                }
                $status = $response->status();
                // A setting this connection does not take: once more without it (remembered for a day)
                $refused = $status === 400 && $attempt === 0 ? self::refusedSettings((string) $response->body(), $payload) : [];
                if ($refused) {
                    Cache::put(self::refusedKey($c), array_values(array_unique([...Cache::get(self::refusedKey($c), []), ...$refused])), 86400);
                    $payload = self::shape($body, $c, $public);
                    continue;
                }
                if ($status === 429 || $status === 402) {
                    // Rate limited, or (402) the prepaid balance is empty: this connection rests, the next one answers
                    $seconds = $status === 402 ? (int) config('ai_review.payment_cooldown_seconds', 900) : self::retrySeconds($response->header('Retry-After'));
                    Cache::put(self::cooldownKey($c, $public), now()->addSeconds($seconds)->timestamp, $seconds);
                }
                logger()->error('amari: upstream error', ['connection' => $c['name'], 'status' => $status, 'model' => $payload['model'] ?? null]); // never the prompt or key
                continue 2;
            }
        }

        // Nothing answered: when every connection is resting the caller says when to try again
        $wait = self::wait($public);

        return ['response' => null, 'connection' => null, 'wait' => $wait > 0 ? $wait : null];
    }

    /** The body for this connection: its model, its name for the answer limit, its sampling, without what it refused. */
    private static function shape(array $body, array $c, bool $public): array
    {
        $body['model'] = $public ? $c['public_model'] : $c['model'];
        $limit = $body['max_completion_tokens'] ?? $body['max_tokens'] ?? null;
        unset($body['max_completion_tokens'], $body['max_tokens']);
        $refused = (array) Cache::get(self::refusedKey($c), []);
        $param = $c['max_tokens_param'];
        if (in_array('max_tokens', $refused, true)) {
            $param = $param === 'max_tokens' ? 'max_completion_tokens' : 'max_tokens';
        }
        if ($limit !== null) $body[$param] = $limit;
        if (! $c['sampling']) unset($body['temperature'], $body['top_p']);
        foreach ($refused as $field) {
            if (in_array($field, self::OPTIONAL, true)) unset($body[$field]);
        }

        return $body;
    }

    /** @return string[] optional settings a 400 names ('max_tokens' = the answer limit's name is not taken) */
    private static function refusedSettings(string $body, array $payload): array
    {
        $lower = strtolower($body);
        $found = array_values(array_filter(self::OPTIONAL, fn ($field) => array_key_exists($field, $payload) && str_contains($lower, $field)));
        $limit = isset($payload['max_completion_tokens']) ? 'max_completion_tokens' : 'max_tokens';
        if (str_contains($lower, $limit) && preg_match('/unsupported|not supported|does not support|unknown|unrecognized|not permitted|extra (fields|inputs)|not allowed|instead/', $lower)) {
            $found[] = 'max_tokens';
        }

        return $found;
    }

    private static function resting(array $c, bool $public): int
    {
        return max(0, (int) Cache::get(self::cooldownKey($c, $public), 0) - now()->timestamp);
    }

    private static function cooldownKey(array $c, bool $public): string
    {
        // The original connection keeps its original key (amari:cooldown:{model})
        $model = $public ? $c['public_model'] : $c['model'];

        return 'amari:cooldown:'.($c['name'] === 'groq' ? '' : $c['name'].':').$model;
    }

    private static function refusedKey(array $c): string
    {
        return 'amari:refused:'.$c['name'].':'.$c['model'];
    }

    public static function retrySeconds(?string $value): int
    {
        if ($value !== null && is_numeric($value) && $value > 0) {
            return (int) ceil($value);
        }
        $date = $value ? strtotime($value) : false;

        return $date && $date > time() ? $date - time() : 60;
    }
}
