<?php

namespace App\Http\Controllers\Misc;

use App\Http\Controllers\Controller;
use App\Service\AI\AmariAccountContext;
use App\Service\AI\AmariConnections;
use App\Service\AI\AmariUsage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Amari's gateway. The browser sends the conversation here; this server holds the AI keys, picks the model and
 * settings (client overrides are ignored), adds the signed-in user's account block, and streams the answer back.
 * The answer comes from the first AI connection that can give it: DeepInfra, then OpenAI, then Groq (AmariConnections).
 */
class AmariController extends Controller
{
    private const GUARD_THRESHOLD = 0.5;

    // Setup check for the site: says only whether a key is configured, never the key.
    public function status(): JsonResponse
    {
        return response()->json(['ready' => AmariConnections::ready()]);
    }

    public function chat(Request $request)
    {
        $messages = $request->input('messages');
        if (! is_array($messages) || ! $messages) {
            return $this->error('messages required', 400);
        }
        if (strlen(json_encode($messages)) > 200_000) {
            return $this->error('Conversation is too long.', 413);
        }
        if (! AmariConnections::ready()) {
            return $this->error('Amari is not connected to an AI model yet.', 503);
        }

        $profile = in_array($request->input('profile'), ['public', 'debug'], true) ? $request->input('profile') : 'portal';
        $public = $profile === 'public';

        // Usage (Admin › Amari usage): the signed-in account even on the landing page, otherwise the visitor's key
        $asker = auth('sanctum')->user();
        $guestKey = $asker ? null : AmariUsage::guestKey($request);
        $feature = AmariUsage::feature($request->input('feature'));
        $started = microtime(true);
        $track = fn (string $status, array $row = []) => AmariUsage::record($asker, $guestKey, $row + [
            'status' => $status, 'profile' => $profile, 'feature' => $feature,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        if ($refusal = AmariUsage::refusal($asker, $guestKey)) {
            $track($refusal['status']);

            return $this->refused($refusal);
        }

        // The browser cannot supply an ACCOUNT block of its own: the only one is the server's, placed straight
        // after the leading system messages.
        $sent = array_values(array_filter($messages, fn ($m) => ! (
            ($m['role'] ?? null) === 'system' && is_string($m['content'] ?? null) && str_starts_with($m['content'], 'ACCOUNT ')
        )));
        $user = $public ? null : $asker;
        $account = $user ? AmariAccountContext::messageFor($user) : null;
        if ($account) {
            $at = collect($sent)->search(fn ($m) => ($m['role'] ?? null) !== 'system');
            $at = $at === false ? count($sent) : $at;
            array_splice($sent, $at, 0, [['role' => 'system', 'content' => $account]]);
        }

        // Every connection is resting (rate limits, or no balance left): say when to ask again
        if ($wait = AmariConnections::wait($public)) {
            return $this->rateLimited($wait);
        }

        if ($public) {
            $question = collect($messages)->last(fn ($m) => ($m['role'] ?? null) === 'user')['content'] ?? null;
            if (! is_string($question) || trim($question) === '') {
                return $this->error('A question is required.', 400);
            }
            if (strlen($question) > 4096) {
                return $this->error('Please shorten your question before sending it.', 400);
            }
            if ($blocked = $this->guard($question)) {
                if ($blocked->getStatusCode() === 403) {
                    $track('blocked', ['model' => config('services.amari.guard_model')]);
                }

                return $blocked;
            }
        }

        $stream = $request->input('stream') !== false;
        // Shaped for each connection by AmariConnections (its model, the name of the answer limit, its sampling)
        $body = [
            'messages' => $sent,
            'stream' => $stream,
            'temperature' => 1,
            'max_completion_tokens' => $public ? 1024 : 2048,
            'top_p' => 1,
            'reasoning_effort' => $public ? 'low' : 'medium',
        ];
        if ($stream) {
            $body['stream_options'] = ['include_usage' => true]; // the last chunk carries the token counts
        }
        $promptTokens = fn () => AmariUsage::estimateTokens(AmariUsage::messagesText($sent));

        $result = AmariConnections::send($body, $public, 90, $stream);
        if (! $result['response']) {
            // Every connection rate limited: the caller waits; any other failure is an error
            if ($result['wait']) {
                return $this->rateLimited($result['wait']);
            }
            $first = AmariConnections::usable()[0] ?? null;
            $track('error', ['model' => $first ? AmariConnections::label($first, $public) : null]);

            return $this->error('upstream unavailable', 502);
        }
        $upstream = $result['response'];
        $model = AmariConnections::label($result['connection'], $public);
        if (! $stream) {
            $usage = $this->usageOf($upstream->json());
            $track('answered', [
                'model' => $result['connection']['name'] === 'groq' ? ($upstream->json('model') ?? $model) : $model,
                'input_tokens' => $usage['in'] ?? $promptTokens(),
                'output_tokens' => $usage['out'] ?? AmariUsage::estimateTokens((string) $upstream->json('choices.0.message.content')),
                'tokens_estimated' => $usage === null,
            ]);

            return response($upstream->body(), 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
        }

        $source = $upstream->toPsrResponse()->getBody();

        return new StreamedResponse(function () use ($source, $track, $model, $promptTokens) {
            $buffer = '';
            $usage = null;
            $answerChars = 0;
            $read = function (string $line) use (&$usage, &$answerChars) {
                if (! str_starts_with($line, 'data:')) {
                    return;
                }
                $chunk = json_decode(trim(substr($line, 5)), true);
                if (! is_array($chunk)) {
                    return;
                }
                $usage = $this->usageOf($chunk) ?? $usage;
                $delta = $chunk['choices'][0]['delta'] ?? [];
                $answerChars += strlen((string) ($delta['content'] ?? '')) + strlen((string) ($delta['reasoning'] ?? ''));
            };

            while (! $source->eof() && ! connection_aborted()) { // the client pressed Stop or left: stop paying for the answer
                $piece = $source->read(1024);
                echo $piece;
                @ob_flush();
                flush();
                $buffer .= $piece;
                while (($at = strpos($buffer, "\n")) !== false) {
                    $read(trim(substr($buffer, 0, $at)));
                    $buffer = substr($buffer, $at + 1);
                }
            }
            $read(trim($buffer));
            $stopped = ! $source->eof();
            $source->close();

            $track($stopped ? 'stopped' : 'answered', [
                'model' => $model,
                'input_tokens' => $usage['in'] ?? $promptTokens(),
                'output_tokens' => $usage['out'] ?? (int) ceil($answerChars / 4),
                'tokens_estimated' => $usage === null,
            ]);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no', // nginx: do not buffer the stream
        ]);
    }

    /** Token counts from a provider response or stream chunk (OpenAI-style `usage`, or Groq's `x_groq.usage`) */
    private function usageOf(?array $payload): ?array
    {
        $usage = $payload['usage'] ?? $payload['x_groq']['usage'] ?? null;
        if (! is_array($usage) || ! isset($usage['prompt_tokens'])) {
            return null;
        }

        return ['in' => (int) $usage['prompt_tokens'], 'out' => (int) ($usage['completion_tokens'] ?? 0)];
    }

    /** The answer when an admin's limit or pause stops a request (Admin › Amari usage) */
    private function refused(array $refusal): JsonResponse
    {
        if ($refusal['status'] === 'paused') {
            return response()->json(['error' => ['code' => 'amari_paused', 'message' => 'Amari is paused for this account. Please contact Tujitume support.']], 403);
        }
        $resets = AmariUsage::startOfToday()->addDay();

        return response()->json([
            'error' => ['code' => 'daily_limit', 'message' => "You've reached today's Amari limit. It resets at midnight (UTC)."],
            'limit' => $refusal['limit'],
            'resets_at' => $resets->toIso8601String(),
        ], 429);
    }

    // Prompt Guard check for signed-out visitors: long questions are scanned in overlapping windows. An additional
    // prompt check, not an authorization mechanism. Returns a response to send instead of answering, or null to go on.
    private function guard(string $question): ?JsonResponse
    {
        $guardModel = config('services.amari.guard_model');
        if ($wait = $this->cooldown($guardModel)) {
            return $this->rateLimited($wait);
        }
        $fingerprint = 'amari:guard:'.hash('sha256', $question);
        if (Cache::has($fingerprint)) {
            return null;
        }

        foreach ($this->guardSegments($question) as $segment) {
            try {
                $response = $this->guardUpstream()->timeout(20)->post(config('services.amari.url'), [
                    'model' => $guardModel,
                    'messages' => [['role' => 'user', 'content' => $segment]],
                    'temperature' => 1, 'max_completion_tokens' => 1, 'top_p' => 1, 'stream' => false,
                ]);
            } catch (ConnectionException) {
                return $this->error('The prompt check is unavailable. Please try again.', 503);
            }
            if ($response->status() === 429) {
                $seconds = $this->retrySeconds($response->header('Retry-After'));
                Cache::put($this->cooldownKey($guardModel), now()->addSeconds($seconds)->timestamp, $seconds);

                return $this->rateLimited($seconds);
            }
            $score = $response->json('choices.0.message.content');
            if (! $response->successful() || ! is_numeric($score) || $score < 0 || $score > 1) {
                return $this->error('The prompt check is unavailable. Please try again.', 503);
            }
            if ((float) $score >= self::GUARD_THRESHOLD) {
                return response()->json(['error' => ['code' => 'prompt_blocked', 'message' => 'Please rephrase your question about Tujitume.']], 403);
            }
        }

        Cache::put($fingerprint, 1, 300);

        return null;
    }

    // Windows of at most 384 bytes (the guard reads 512 tokens) that overlap by 32 characters, so an instruction
    // split at a boundary is still inspected together.
    private function guardSegments(string $text): array
    {
        $segments = [];
        $chars = [];
        $bytes = 0;
        foreach (mb_str_split($text) as $char) {
            $size = strlen($char);
            if ($bytes + $size > 384) {
                $segments[] = implode('', $chars);
                $chars = array_slice($chars, -32);
                $bytes = strlen(implode('', $chars));
            }
            $chars[] = $char;
            $bytes += $size;
        }
        if ($chars) {
            $segments[] = implode('', $chars);
        }

        return $segments;
    }

    /** The prompt check runs on the original (Groq) connection: its prompt-guard model exists only there. */
    private function guardUpstream()
    {
        return Http::withToken((string) config('services.amari.key'))->acceptJson()->withHeaders(['X-Title' => 'Amari']);
    }

    private function cooldownKey(string $model): string
    {
        return 'amari:cooldown:'.$model;
    }

    private function cooldown(string $model): int
    {
        $until = (int) Cache::get($this->cooldownKey($model), 0);

        return max(0, $until - now()->timestamp);
    }

    private function retrySeconds(?string $value): int
    {
        return AmariConnections::retrySeconds($value);
    }

    private function rateLimited(int $seconds): JsonResponse
    {
        return response()->json(
            ['error' => ['message' => 'Too many requests. Please wait before asking again.'], 'retry_after_seconds' => $seconds],
            429,
            ['Retry-After' => (string) $seconds],
        );
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['message' => $message]], $status);
    }
}
