<?php

namespace Tests\Flow\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * What "sandbox mode" means: safety guards, config overrides and fakes for every outside service.
 * Nothing here changes product behaviour; it only swaps the outside world for deterministic stand-ins.
 */
final class Sandbox
{
    /** Set by the runner/Pest so the stray-HTTP policy can be strict there. */
    public static ?string $strayPolicy = null;

    /** Outgoing HTTP calls the sandbox refused (url, method, at). */
    public static array $strays = [];

    public static function guard(Application $app): void
    {
        $env = (string) $app->environment();
        if ($env === 'production' || $app->environment('production', 'prod')) {
            throw new RuntimeException('FlowTest sandbox refused to start: APP_ENV=production. The flow harness never runs in production.');
        }
        if (! in_array($env, (array) config('flow_test.allowed_envs', []), true)) {
            throw new RuntimeException("FlowTest sandbox refused to start: APP_ENV={$env} is not in flow_test.allowed_envs.");
        }
        $db = self::databaseName();
        if (! self::databaseAllowed($db)) {
            throw new RuntimeException("FlowTest sandbox refused to start: database '{$db}' is not in flow_test.allowed_databases (FLOW_TEST_DATABASES). Use a dedicated database such as tujitume_flow or database/flow.sqlite.");
        }
    }

    public static function databaseName(): string
    {
        $conn = (string) config('database.default');

        return (string) config("database.connections.{$conn}.database");
    }

    public static function databaseAllowed(string $db): bool
    {
        $allowed = (array) config('flow_test.allowed_databases', []);

        return in_array($db, $allowed, true) || in_array(basename(str_replace('\\', '/', $db)), $allowed, true);
    }

    public static function stubBaseUrl(): string
    {
        // Trailing slash on purpose: LiprAuthService::transactions() appends "partners/..." without one (see FINDINGS)
        return 'http://'.config('flow_test.lipr_stub.host').':'.config('flow_test.lipr_stub.port').'/';
    }

