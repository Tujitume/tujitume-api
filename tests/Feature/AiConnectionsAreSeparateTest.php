<?php

use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

it('gives application review DeepInfra as the main provider, with OpenAI then Groq as backups, chosen in the config file', function () {
    $review = file_get_contents(config_path('ai_review.php'));

    // The provider is set in code ($provider = '...'); AI_REVIEW_PROVIDER in .env only overrides it on a server
    expect($review)->toContain("\$provider = 'deepinfra';")
        ->toContain("\$fallbacks = 'openai,groq';")
        ->toContain("'default_provider' => env('AI_REVIEW_PROVIDER') ?: \$provider")
        ->toContain("'api_key' => env('DEEPINFRA_API_KEY')")
        ->toContain("'api_key' => env('OPENAI_API_KEY')")
        ->toContain("'api_key' => env('AMARI_AI_API_KEY')")
        ->toContain("'api_key' => env('GROQ_API_KEY')");
    // As the app reads it when .env chooses nothing: the same open model on DeepInfra and Groq, gpt-6-luna on OpenAI
    expect(config('ai_review.default_provider'))->toBe('deepinfra')
        ->and(config('ai_review.fallbacks'))->toBe(['openai', 'groq'])
        ->and(config('ai_review.providers.deepinfra.model'))->toBe('openai/gpt-oss-120b')
        ->and(config('ai_review.providers.deepinfra.base_url'))->toBe('https://api.deepinfra.com/v1/openai')
        ->and(config('ai_review.providers.groq.model'))->toBe('openai/gpt-oss-120b')
        ->and(config('ai_review.providers.openai.model'))->toBe('gpt-6-luna')
        ->and(config('ai_review.providers.openai.max_tokens_param'))->toBe('max_completion_tokens');
});

it('reads AI_REVIEW_FALLBACKS: empty = OpenAI then Groq, a list = that list, none = no backup', function () {
    // Set where env() reads it first ($_SERVER, as in a parallel run's worker) as well as in $_ENV, and restore both
    $read = function (string $value) {
        $before = [$_ENV['AI_REVIEW_FALLBACKS'] ?? null, $_SERVER['AI_REVIEW_FALLBACKS'] ?? null];
        $_ENV['AI_REVIEW_FALLBACKS'] = $_SERVER['AI_REVIEW_FALLBACKS'] = $value;
        try {
            return (require config_path('ai_review.php'))['fallbacks'];
        } finally {
            if ($before[0] === null) unset($_ENV['AI_REVIEW_FALLBACKS']); else $_ENV['AI_REVIEW_FALLBACKS'] = $before[0];
            if ($before[1] === null) unset($_SERVER['AI_REVIEW_FALLBACKS']); else $_SERVER['AI_REVIEW_FALLBACKS'] = $before[1];
        }
    };

    expect($read(''))->toBe(['openai', 'groq'])
        ->and($read('groq'))->toBe(['groq'])
        ->and($read('none'))->toBe([])
        ->and($read(' NONE '))->toBe([]);
});

it('prices every provider of the chain, OpenAI\'s dated model names included', function () {
    $pricing = app(\App\Service\AiReview\AiPricingService::class);
    $million = ['input_tokens' => 1000000, 'output_tokens' => 1000000];

    expect((float) $pricing->calculate('deepinfra', 'openai/gpt-oss-120b', $million)['total_cost'])->toEqualWithDelta(0.207, 0.0000001)
        ->and((float) $pricing->calculate('openai', 'gpt-6-luna-2026-11-20', $million)['total_cost'])->toEqualWithDelta(0.60, 0.0000001)
        ->and((float) $pricing->calculate('groq', 'openai/gpt-oss-120b', $million)['total_cost'])->toEqualWithDelta(1.04, 0.0000001);
});

it("keeps Amari's own Groq connection on AMARI_AI_*, and has it try DeepInfra and OpenAI first", function () {
    $services = file_get_contents(config_path('services.php'));
    $amariBlock = substr($services, strpos($services, "'amari' => ["), strpos($services, "'recaptcha' => [") - strpos($services, "'amari' => ["));

    expect($amariBlock)->toContain('AMARI_AI_API_KEY')->toContain('DEEPINFRA_API_KEY')->toContain('OPENAI_API_KEY')
        ->not->toContain('GROQ_')->not->toContain('AI_REVIEW_');
    expect(config('services.amari.order'))->toBe(['deepinfra', 'openai', 'groq']);
});

it('amari:ping uses only Amari\'s own key and url, never the review AI\'s', function () {
    config(['services.amari.key' => 'amari-key', 'services.amari.url' => 'https://amari.test/chat', 'ai_review.providers.groq.api_key' => 'review-key']);
    Http::fake(['amari.test/*' => Http::response(['model' => 'm', 'choices' => [['message' => ['content' => 'OK']]]])]);

    $this->artisan('amari:ping')->expectsOutputToContain('answered')->assertSuccessful();
    Http::assertSent(fn ($r) => $r->url() === 'https://amari.test/chat' && $r->hasHeader('Authorization', 'Bearer amari-key'));
});

it('amari:ping says plainly when Amari has no key', function () {
    config(['services.amari.key' => null, 'ai_review.providers.groq.api_key' => 'review-key']); // the review key must not stand in for it
    Http::fake();
    $this->artisan('amari:ping')->expectsOutputToContain('AMARI_AI_API_KEY is empty')->assertFailed();
    Http::assertNothingSent();
});

it('amari:ping checks each connection in order and passes while one answers', function () {
    config(['services.amari.key' => 'groq-key', 'services.amari.url' => 'https://groq.test/chat',
        'services.amari.connections.deepinfra' => ['key' => 'di-key', 'url' => 'https://deepinfra.test/chat', 'model' => 'openai/gpt-oss-120b', 'max_tokens_param' => 'max_tokens']]);
    Http::fake(['deepinfra.test/*' => Http::response(['detail' => 'You need positive balance'], 402), 'groq.test/*' => Http::response(['model' => 'm', 'choices' => [['message' => ['content' => 'OK']]]])]);

    $this->artisan('amari:ping')->expectsOutputToContain('no balance left')->expectsOutputToContain('groq: Amari')->assertSuccessful();
    Http::assertSent(fn ($r) => $r->url() === 'https://deepinfra.test/chat' && $r['max_tokens'] === 200 && $r->hasHeader('Authorization', 'Bearer di-key'));
});
