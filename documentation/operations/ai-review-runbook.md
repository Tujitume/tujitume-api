# AI review runbook

## AI providers: main and backups

Both AI features use the same order of providers. The first one that can answer is used; a provider that is rate limited, out of balance or down is skipped until it recovers.

| Order | Provider | Model | Price per 1M tokens (input / cached / output, checked 2026-12-09) |
|---|---|---|---|
| Main | DeepInfra | `openai/gpt-oss-120b` | $0.037 / $0.019 / $0.17, pay as you go (top up at https://deepinfra.com/dash/billing) |
| Backup 1 | OpenAI | `gpt-6-luna` | $0.10 / $0.01 / $0.50 |
| Backup 2 | Groq | `openai/gpt-oss-120b` | $0.33 / $0.33 / $0.71 (from 2026-12-01) |

| | Amari (the in-app assistant) | Application review (AI-assisted / AI-only) |
|---|---|---|
| Used for | Chat and the guided steps in the app | Reading applications and documents, writing reports and scores |
| Runs | In the browser calling `/api/v1/amari/chat` on the API | In queued backend jobs |
| Keys | `DEEPINFRA_API_KEY`, `OPENAI_API_KEY`, `AMARI_AI_API_KEY` (Groq). Optional own keys: `AMARI_DEEPINFRA_API_KEY`, `AMARI_OPENAI_API_KEY` | `DEEPINFRA_API_KEY`, `OPENAI_API_KEY`, `GROQ_API_KEY` |
| Order | `AMARI_AI_ORDER` (default `deepinfra,openai,groq`) | `AI_REVIEW_PROVIDER` + `AI_REVIEW_FALLBACKS`; empty = `deepinfra` then `openai,groq` (`config/ai_review.php`) |
| Config file | `config/services.php` (`amari`) | `config/ai_review.php` |
| Check it | `php artisan amari:ping` | `php artisan ai-review:ping` |

Amari's safety check of questions from signed-out visitors always runs on Groq (`AMARI_AI_API_KEY`, model `AMARI_AI_GUARD_MODEL`): its Prompt Guard model is only offered there. Without that key, signed-out visitors cannot ask Amari; signed-in users are not affected.

What the AI review feature needs to run, how to switch provider, and what to do when something is wrong.

## 1. Configure the providers

1. DeepInfra: create an API key at https://deepinfra.com/dash/api_keys and add credit (prepaid; an empty balance answers HTTP 402).
2. OpenAI (backup 1): create a key at https://platform.openai.com/api-keys.
3. Groq (backup 2 and Amari's safety check): key from https://console.groq.com.
4. Put them in `.env`:
   ```
   AI_REVIEW_ENABLED=true
   AI_REVIEW_PROVIDER=
   AI_REVIEW_FALLBACKS=
   DEEPINFRA_API_KEY=...
   OPENAI_API_KEY=...
   GROQ_API_KEY=gsk_...
   AMARI_AI_API_KEY=gsk_...
   ```
   Leave `AI_REVIEW_PROVIDER` and `AI_REVIEW_FALLBACKS` empty for the order above (an old `AI_REVIEW_PROVIDER=amari` would keep reviews on Groq). `AI_REVIEW_FALLBACKS=none` means no backup.
5. Run `php artisan config:clear` (or `config:cache`), then `php artisan ai-review:ping` and `php artisan amari:ping`.

The limits in `config/ai_review.php` are values this system enforces itself (DeepInfra: 60 requests/min, 1M tokens/min, 20,000 requests/day). Check your provider's console and override them with env values (`DEEPINFRA_RPM`, `DEEPINFRA_TPM`, `DEEPINFRA_RPD`, `OPENAI_*`, `GROQ_*`).

## 2. Switch provider (env only, no code change)

Every provider is an OpenAI-compatible chat endpoint. Change `AI_REVIEW_PROVIDER` / `AI_REVIEW_FALLBACKS` and the provider's env values:

| Provider | Env | Notes (confirm in the provider's console) |
|---|---|---|
| `deepinfra` (default) | `DEEPINFRA_API_KEY`, `DEEPINFRA_MODEL`, `DEEPINFRA_REASONING_EFFORT` | Does not store inputs/outputs or train on them (https://docs.deepinfra.com/account/data-privacy). Reports its own cost per call (`usage.estimated_cost`) |
| `openai` (backup 1) | `OPENAI_API_KEY`, `OPENAI_MODEL` | Sends `max_completion_tokens` and no temperature. API data is not used for training by default |
| `groq` (backup 2) | `GROQ_API_KEY`, `GROQ_MODEL` | Same model as DeepInfra; developer plan no longer available, free tier limits apply |
| `amari` | `AMARI_AI_API_KEY`, `AMARI_AI_URL`, `AMARI_AI_MODEL` | Amari's original Groq connection, kept for rollback |
| `cerebras` | `CEREBRAS_API_KEY`, `CEREBRAS_MODEL` | Reports say the permanent free tier may have been replaced by one-time trial credit (about 5 requests/min). Base URL and terms not confirmed |
| `cloudflare` | `CLOUDFLARE_ACCOUNT_ID`, `CLOUDFLARE_API_TOKEN`, `CLOUDFLARE_AI_MODEL` | 10,000 neurons/day free, resets 00:00 UTC (https://developers.cloudflare.com/workers-ai/platform/pricing/). Compatibility of the OpenAI endpoint not verified |
| `mistral` | `MISTRAL_API_KEY`, `MISTRAL_MODEL` | Free (Experiment) plan data **may be used for training** (https://help.mistral.ai/en/articles/323757). Scale plan data is not; then set `MISTRAL_TRAINS_ON_DATA=false` |
| `gemini` | `GEMINI_API_KEY`, `GEMINI_MODEL` | Base URL `https://generativelanguage.googleapis.com/v1beta/openai`. Free-tier content may be used to improve Google products. Use for the scanned-document/vision fallback only |
| `openrouter` | `OPENROUTER_API_KEY`, `OPENROUTER_MODEL` | Aggregator; the model host decides data handling. Unverified |
| `ollama` | `OLLAMA_BASE_URL`, `OLLAMA_MODEL` | Self-hosted; nothing leaves your servers |
| `custom` | `AI_CUSTOM_BASE_URL`, `AI_CUSTOM_API_KEY`, `AI_CUSTOM_MODEL`, `AI_CUSTOM_TRAINS_ON_DATA`, `AI_CUSTOM_ALLOW_APPLICANT_DATA` | Paid providers, vLLM, LiteLLM... |

Add fallbacks with `AI_REVIEW_FALLBACKS=cerebras,mistral`. If the first provider is rate limited, over quota or down, the next one is used.

Prove a switch with:

```
php artisan ai-review:ping            # config check, then one tiny live call per configured provider
php artisan ai-review:ping --no-live  # config check only
php artisan ai-review:smoke {application_id}   # the whole pipeline on one application
```

`ai-review:ping` prints status, latency, model and the limits the system enforces. A provider marked `*` is in use.

## 3. Privacy

A provider can receive applicant text only if it is configured with `*_ALLOW_APPLICANT_DATA=true` and `*_TRAINS_ON_DATA=false`, or the program owner's organization has acknowledged it (`POST /programs/ai-privacy-ack`). DeepInfra and OpenAI are configured as allowed (set `DEEPINFRA_ALLOW_APPLICANT_DATA=false` / `OPENAI_ALLOW_APPLICANT_DATA=false` to ask every organization first). Groq is not, so the Groq backup is used only for organizations that accepted it, unless `GROQ_ALLOW_APPLICANT_DATA=true`. Only locally extracted, redacted text is sent, never files. Identity and KYC documents are never read. Set `AI_REVIEW_EXTERNAL_CALLS_DISABLED=true` to run only the free automatic checks (no external call at all).

Human actions before going live: review the privacy policy and applicant terms with legal counsel; the applicant-facing disclosure text is in `ProgramRound::getAiReviewDisclosureAttribute()`.

## 4. Server requirements

* **Redis** for live rate counters: `AI_REVIEW_CACHE_STORE=redis`, `QUEUE_CONNECTION=redis` and a Redis server. The test suite runs on the array cache.
* **Queue worker** for the `ai-review` queue:
  ```
  php artisan queue:work --queue=ai-review,default --tries=0 --timeout=240
  ```
  Run it under Supervisor/systemd. With `QUEUE_CONNECTION=sync` reviews run inside the applicant's request: do not do that in production.
* **Scheduler** (already registered in `app/Console/Kernel.php`; needs the usual `* * * * * php artisan schedule:run`): `ai-reviews:sweep` hourly (retries, owner/reviewer notices, capacity watch) and `ai-reviews:purge-extractions` daily.
* **OCR (scanned PDFs and images):** install poppler and tesseract.
  ```
  # Debian/Ubuntu
  sudo apt-get install -y poppler-utils tesseract-ocr tesseract-ocr-eng tesseract-ocr-swa
  # macOS
  brew install poppler tesseract tesseract-lang
  ```
  Without them, text PDFs, DOCX, XLSX and PPTX still work (native text, `smalot/pdfparser`, ZipArchive). Scanned files are recorded as unreadable with a note that OCR is not installed; nothing fails. Set `AI_REVIEW_OCR_LANGS=eng+swa` to add Swahili.
* PHP extensions: `zip`, `dom`, `libxml`, `mbstring`.

## 5. When the free quota runs out

Nothing breaks and no application fails. The job releases itself and tries again after the provider's reset (or `Retry-After`). If the next provider in `AI_REVIEW_FALLBACKS` has capacity it is used. The sweep warns the program owner once when the waiting applications cannot be covered before the review period ends. The owner can then change provider or plan, or score manually with the normal endpoint.

An invalid key never retries forever: the review becomes `needs_attention` with only the automatic checks, and the owner is told once per day.

**No balance left (HTTP 402, DeepInfra prepaid credit).** The provider rests for `AI_REVIEW_PAYMENT_COOLDOWN` seconds (default 900) and the backups answer meanwhile; a warning is logged once. If no backup can answer, reviews wait and continue on their own after the top-up. Amari does the same. A request a provider refuses (HTTP 400) also goes to the next provider.

## 6. Moving to a paid provider or Ollama

1. Set the provider's env values (or `custom`) and raise its limits (`*_RPM`, `*_TPM`, `*_RPD`) to your plan.
2. Set `*_TRAINS_ON_DATA` and `*_ALLOW_APPLICANT_DATA` to what the contract says.
3. `php artisan config:clear && php artisan ai-review:ping`.
4. For Ollama: `ollama pull llama3.1:8b`, `OLLAMA_BASE_URL=http://host:11434/v1`. Small local models verify fewer quotes, so AI-only rounds will flag more applications for manual scoring.

## 7. Measure the real cost: Simulate AI review (Test Mode)

Makes made-up applications and has the AI really review and score each one, to see what 100, 200 or 500 applications cost.

1. Server `.env`: `TEST_MODE_ALLOWED=true`, then `php artisan config:clear`. An admin switches Test Mode on in Admin › Test Mode.
2. Reviews run in the background: on the queue worker (section 4), or with `QUEUE_CONNECTION=sync` in an `ai-reviews:work` process the server starts for the round. Either way they go one at a time.
3. Sign in as a program organization account. In the Test Mode panel (bottom left) choose **Simulate AI review**, enter the number of applications, check the expected cost and confirm the warning. One tiny call checks the main provider first: with no balance left (402) or a refused key, nothing is made and the window says why.

What a run does:

* Creates a hidden draft program "AI review simulation: N applications (date)" with one published AI-only round (5-criterion weighted rubric, 10 questions, 5 required documents). Applicants never see it.
* Adds the applications a few per request, all from one test applicant account (`ai-review-simulation@simulation.invalid`; mail to `.invalid` is never delivered). Each has 7 to 10 answers and 4 or 5 documents (business plan, CV as DOCX, bio, financial statements, impact report; about 11,000 characters each). As in real reviews, each document is read up to `AI_REVIEW_MAX_DOCUMENT_CHARS` (4,000) characters.
* Sends each one to the AI review exactly as a real AI-only submission, on the main provider only (no backup), so the cost is that provider's. The applications count as test data: no organization AI credits are used.
* The window shows reviews done, tokens, the cost so far (and DeepInfra's own figure), the cost per application and the projected cost of 100 / 200 / 500 / 1,000 applications. Earlier runs are listed there; a run whose applications were not all added can be continued.

Limits: `TEST_MODE_MAX_SIMULATION_APPLICATIONS` (default 500) per run, `TEST_MODE_SIMULATION_CHUNK` applications per request (default 10). One worker reviews one application at a time (about 10 to 20 seconds each); start more queue workers for large runs. Simulation programs keep their applications, so the normal program delete refuses them; they stay as hidden drafts.

API: `GET|POST /api/v1/programs/test-data/ai-simulations`, `GET /api/v1/programs/test-data/ai-simulations/{program}`, `POST /api/v1/programs/test-data/ai-simulations/{program}/applications`.

## 8. Troubleshooting

| Symptom | Check |
|---|---|
| Publish says `ai_enabled` / `ai_provider` / `ai_privacy` | `AI_REVIEW_ENABLED`, the key/model env values, and the organization acknowledgment |
| Reviews stay `queued` | Queue worker running? `php artisan ai-review:ping`; the owner overview (`GET /programs/rounds/{round}/ai-reviews`) shows remaining capacity |
| Everything `needs_attention` | Provider key or outage (see `error` on the review), or AI-only quote verification below `AI_REVIEW_MIN_VERIFIED_RATIO` |
| Scanned files unreadable | Install poppler-utils and tesseract |
| Documents skipped | Over `AI_REVIEW_MAX_DOCUMENTS`, `AI_REVIEW_MAX_FILE_MB`, or an excluded identity type |

Logs contain ids, counts and status codes only. Prompts, completions and document text are never logged.