    public static function applyConfig(): void
    {
        $fakes = (array) config('flow_test.fakes', []);
        $state = (string) config('flow_test.paths.state');

        // A relative SQLite path (database/flow.sqlite) means the project folder, also under `artisan serve` (cwd public/)
        $conn = (string) config('database.default');
        $db = (string) config("database.connections.{$conn}.database");
        if (config("database.connections.{$conn}.driver") === 'sqlite' && $db !== ':memory:' && ! preg_match('~^([A-Za-z]:)?[/\\\\]~', $db)) {
            config(["database.connections.{$conn}.database" => base_path($db)]);
        }

        $overrides = [
            // 'flow' = sync driver under its own name: jobs run inside the request, and code that checks
            // queue.default === 'sync' takes the queue-worker path (no background ai-reviews:work process; see DECISIONS)
            'queue.connections.flow' => ['driver' => 'sync'],
            'queue.default' => config('flow_test.queue', 'flow'),
            // Rate limits live in their own store, which the runner clears between steps (the rate-limit NEG steps keep it)
            // FLOW_TEST_RATE_LIMITS=false (browser tests): an array store, so every request starts with no hits
            'cache.stores.flow_limiter' => config('flow_test.rate_limits', true)
                ? ['driver' => 'file', 'path' => $state.'/limiter']
                : ['driver' => 'array'],
            'cache.limiter' => 'flow_limiter',
            // The app cache lives in the sandbox state folder too: snapshots save it (AI "reports ready" batching keeps
            // its counters there) and a reset never touches the developer's own storage/framework/cache
            'cache.stores.flow_cache' => ['driver' => 'file', 'path' => $state.'/cache'],
            'cache.default' => 'flow_cache',
            // Sessions in the database: the file driver compares the file's real mtime with the (moved) flow clock, so
            // every session looked expired. Cookies for this host only, over plain http (the sandbox is local).
            'session.driver' => 'database',
            'session.domain' => null,
            'session.secure' => false,
            'session.same_site' => 'lax',
            'logging.channels.flow' => ['driver' => 'single', 'path' => storage_path('logs/flow.log'), 'level' => 'debug'],
            'logging.channels.flow_mail' => ['driver' => 'single', 'path' => storage_path('logs/flow-mail.log'), 'level' => 'debug'],
        ];

        if ($fakes['mail'] ?? true) {
            $overrides['mail.mailers.flow'] = ['transport' => 'log', 'channel' => 'flow_mail'];
            $overrides['mail.default'] = 'flow';
            // The team inboxes are real addresses in config/mail.php: in the sandbox they are test inboxes
            $overrides['mail.tujitume.contact_email'] = 'team@flow.test';
            $overrides['mail.tujitume.admin_email'] = 'platform@flow.test';
            $overrides['mail.from.address'] = 'no-reply@flow.test';
        }
        if ($fakes['broadcast'] ?? true) {
            $overrides['broadcasting.default'] = 'null';
        }
        if ($fakes['storage'] ?? true) {
            $overrides['filesystems.disks.s3'] = [
                'driver' => 'local',
                'root' => (string) config('flow_test.paths.files'),
                'url' => rtrim((string) config('app.url'), '/').'/api/__flow/files',
                'visibility' => 'public',
                'throw' => true,
            ];
        }
        if ($fakes['captcha'] ?? true) {
            $overrides['commercial.intake.captcha.provider'] = 'none';
            $overrides['commercial.intake.captcha.secret'] = null;
        }
        if ($fakes['lipr'] ?? true) {
            $overrides['services.lipr.base_path'] = self::stubBaseUrl();
            $overrides['services.lipr.api_key'] = 'flow-stub-key';
            $overrides['services.lipr.api_secret'] = 'flow-stub-secret';
            $overrides['services.lipr.subscription_key'] = 'flow-stub-subscription';
            $overrides['services.lipr.verify_callbacks'] = true;
        }
        $overrides['services.sightengine.enabled'] = false;

        // The frontend under test (npm run dev, Playwright) runs on its own local port: let the browser call the sandbox
        $overrides['cors.allowed_origins'] = array_values(array_unique(array_merge(
            (array) config('cors.allowed_origins', []),
            (array) config('flow_test.frontend_origins', []),
        )));

        if ($fakes['ai'] ?? true) {
            $overrides['ai_review.enabled'] = true;
            $overrides['ai_review.external_calls_disabled'] = false;
            $overrides['ai_review.fallbacks'] = [];
            $overrides['ai_review.vision_fallback'] = false;
            foreach (array_keys((array) config('ai_review.providers', [])) as $name) {
                $overrides["ai_review.providers.{$name}.api_key"] = 'flow-fake-key';
                $overrides["ai_review.providers.{$name}.allow_applicant_data"] = true;
                $overrides["ai_review.providers.{$name}.trains_on_data"] = false;
                $overrides["ai_review.providers.{$name}.context_tokens"] = 200000;
                $overrides["ai_review.providers.{$name}.limits"] = ['rpm' => 100000, 'tpm' => 100000000, 'rpd' => 1000000, 'reset_tz' => 'UTC'];
            }
        }

        config($overrides);

        if (! is_dir($state)) {
            @mkdir($state, 0775, true);
        }

        // Values a flow step set at run time (storage/flow/config.json) apply to every process of the sandbox
        SandboxConfig::apply();

        // Disks or mailers resolved before these overrides must not keep the real configuration
        if (app()->resolved('filesystem')) {
            app('filesystem')->forgetDisk('s3');
        }
        if (app()->resolved('mail.manager')) {
            app('mail.manager')->forgetMailers();
        }
    }

