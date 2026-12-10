<?php

namespace App\Console\Commands;

use App\Service\AI\AmariConnections;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Checks Amari's OWN connections (config('services.amari')), in the order Amari tries them: DeepInfra, OpenAI, then the
 * original Groq connection (AMARI_AI_API_KEY, AMARI_AI_URL, AMARI_AI_MODEL), which also runs the prompt check.
 * The application-review AI (config('ai_review')) is separate; see ai-review:ping for that.
 */
class AmariPing extends Command
{
    protected $signature = 'amari:ping {--no-live : Only check the configuration, make no network call}';
    protected $description = "Check Amari's own AI connections (DeepInfra, OpenAI, Groq), separate from the application-review AI.";

    public function handle(): int
    {
        $cfg = config('services.amari');
        $usable = AmariConnections::usable();
        $this->line('Amari tries, in order: '.implode(', ', (array) ($cfg['order'] ?? ['groq'])).'. With a key: '.($usable ? implode(', ', array_column($usable, 'name')) : 'none').'.');
        $this->line('Groq connection: AMARI_AI_API_KEY ('.($cfg['key'] ? 'set' : 'MISSING').'), model '.$cfg['model'].', url '.$cfg['url'].' (also the prompt check of signed-out questions).');

        if (! $usable) {
            $this->error('Amari is not connected: no connection has a key (DEEPINFRA_API_KEY, OPENAI_API_KEY or AMARI_AI_API_KEY is empty), so /amari/chat answers 503 and the app shows "not connected". Set one in .env and run php artisan config:clear.');

            return self::FAILURE;
        }
        if (! $cfg['key']) {
            $this->warn('AMARI_AI_API_KEY is empty: signed-out visitors cannot ask Amari (their questions are checked on Groq first).');
        }
        if ($this->option('no-live')) {
            $this->info('Configured (no live call).');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($usable as $c) {
            $start = microtime(true);
            $response = Http::withToken($c['key'])->acceptJson()->timeout(30)->post($c['url'], [
                'model' => $c['model'], 'messages' => [['role' => 'user', 'content' => 'Reply with OK']], $c['max_tokens_param'] => 200, 'reasoning_effort' => 'low',
            ]);
            $ms = (int) ((microtime(true) - $start) * 1000);
            if ($response->successful()) {
                $this->info("{$c['name']}: Amari's AI answered in {$ms} ms (model ".($response->json('model') ?? $c['model']).').');
                continue;
            }
            $failed++;
            $status = $response->status();
            $this->error("{$c['name']}: Amari's AI refused the call: HTTP {$status}".match ($status) {
                401 => ' (the key was rejected)',
                402 => ' (the account has no balance left: top it up)',
                429 => ' (rate limited: the key may be shared with something else)',
                default => '',
            });
        }

        // Amari answers while one connection works
        return $failed < count($usable) ? self::SUCCESS : self::FAILURE;
    }
}
