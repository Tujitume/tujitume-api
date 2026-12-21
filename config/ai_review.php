<?php

/*
|--------------------------------------------------------------------------
| AI-assisted / AI-only application review
|--------------------------------------------------------------------------
| Every provider is an OpenAI-compatible chat endpoint. The main one is set by $provider below, the backups by $fallbacks.
| Values below were checked against public pages (Groq and others on 2026-11-11, DeepInfra and OpenAI on 2026-12-09), but limits,
| model IDs and data terms change often. Treat every limit as a conservative default that THIS system enforces; confirm the
| numbers in each provider's console before relying on them. Anything not confirmed is trains_on_data = 'unknown'.
*/

/*
| WHICH PROVIDER: change this one word to switch ('deepinfra', 'openai', 'groq' or 'amari'). All are set up below; each needs its key in .env.
| (A server may still override it with AI_REVIEW_PROVIDER in its .env; leave that line out and this word decides.)
| 'amari' and 'groq' are the same Groq service; 'deepinfra' runs the same model (openai/gpt-oss-120b) for less.
*/
//$provider = 'amari';
//$provider = 'groq';
$provider = 'deepinfra'; // <-- change this to switch providers

/*
| BACKUPS, tried in this order when the main provider cannot answer (no balance, rate limit, outage, rejected key).
| A backup without a key is skipped. AI_REVIEW_FALLBACKS in .env overrides this list; AI_REVIEW_FALLBACKS=none means no backup.
*/
$fallbacks = 'openai,groq';

$split = fn (string $names) => array_values(array_filter(array_map('trim', explode(',', $names))));
$list = fn (string $key, string $default = '') => $split((string) env($key, $default));
$amariChatUrl = rtrim((string) env('AMARI_AI_URL', 'https://api.groq.com/openai/v1/chat/completions'), '/');
$amariBaseUrl = preg_replace('~/chat/completions$~', '', $amariChatUrl) ?: $amariChatUrl;
$fallbackSetting = strtolower(trim((string) env('AI_REVIEW_FALLBACKS', '')));