    public static function bindFakes(Application $app): void
    {
        $fakes = (array) config('flow_test.fakes', []);

        if ($fakes['fx'] ?? true) {
            // Same fixed rate as tests/TestCase: 130 KES per USD, no rates API
            $app->instance(\App\Service\Balance\CurrencyConverter::class, new class extends \App\Service\Balance\CurrencyConverter {
                public function UsdToKes() { return 130; }

                public function KesToUsd() { return 1 / 130; }
            });
        }

        if ($fakes['ai'] ?? true) {
            $app->singleton(FakeLlm::class, fn () => new FakeLlm());
            foreach (array_keys((array) config('ai_review.providers', [])) as $name) {
                $app->bind("ai_review.client.{$name}", fn ($app) => $app->make(FakeLlm::class)->as($name));
            }
        }
    }

    public static function bootFakes(Application $app): void
    {
        $fakes = (array) config('flow_test.fakes', []);

        FlowClock::applyFromState();

        // Outgoing HTTP (Laravel client): the LIPR stub passes through, anything else is refused and recorded.
        $stubHost = (string) config('flow_test.lipr_stub.host').':'.config('flow_test.lipr_stub.port');
        Http::fake(function (HttpRequest $request) use ($stubHost) {
            $url = $request->url();
            if (str_contains($url, $stubHost)) {
                return null; // real request to the local stub
            }
            $host = (string) parse_url($url, PHP_URL_HOST);
            if ($host === 'api.frankfurter.dev') {
                // Exchange rates (commercial Fx): the same fixed 130 KES per USD as the CurrencyConverter fake
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $base = strtoupper($q['base'] ?? 'USD');
                $date = now()->toDateString();

                return Http::response($base === 'KES'
                    ? [['date' => $date, 'base' => 'KES', 'quote' => 'USD', 'rate' => round(1 / 130, 8)]]
                    : [['date' => $date, 'base' => 'USD', 'quote' => 'KES', 'rate' => 130.0], ['date' => $date, 'base' => 'USD', 'quote' => 'EUR', 'rate' => 0.92]]);
            }
            self::$strays[] = ['method' => $request->method(), 'url' => $url, 'at' => now()->toIso8601String()];
            @file_put_contents(config('flow_test.paths.state').'/stray-http.jsonl', json_encode(end(self::$strays))."\n", FILE_APPEND);
            if (str_ends_with($host, '.test') || str_ends_with($host, '.example') || in_array($host, ['example.com', 'example.org'], true)) {
                return Http::response('<html><body>flow sandbox</body></html>', 200, ['Content-Type' => 'text/html']);
            }
            if ((self::$strayPolicy ?? config('flow_test.stray_http', 'log')) === 'throw') {
                throw new RuntimeException("FlowTest sandbox blocked an outgoing HTTP call: {$request->method()} {$url}");
            }

            return Http::response(['message' => 'Blocked by the flow test sandbox (no outside calls).'], 503);
        });

        // Stripe is not part of the program flow, but some controllers need a client to be built (route:list, the
        // checkout routes). AppServiceProvider throws without a key outside unit tests: a test key and an API base on
        // a closed local port, so nothing can reach Stripe from the sandbox.
        $app->booted(function () use ($app) {
            $app->singleton(\Stripe\StripeClient::class, fn () => new \Stripe\StripeClient([
                'api_key' => 'sk_test_flow_sandbox', 'api_base' => 'http://127.0.0.1:9', 'connect_base' => 'http://127.0.0.1:9', 'files_base' => 'http://127.0.0.1:9',
            ]));
        });

        if ($fakes['storage'] ?? true) {
            // Signed, expiring links like S3 pre-signed URLs, served by the sandbox route /api/__flow/files/{path}.
            // After every provider booted: AppServiceProvider::localTemporaryUrls() would otherwise replace them with plain links.
            $app->booted(function () {
                Storage::disk('s3')->buildTemporaryUrlsUsing(
                    fn (string $path, $expiration) => URL::temporarySignedRoute('flow.files', $expiration, ['path' => $path])
                );
            });
        }

        if ($fakes['mail'] ?? true) {
            Event::listen(MessageSending::class, [MailRecorder::class, 'sending']);
            Event::listen(MessageSent::class, [MailRecorder::class, 'sent']);
        }
    }
}
