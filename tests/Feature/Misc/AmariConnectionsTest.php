<?php

use App\Models\Amari\AmariUsageLog;
use App\Models\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class, RefreshDatabase::class);

/**
 * Amari answers from the first AI connection that can: DeepInfra, then OpenAI, then the original Groq connection
 * (which also runs the prompt check of signed-out questions). See App\Service\AI\AmariConnections.
 */
beforeEach(function () {
    config([
        'services.amari.key' => 'groq-key', 'services.amari.url' => 'https://groq.test/chat', 'services.amari.model' => 'groq-model',
        'services.amari.public_model' => 'groq-model', 'services.amari.guard_model' => 'guard-model',
        'services.amari.order' => ['deepinfra', 'openai', 'groq'],
        'services.amari.connections.deepinfra' => ['key' => 'di-key', 'url' => 'https://deepinfra.test/chat', 'model' => 'openai/gpt-oss-120b', 'max_tokens_param' => 'max_tokens'],
        'services.amari.connections.openai' => ['key' => 'oa-key', 'url' => 'https://openai.test/chat', 'model' => 'gpt-6-luna', 'max_tokens_param' => 'max_completion_tokens', 'sampling' => false],
    ]);
});

function amariConnectionAsk(array $extra = [], array $headers = [])
{
    return test()->withHeaders($headers)->postJson('/api/v1/amari/chat', $extra + [
        'stream' => false,
        'messages' => [['role' => 'system', 'content' => 'rules'], ['role' => 'user', 'content' => 'How do I create a program?']],
    ]);
}

function amariConnectionAnswer(string $model): array
{
    return ['model' => $model, 'choices' => [['message' => ['content' => 'Open Programs › Create.']]], 'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10]];
}

it('answers from DeepInfra first, with its own key, its model and max_tokens', function () {
    Http::fake(['deepinfra.test/*' => Http::response(amariConnectionAnswer('openai/gpt-oss-120b'))]);
    $this->actingAs(User::factory()->create(['user_type_id' => 1]), 'sanctum');

    amariConnectionAsk()->assertOk()->assertJsonPath('choices.0.message.content', 'Open Programs › Create.');

    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r->url() === 'https://deepinfra.test/chat' && $r->hasHeader('Authorization', 'Bearer di-key')
        && $r['model'] === 'openai/gpt-oss-120b' && $r['max_tokens'] === 2048 && ! array_key_exists('max_completion_tokens', $r->data()));
    expect(AmariUsageLog::sole()->model)->toBe('deepinfra:openai/gpt-oss-120b');
    $this->getJson('/api/v1/amari/chat')->assertOk()->assertJsonPath('ready', true);
});

it('moves to OpenAI when DeepInfra has no balance, sends it only what GPT-6 takes, and rests DeepInfra', function () {
    Http::fake([
        'deepinfra.test/*' => Http::response(['detail' => ['error' => 'You need positive balance to do inference']], 402),
        'openai.test/*' => Http::response(amariConnectionAnswer('gpt-6-luna-2026-11-20')),
    ]);
    $this->actingAs(User::factory()->create(['user_type_id' => 1]), 'sanctum');

    amariConnectionAsk()->assertOk();
    amariConnectionAsk()->assertOk();

    // DeepInfra was asked once; the second question went straight to OpenAI
    expect(Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), 'deepinfra.test'))->count())->toBe(1)
        ->and(AmariUsageLog::pluck('model')->unique()->values()->all())->toBe(['openai:gpt-6-luna']);
    Http::assertSent(fn ($r) => $r->url() === 'https://openai.test/chat' && $r->hasHeader('Authorization', 'Bearer oa-key') && $r['model'] === 'gpt-6-luna'
        && $r['max_completion_tokens'] === 2048 && ! array_key_exists('temperature', $r->data()) && ! array_key_exists('top_p', $r->data()));
});

it('uses the original Groq connection last', function () {
    Http::fake([
        'deepinfra.test/*' => Http::response(['error' => 'busy'], 429, ['Retry-After' => '30']),
        'openai.test/*' => Http::response(['error' => 'down'], 500),
        'groq.test/*' => Http::response(amariConnectionAnswer('groq-model')),
    ]);
    $this->actingAs(User::factory()->create(['user_type_id' => 1]), 'sanctum');

    amariConnectionAsk()->assertOk();

    Http::assertSentCount(3);
    expect(AmariUsageLog::sole()->model)->toBe('groq-model');
});

it('says when to ask again only when every connection is rate limited, and sends nothing meanwhile', function () {
    Http::fake(['*' => Http::response(['error' => 'slow down'], 429, ['Retry-After' => '40'])]);
    $this->actingAs(User::factory()->create(['user_type_id' => 1]), 'sanctum');

    amariConnectionAsk()->assertStatus(429)->assertHeader('Retry-After');
    Http::assertSentCount(3);
    amariConnectionAsk()->assertStatus(429);
    Http::assertSentCount(3);
});

it('answers 502 when every connection fails, and records the error', function () {
    Http::fake(['*' => Http::response(['error' => 'down'], 500)]);
    $this->actingAs(User::factory()->create(['user_type_id' => 1]), 'sanctum');

    amariConnectionAsk()->assertStatus(502);
    expect(AmariUsageLog::sole()->status)->toBe('error');
});

it('asks again without a setting a connection refuses, and leaves it out next time', function () {
    Http::fake([
        'deepinfra.test/*' => Http::sequence()
            ->push(['error' => ['message' => 'reasoning_effort: extra fields not permitted']], 400)
            ->push(amariConnectionAnswer('openai/gpt-oss-120b'))
            ->push(amariConnectionAnswer('openai/gpt-oss-120b')),
    ]);
    $this->actingAs(User::factory()->create(['user_type_id' => 1]), 'sanctum');

    amariConnectionAsk()->assertOk();
    amariConnectionAsk()->assertOk();

    $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
    expect($sent)->toHaveCount(3)
        ->and($sent[0])->toHaveKey('reasoning_effort')
        ->and($sent[1])->not->toHaveKey('reasoning_effort')
        ->and($sent[2])->not->toHaveKey('reasoning_effort');
});

it('keeps the prompt check of signed-out questions on the Groq connection', function () {
    Http::fake(function ($request) {
        if (($request['model'] ?? null) === 'guard-model') {
            return Http::response(['choices' => [['message' => ['content' => '0.01']]]]);
        }

        return Http::response(amariConnectionAnswer('openai/gpt-oss-120b'));
    });

    amariConnectionAsk(['profile' => 'public'], ['X-Amari-Guest' => 'guest-chain-0001'])->assertOk();

    Http::assertSent(fn ($r) => $r['model'] === 'guard-model' && $r->url() === 'https://groq.test/chat' && $r->hasHeader('Authorization', 'Bearer groq-key'));
    Http::assertSent(fn ($r) => ($r['model'] ?? null) === 'openai/gpt-oss-120b' && $r->url() === 'https://deepinfra.test/chat');
});