return [
    // USD per million tokens. A model the provider reports under another name (OpenAI adds a date) uses '__default'.
    'pricing' => [
        // https://deepinfra.com/openai/gpt-oss-120b (checked 2026-12-09)
        'deepinfra' => [
            'openai/gpt-oss-120b' => ['input_per_million' => '0.037', 'cached_per_million' => '0.019', 'output_per_million' => '0.17', 'currency' => 'USD', 'effective_from' => '2026-12-01', 'expires_at' => null, 'active' => true],
            '__default' => ['input_per_million' => '0.037', 'cached_per_million' => '0.019', 'output_per_million' => '0.17', 'currency' => 'USD', 'effective_from' => '2026-12-01', 'expires_at' => null, 'active' => true],
        ],
        // https://developers.openai.com/api/docs/pricing (checked 2026-12-09). Answers name a dated version (gpt-6-luna-2026-...), so __default prices them.
        'openai' => [
            'gpt-6-luna' => ['input_per_million' => '0.10', 'cached_per_million' => '0.01', 'output_per_million' => '0.50', 'currency' => 'USD', 'effective_from' => '2026-12-01', 'expires_at' => null, 'active' => true],
            '__default' => ['input_per_million' => '0.10', 'cached_per_million' => '0.01', 'output_per_million' => '0.50', 'currency' => 'USD', 'effective_from' => '2026-12-01', 'expires_at' => null, 'active' => true],
        ],
        // Groq's paid price from 2026-12-01 (cached price not published: charged as normal input)
        'groq' => [
            'openai/gpt-oss-120b' => ['input_per_million' => '0.33', 'cached_per_million' => '0.33', 'output_per_million' => '0.71', 'currency' => 'USD', 'effective_from' => '2026-12-01', 'expires_at' => null, 'active' => true],
        ],
        'amari' => [
            'openai/gpt-oss-120b' => ['input_per_million' => '0.33', 'cached_per_million' => '0.33', 'output_per_million' => '0.71', 'currency' => 'USD', 'effective_from' => '2026-12-01', 'expires_at' => null, 'active' => true],
        ],
    ],
    'enabled' => true,
    'default_provider' => env('AI_REVIEW_PROVIDER') ?: $provider,
    'fallbacks' => $fallbackSetting === 'none' ? [] : ($list('AI_REVIEW_FALLBACKS', '') ?: $split($fallbacks)),
    'prompt_version' => env('AI_REVIEW_PROMPT_VERSION', 'v7'),
    'queue' => env('AI_REVIEW_QUEUE', 'ai-review'),
    // Cache store holding the live rate counters (null = the app default; use 'redis' in production).
    'cache_store' => env('AI_REVIEW_CACHE_STORE'),

    // When true nothing leaves the server: only the deterministic checks run (self-hosted-only setups).
    'external_calls_disabled' => env('AI_REVIEW_EXTERNAL_CALLS_DISABLED', false),

    'system_user_email' => env('AI_REVIEW_SYSTEM_USER_EMAIL', 'ai-reviewer@system.tujitume.com'),

    'max_documents_per_application' => (int) env('AI_REVIEW_MAX_DOCUMENTS', 8),
    'max_file_mb' => (int) env('AI_REVIEW_MAX_FILE_MB', 20),
    'max_pages_per_document' => (int) env('AI_REVIEW_MAX_PAGES', 60),
    'max_answer_chars' => (int) env('AI_REVIEW_MAX_ANSWER_CHARS', 4000),
    // Match the browser document reader: compact locally and send only the useful opening evidence per file.
    'max_document_chars' => (int) env('AI_REVIEW_MAX_DOCUMENT_CHARS', 4000),
    'max_sheet_rows' => (int) env('AI_REVIEW_MAX_SHEET_ROWS', 200),
    'extraction_retention_days' => (int) env('AI_REVIEW_RETENTION_DAYS', 90),
    'redact_pii' => env('AI_REVIEW_REDACT_PII', true),

    // Never read, never sent: identity / KYC style documents.
    'excluded_document_types' => $list('AI_REVIEW_EXCLUDED_TYPES', 'id,national_id,passport,kyc,tax_pin,identity,id_document'),

    // Local OCR (poppler + tesseract). Missing binaries degrade gracefully.
    'ocr' => [
        'enabled' => env('AI_REVIEW_OCR', true),
        'pdftotext' => env('AI_REVIEW_PDFTOTEXT', 'pdftotext'),
        'pdftoppm' => env('AI_REVIEW_PDFTOPPM', 'pdftoppm'),
        'tesseract' => env('AI_REVIEW_TESSERACT', 'tesseract'),
        'languages' => env('AI_REVIEW_OCR_LANGS', 'eng'),
        'timeout' => (int) env('AI_REVIEW_OCR_TIMEOUT', 120),
    ],

    // Send a page image to the provider's vision model when OCR returns nothing. Off by default; privacy gate applies.
    'vision_fallback' => env('AI_REVIEW_VISION_FALLBACK', false),

    'timeouts' => ['connect' => 10, 'request' => (int) env('AI_REVIEW_TIMEOUT', 90)],
    'retries' => (int) env('AI_REVIEW_RETRIES', 3),
    'backoff_seconds' => [30, 120, 600],
    'provider_cooldown_seconds' => (int) env('AI_REVIEW_COOLDOWN', 300),
    // A provider whose prepaid balance is empty (HTTP 402) is retried after this long; the backups answer meanwhile.
    'payment_cooldown_seconds' => (int) env('AI_REVIEW_PAYMENT_COOLDOWN', 900),

    // Reports-ready notifications are batched: at most one per reviewer per this many minutes.
    'notify_batch_minutes' => 15,
    'rerun_throttle_per_minute' => 6,

    'providers' => [
        // MAIN. https://deepinfra.com/openai/gpt-oss-120b (checked 2026-12-09): the same open model as on Groq, pay as you go
        // (top up at https://deepinfra.com/dash/billing; an empty balance answers HTTP 402 and the backups take over).
        // Data (https://docs.deepinfra.com/account/data-privacy): inputs are not stored to disk, outputs are not stored, and
        // "We do not use data you submit to our APIs for training models". So applicant data may go there without each
        // organisation's acknowledgement; set DEEPINFRA_ALLOW_APPLICANT_DATA=false to ask every organisation first.
        // The provider allows 200 requests at once per model; the limits below are only this system's safety net.
        'deepinfra' => [
            'driver' => 'openai_compatible',
            'base_url' => env('DEEPINFRA_BASE_URL', 'https://api.deepinfra.com/v1/openai'),
            'api_key' => env('DEEPINFRA_API_KEY'),
            'model' => env('DEEPINFRA_MODEL', 'openai/gpt-oss-120b'),
            'vision_model' => env('DEEPINFRA_VISION_MODEL'),
            'extra' => array_filter(['reasoning_effort' => env('DEEPINFRA_REASONING_EFFORT', 'low')]),
            // Off: with a reply format (json_schema or json_object) gpt-oss-120b here got stuck until the token limit on most
            // reviews (live simulation, 2026-12-11: ~2,500 wasted output tokens and a second call per application). Asked
            // in the prompt for JSON only, it answers cleanly; the reply is still checked against the schema in code.
            'supports_json_schema' => env('DEEPINFRA_JSON_SCHEMA', false),
            'supports_json_mode' => env('DEEPINFRA_JSON_MODE', false),
            'context_tokens' => (int) env('DEEPINFRA_CONTEXT_TOKENS', 128000),
            'max_output_tokens' => (int) env('DEEPINFRA_MAX_OUTPUT', 4096),
            'limits' => ['rpm' => (int) env('DEEPINFRA_RPM', 60), 'tpm' => (int) env('DEEPINFRA_TPM', 1000000), 'rpd' => (int) env('DEEPINFRA_RPD', 20000), 'reset_tz' => 'UTC'],
            'trains_on_data' => env('DEEPINFRA_TRAINS_ON_DATA', false),
            'allow_applicant_data' => env('DEEPINFRA_ALLOW_APPLICANT_DATA', true),
            'notes' => 'Pay as you go. Data is not stored or used for training (DeepInfra data-privacy page, 2026-12-09).',
        ],
        // BACKUP 1. gpt-6-luna, priced at https://developers.openai.com/api/docs/pricing (checked 2026-12-09). API data is not used for
        // training by default (OpenAI keeps it up to 30 days for abuse checks). GPT-6 models take max_completion_tokens
        // instead of max_tokens and only their default temperature, so neither is sent the old way.
        'openai' => [
            'driver' => 'openai_compatible',
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'api_key' => env('OPENAI_API_KEY'),
            'model' => env('OPENAI_MODEL', 'gpt-6-luna'),
            'vision_model' => env('OPENAI_VISION_MODEL'),
            'extra' => array_filter(['reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low')]),
            'max_tokens_param' => 'max_completion_tokens',
            'temperature' => null,
            'supports_json_schema' => env('OPENAI_JSON_SCHEMA', true),
            'supports_json_mode' => true,
            'context_tokens' => (int) env('OPENAI_CONTEXT_TOKENS', 128000),
            'max_output_tokens' => (int) env('OPENAI_MAX_OUTPUT', 4096),
            'limits' => ['rpm' => (int) env('OPENAI_RPM', 60), 'tpm' => (int) env('OPENAI_TPM', 400000), 'rpd' => (int) env('OPENAI_RPD', 10000), 'reset_tz' => 'UTC'],
            'trains_on_data' => env('OPENAI_TRAINS_ON_DATA', false),
            'allow_applicant_data' => env('OPENAI_ALLOW_APPLICANT_DATA', true),
            'notes' => 'Paid API. Set OPENAI_API_KEY to switch this backup on.',
        ],
        // Use the same OpenAI-compatible connection as Amari chat. Review prompts,
        // extraction, verification, scoring and queue behaviour remain unchanged.
        'amari' => [
            'driver' => 'openai_compatible',
            'base_url' => $amariBaseUrl,
            'api_key' => env('AMARI_AI_API_KEY') ?: env('GROQ_API_KEY'),
            'model' => env('AMARI_AI_MODEL', 'openai/gpt-oss-120b'),
            'vision_model' => env('AMARI_AI_VISION_MODEL'),
            'extra' => array_filter(['reasoning_effort' => env('AMARI_AI_REASONING_EFFORT', 'low')]),
            'supports_json_schema' => env('AMARI_AI_JSON_SCHEMA', true),
            'supports_json_mode' => env('AMARI_AI_JSON_MODE', true),
            'context_tokens' => (int) env('AMARI_AI_CONTEXT_TOKENS', 128000),
            'max_output_tokens' => (int) env('AMARI_AI_MAX_OUTPUT', 4096),
            // Amari already enforces the upstream account limit. Keep the local request ceiling aligned with its
            // context window; the review pipeline separately compacts documents and trims every actual request.
            'limits' => ['rpm' => (int) env('AMARI_RATE_PER_MIN', 20), 'tpm' => (int) env('AMARI_AI_TPM', 128000), 'rpd' => (int) env('AMARI_AI_RPD', 900), 'reset_tz' => 'UTC'],
            'trains_on_data' => env('AMARI_AI_TRAINS_ON_DATA', 'unknown'),
            'allow_applicant_data' => env('AMARI_AI_ALLOW_APPLICANT_DATA', false),
            'notes' => 'Uses Amari chat URL, key and model.',
        ],
        // BACKUP 2 (and the main provider until 2026-12-09).
        // https://console.groq.com/docs/rate-limits  (checked 2026-11-11; third-party numbers disagree: 30 rpm is common,
        // rpd 1,000-14,400, tpm 6,000-12,000 depending on model). Defaults below are deliberately conservative.
        'groq' => [
            'driver' => 'openai_compatible',
            'base_url' => env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'),
            // Either key works for either provider: they are the same service
            'api_key' => env('GROQ_API_KEY') ?: env('AMARI_AI_API_KEY'),
            'model' => env('GROQ_MODEL', env('AMARI_AI_MODEL', 'openai/gpt-oss-120b')),
            'vision_model' => env('GROQ_VISION_MODEL'),
            // Extra request fields. gpt-oss models reason before answering; low effort keeps the token cost down.
            'extra' => array_filter(['reasoning_effort' => env('GROQ_REASONING_EFFORT', env('AMARI_AI_REASONING_EFFORT', 'low'))]),
            'supports_json_schema' => env('GROQ_JSON_SCHEMA', true), // schema-enforced output works on the gpt-oss models (live-tested 2026-11-11); models are listed at /openai/v1/models
            'supports_json_mode' => env('GROQ_JSON_MODE', true),
            'context_tokens' => (int) env('GROQ_CONTEXT_TOKENS', 128000),
            'max_output_tokens' => (int) env('GROQ_MAX_OUTPUT', 4096),
            // Same defaults as 'amari' (one Groq account), so switching between the two changes nothing but the name; set GROQ_* only to differ
            'limits' => ['rpm' => (int) env('GROQ_RPM', env('AMARI_RATE_PER_MIN', 20)), 'tpm' => (int) env('GROQ_TPM', env('AMARI_AI_TPM', 128000)), 'rpd' => (int) env('GROQ_RPD', env('AMARI_AI_RPD', 900)), 'reset_tz' => 'UTC'],
            'trains_on_data' => env('GROQ_TRAINS_ON_DATA', env('AMARI_AI_TRAINS_ON_DATA', 'unknown')),
            'allow_applicant_data' => env('GROQ_ALLOW_APPLICANT_DATA', env('AMARI_AI_ALLOW_APPLICANT_DATA', false)),
            'notes' => 'Verify terms at https://groq.com/privacy-policy (2026-11-11: not confirmed from an official page).',
        ],
        // https://inference-docs.cerebras.ai/support/rate-limits  (2026-11-11: a permanent free tier may no longer exist;
        // reports say one-time trial credit, ~5 rpm). Base URL not confirmed from official docs in this review.
        'cerebras' => [
            'driver' => 'openai_compatible',
            'base_url' => env('CEREBRAS_BASE_URL', 'https://api.cerebras.ai/v1'),
            'api_key' => env('CEREBRAS_API_KEY'),
            'model' => env('CEREBRAS_MODEL', 'gpt-oss-120b'),
            'vision_model' => null,
            'supports_json_schema' => env('CEREBRAS_JSON_SCHEMA', false),
            'supports_json_mode' => true,
            'context_tokens' => (int) env('CEREBRAS_CONTEXT_TOKENS', 64000),
            'max_output_tokens' => (int) env('CEREBRAS_MAX_OUTPUT', 4096),
            'limits' => ['rpm' => (int) env('CEREBRAS_RPM', 5), 'tpm' => (int) env('CEREBRAS_TPM', 30000), 'rpd' => (int) env('CEREBRAS_RPD', 200), 'reset_tz' => 'UTC'],
            'trains_on_data' => env('CEREBRAS_TRAINS_ON_DATA', 'unknown'),
            'allow_applicant_data' => env('CEREBRAS_ALLOW_APPLICANT_DATA', false),
            'notes' => 'Unverified: base URL, model ID, limits and data terms. Check https://inference-docs.cerebras.ai',
        ],
        // Workers AI OpenAI-compatible endpoint: https://api.cloudflare.com/client/v4/accounts/{account_id}/ai/v1
        // Free allowance: 10,000 neurons/day, resets 00:00 UTC (https://developers.cloudflare.com/workers-ai/platform/pricing/, 2026-11-11).
        'cloudflare' => [
            'driver' => 'openai_compatible',
            'base_url' => env('CLOUDFLARE_AI_BASE_URL', 'https://api.cloudflare.com/client/v4/accounts/'.env('CLOUDFLARE_ACCOUNT_ID', 'ACCOUNT_ID').'/ai/v1'),
            'api_key' => env('CLOUDFLARE_API_TOKEN'),
            'model' => env('CLOUDFLARE_AI_MODEL', '@cf/meta/llama-3.3-70b-instruct-fp8-fast'),
            'vision_model' => null,
            'supports_json_schema' => false,
            'supports_json_mode' => true,
            'context_tokens' => (int) env('CLOUDFLARE_CONTEXT_TOKENS', 24000),
            'max_output_tokens' => (int) env('CLOUDFLARE_MAX_OUTPUT', 2048),
            'limits' => ['rpm' => (int) env('CLOUDFLARE_RPM', 30), 'tpm' => (int) env('CLOUDFLARE_TPM', 20000), 'rpd' => (int) env('CLOUDFLARE_RPD', 40), 'reset_tz' => 'UTC'],
            'trains_on_data' => env('CLOUDFLARE_TRAINS_ON_DATA', 'unknown'),
            'allow_applicant_data' => env('CLOUDFLARE_ALLOW_APPLICANT_DATA', false),
            'notes' => 'Unverified: OpenAI-compatible endpoint behaviour and per-model neuron cost. Daily cap is in neurons, so rpd here is a rough request cap.',
        ],
        // https://help.mistral.ai/en/articles/323757 : Experiment-plan API data MAY be used for training (opt-out available);
        // Scale plan data is not (2026-11-11). Limits: see the admin console; ~1 rps is widely reported.
        'mistral' => [
            'driver' => 'openai_compatible',
            'base_url' => env('MISTRAL_BASE_URL', 'https://api.mistral.ai/v1'),
            'api_key' => env('MISTRAL_API_KEY'),
            'model' => env('MISTRAL_MODEL', 'mistral-small-latest'),
            'vision_model' => env('MISTRAL_VISION_MODEL'),
            'supports_json_schema' => env('MISTRAL_JSON_SCHEMA', true),
            'supports_json_mode' => true,
            'context_tokens' => (int) env('MISTRAL_CONTEXT_TOKENS', 32000),
            'max_output_tokens' => (int) env('MISTRAL_MAX_OUTPUT', 4096),
            'limits' => ['rpm' => (int) env('MISTRAL_RPM', 30), 'tpm' => (int) env('MISTRAL_TPM', 100000), 'rpd' => (int) env('MISTRAL_RPD', 2000), 'reset_tz' => 'UTC'],
            'trains_on_data' => env('MISTRAL_TRAINS_ON_DATA', true),
            'allow_applicant_data' => env('MISTRAL_ALLOW_APPLICANT_DATA', false),
            'notes' => 'Free (Experiment) plan may train on data. Set MISTRAL_TRAINS_ON_DATA=false only on the Scale plan.',
        ],
        // https://ai.google.dev/gemini-api/docs/openai : base URL below (consistent across sources, 2026-11-11).
        // Free-tier content may be used to improve Google products. Scanned-document / vision fallback only.
        'gemini' => [
            'driver' => 'openai_compatible',
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta/openai'),
            'api_key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
            'vision_model' => env('GEMINI_VISION_MODEL', 'gemini-2.5-flash'),
            'supports_json_schema' => false,
            'supports_json_mode' => true,
            'context_tokens' => (int) env('GEMINI_CONTEXT_TOKENS', 128000),
            'max_output_tokens' => (int) env('GEMINI_MAX_OUTPUT', 4096),
            'limits' => ['rpm' => (int) env('GEMINI_RPM', 10), 'tpm' => (int) env('GEMINI_TPM', 200000), 'rpd' => (int) env('GEMINI_RPD', 240), 'reset_tz' => 'America/Los_Angeles'],
            'trains_on_data' => env('GEMINI_TRAINS_ON_DATA', true),
            'allow_applicant_data' => env('GEMINI_ALLOW_APPLICANT_DATA', false),
            'notes' => 'Limits differ by project; read them in AI Studio. Free tier data may be used to improve products.',
        ],
        // https://openrouter.ai/docs : aggregator; the underlying model's host decides data handling (unverified).
        'openrouter' => [
            'driver' => 'openai_compatible',
            'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
            'api_key' => env('OPENROUTER_API_KEY'),
            'model' => env('OPENROUTER_MODEL', 'meta-llama/llama-3.3-70b-instruct:free'),
            'vision_model' => env('OPENROUTER_VISION_MODEL'),
            // Off by default (not every OpenRouter model enforces a schema); true for models that do, e.g. openai/gpt-4o-mini
            'supports_json_schema' => (bool) env('OPENROUTER_JSON_SCHEMA', false),
            'supports_json_mode' => true,
            'context_tokens' => (int) env('OPENROUTER_CONTEXT_TOKENS', 64000),
            'max_output_tokens' => (int) env('OPENROUTER_MAX_OUTPUT', 4096),
            'limits' => ['rpm' => (int) env('OPENROUTER_RPM', 20), 'tpm' => (int) env('OPENROUTER_TPM', 40000), 'rpd' => (int) env('OPENROUTER_RPD', 50), 'reset_tz' => 'UTC'],
            'trains_on_data' => env('OPENROUTER_TRAINS_ON_DATA', 'unknown'),
            'allow_applicant_data' => env('OPENROUTER_ALLOW_APPLICANT_DATA', false),
            'notes' => 'Unverified: free-model limits and the data policy of the model host.',
        ],
        // Self-hosted. Nothing leaves your infrastructure.
        'ollama' => [
            'driver' => 'openai_compatible',
            'base_url' => env('OLLAMA_BASE_URL', 'http://localhost:11434/v1'),
            'api_key' => env('OLLAMA_API_KEY', 'ollama'),
            'model' => env('OLLAMA_MODEL', 'llama3.1:8b'),
            'vision_model' => env('OLLAMA_VISION_MODEL'),
            'supports_json_schema' => false,
            'supports_json_mode' => true,
            'context_tokens' => (int) env('OLLAMA_CONTEXT_TOKENS', 8000),
            'max_output_tokens' => (int) env('OLLAMA_MAX_OUTPUT', 2048),
            'limits' => ['rpm' => (int) env('OLLAMA_RPM', 600), 'tpm' => (int) env('OLLAMA_TPM', 10000000), 'rpd' => (int) env('OLLAMA_RPD', 1000000), 'reset_tz' => 'UTC'],
            'trains_on_data' => false,
            'allow_applicant_data' => true,
            'notes' => 'Self-hosted; limits are only a safety net.',
        ],
        // Any other OpenAI-compatible endpoint (paid provider, vLLM, LiteLLM ...).
        'custom' => [
            'driver' => 'openai_compatible',
            'base_url' => env('AI_CUSTOM_BASE_URL'),
            'api_key' => env('AI_CUSTOM_API_KEY'),
            'model' => env('AI_CUSTOM_MODEL'),
            'vision_model' => env('AI_CUSTOM_VISION_MODEL'),
            'supports_json_schema' => env('AI_CUSTOM_JSON_SCHEMA', false),
            'supports_json_mode' => env('AI_CUSTOM_JSON_MODE', true),
            'context_tokens' => (int) env('AI_CUSTOM_CONTEXT_TOKENS', 32000),
            'max_output_tokens' => (int) env('AI_CUSTOM_MAX_OUTPUT', 4096),
            'limits' => ['rpm' => (int) env('AI_CUSTOM_RPM', 60), 'tpm' => (int) env('AI_CUSTOM_TPM', 200000), 'rpd' => (int) env('AI_CUSTOM_RPD', 10000), 'reset_tz' => env('AI_CUSTOM_RESET_TZ', 'UTC')],
            'trains_on_data' => env('AI_CUSTOM_TRAINS_ON_DATA', 'unknown'),
            'allow_applicant_data' => env('AI_CUSTOM_ALLOW_APPLICANT_DATA', false),
            'notes' => 'Your own provider. Set trains_on_data / allow_applicant_data to what its contract says.',
        ],
    ],
];
