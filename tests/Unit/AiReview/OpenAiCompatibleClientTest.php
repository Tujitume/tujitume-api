<?php

use App\Service\AiReview\LlmException;
use App\Service\AiReview\LlmRequest;
use App\Service\AiReview\OpenAiCompatibleClient;
use Illuminate\Support\Facades\Http;

function client(array $cfg = []): OpenAiCompatibleClient
{
    return new OpenAiCompatibleClient('test', $cfg + ['base_url' => 'https://llm.test/v1', 'api_key' => 'k', 'model' => 'm1', 'max_output_tokens' => 500, 'supports_json_mode' => true, 'supports_json_schema' => false]);
}
function ask() { return new LlmRequest([['role' => 'user', 'content' => 'hi']], ['type' => 'object'], 100); }

it('returns parsed JSON and token usage', function () {
    Http::fake(['llm.test/*' => Http::response(['model' => 'm1', 'choices' => [['message' => ['content' => '{"a":1}'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 4]])]);
    $r = client()->complete(ask());
    expect($r->json)->toBe(['a' => 1])->and($r->tokensIn)->toBe(10)->and($r->tokensOut)->toBe(4);
    Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer k') && $req['temperature'] === 0 && $req['response_format']['type'] === 'json_object');
});

it('strips code fences around JSON', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => "```json\n{\"a\":2}\n```"]]]])]);
    expect(client()->complete(ask())->json)->toBe(['a' => 2]);
});

it('finds the report after a sentence that holds a brace of its own', function () {
    expect(client()->parseJson('Plan: give {one score} each. {"summary":"s","scores":[{"criterion":"Impact","score":7}]}'))
        ->toBe(['summary' => 's', 'scores' => [['criterion' => 'Impact', 'score' => 7]]])
        ->and(client()->parseJson("{\n\n\n\n   "))->toBeNull();
});

it('asks for JSON in the prompt alone, with no reply format, for a provider set to neither (DeepInfra)', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"a":3}'], 'finish_reason' => 'stop']]])]);
    expect(client(['supports_json_mode' => false])->complete(ask())->json)->toBe(['a' => 3])
        ->and(config('ai_review.providers.deepinfra.supports_json_schema'))->toBeFalse()
        ->and(config('ai_review.providers.deepinfra.supports_json_mode'))->toBeFalse();
    Http::assertSent(fn ($req) => ! isset($req['response_format']) && str_contains(json_encode($req['messages']), 'Reply with a single JSON object only'));
});

it('classifies a 429 with Retry-After', function () {
    Http::fake(['*' => Http::response(['error' => 'slow down'], 429, ['Retry-After' => '17'])]);
    try { client()->complete(ask()); } catch (LlmException $e) {
        expect($e->kind)->toBe(LlmException::RATE_LIMITED)->and($e->retryAfter)->toBe(17)->and($e->retryable())->toBeTrue();
        return;
    }
    $this->fail('no exception');
});

it('classifies daily quota, auth, 5xx, model-not-found and bad request errors', function () {
    $cases = [
        [429, 'daily quota exceeded', LlmException::QUOTA_EXHAUSTED], [401, 'bad key', LlmException::AUTH_ERROR],
        [503, 'down', LlmException::SERVER_ERROR], [404, 'model not found', LlmException::MODEL_NOT_FOUND], [400, 'nope', LlmException::BAD_REQUEST],
    ];
    $seq = Http::sequence();
    foreach ($cases as [$status, $body]) $seq->push($body, $status);
    Http::fake(['*' => $seq]);
    foreach ($cases as [$status, $body, $kind]) {
        try { client()->complete(ask()); $this->fail('no exception'); } catch (LlmException $e) { expect($e->kind)->toBe($kind); }
    }
    expect((new LlmException(LlmException::AUTH_ERROR))->retryable())->toBeFalse();
});

it('uses json_schema when the provider supports it', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{}']]]])]);
    client(['supports_json_schema' => true])->complete(ask());
    Http::assertSent(fn ($req) => $req['response_format']['type'] === 'json_schema');
});

it('classifies an empty prepaid balance (HTTP 402) as payment required, which another provider can still answer', function () {
    Http::fake(['*' => Http::response(['detail' => ['error' => 'You need positive balance to do inference']], 402)]);
    try {
        client(['model' => 'pay-1'])->complete(ask());
        $this->fail('no exception');
    } catch (LlmException $e) {
        expect($e->kind)->toBe(LlmException::PAYMENT_REQUIRED)->and($e->retryable())->toBeTrue()->and($e->status)->toBe(402);
    }
});

it('sends max_completion_tokens and no temperature to models that take only those (OpenAI GPT-6)', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{}']]]])]);
    client(['model' => 'gpt-6-luna', 'max_tokens_param' => 'max_completion_tokens', 'temperature' => null])->complete(ask());
    Http::assertSent(fn ($req) => $req['max_completion_tokens'] === 100 && ! array_key_exists('max_tokens', $req->data()) && ! array_key_exists('temperature', $req->data()));
});

it('sends the request again with the other token limit name when the provider says so, and remembers it', function () {
    Http::fakeSequence('*')
        ->push(['error' => ['message' => "Unsupported parameter: 'max_tokens' is not supported with this model. Use 'max_completion_tokens' instead."]], 400)
        ->push(['choices' => [['message' => ['content' => '{"a":1}']]]])
        ->push(['choices' => [['message' => ['content' => '{"a":2}']]]]);
    $c = client(['model' => 'heal-limit']);

    expect($c->complete(ask())->json)->toBe(['a' => 1])->and($c->complete(ask())->json)->toBe(['a' => 2]);
    $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
    expect($sent)->toHaveCount(3)
        ->and($sent[0])->toHaveKey('max_tokens')
        ->and($sent[1])->toHaveKey('max_completion_tokens')->not->toHaveKey('max_tokens')
        ->and($sent[2])->toHaveKey('max_completion_tokens')->not->toHaveKey('max_tokens');
});

it('falls back from a refused JSON schema to JSON mode, and drops a refused reasoning effort', function () {
    Http::fakeSequence('*')
        ->push(['error' => ['message' => 'response_format json_schema is not supported for this model']], 400)
        ->push(['error' => ['message' => 'reasoning_effort: extra fields not permitted']], 400)
        ->push(['choices' => [['message' => ['content' => '{"ok":true}']]]]);

    $r = client(['model' => 'heal-format', 'supports_json_schema' => true, 'extra' => ['reasoning_effort' => 'low']])->complete(ask());

    expect($r->json)->toBe(['ok' => true]);
    $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
    expect($sent[0]['response_format']['type'])->toBe('json_schema')->and($sent[0]['reasoning_effort'])->toBe('low')
        ->and($sent[1]['response_format']['type'])->toBe('json_object')
        ->and(collect($sent[1]['messages'])->last()['content'])->toContain('single JSON object')
        ->and($sent[2])->not->toHaveKey('reasoning_effort');
});

it('does not resend a too-large token limit under the other name: that is a different error', function () {
    Http::fake(['*' => Http::response(['error' => ['message' => 'max_tokens must be at most 2048']], 400)]);
    try {
        client(['model' => 'too-big'])->complete(ask());
        $this->fail('no exception');
    } catch (LlmException $e) {
        expect($e->kind)->toBe(LlmException::BAD_REQUEST);
    }
    Http::assertSentCount(1);
});
