# AiAccounting — Persian Financial Assistant Bot

A Laravel 11+ application that turns Telegram and Bale bots into a Persian-language personal finance assistant. Users send text, voice, or images describing a transaction; a multimodal LLM extracts a structured intent; Laravel validates, persists, and asks for confirmation.

## Architecture Overview

```
┌──────────────┐     ┌───────────────┐     ┌──────────────────────┐
│  Telegram     │────▶│  Webhook       │────▶│  Queue:               │
│  / Bale       │     │  Controller    │     │  ProcessIncomingMsg   │
│  (user msgs)  │     │  (fast ack)    │     │  (latency-sensitive)  │
└──────────────┘     └───────────────┘     └───────┬──────────────┘
                                                    │
                          ┌─────────────────────────┼──────────┐
                          ▼                         ▼          ▼
                   ┌──────────────┐          ┌──────────────┐  ┌──────────┐
                   │ MultimodalAI │          │ HandleIncoming│  │ DB:      │
                   │ (OpenAI-com- │          │ Message       │  │ transactions,
                   │  patible)    │          │ (orchestrator) │  │ balances,
                   └──────────────┘          └──────────────┘  │ users... │
                                                               └──────────┘
```

**Key patterns:**
- **Domain isolation**: AI, Messaging, Finance, and User logic live under `app/Domain/` with interfaces at the boundary.
- **Platform-neutral**: `MessagingPlatform` interface abstracts Telegram and Bale. Adding a new platform = one new class.
- **AI-swappable**: `MultimodalAI` interface behind `OpenAiCompatibleAI`. Swap providers by changing the binding in `AppServiceProvider`.
- **AI never writes to the DB**: The model produces a `TransactionIntent` DTO. Persistence only happens after user confirmation.
- **Queue offload**: Webhooks ack fast (200 OK) and dispatch `ProcessIncomingMessage` to the queue. The user sees "در حال بررسی پیام شما…" immediately.

## Directory Structure

```
app/
├── Actions/                # Single-purpose orchestration actions
│   ├── HandleIncomingMessage.php
│   ├── RecordAiRequest.php
│   ├── ResolveUserFromUpdate.php
│   └── ...
├── Console/Commands/       # Artisan commands
│   ├── AiUsage.php         #   ai:usage
│   ├── BotTelegram.php     #   bot:telegram
│   ├── BotBale.php         #   bot:bale
│   └── CleanupTempMedia.php
├── Domain/
│   ├── AI/                 # AI interfaces & implementation
│   │   ├── Contracts/MultimodalAI.php
│   │   ├── OpenAiCompatibleAI.php
│   │   ├── IntentValidator.php
│   │   └── ...
│   └── Messaging/          # Platform transport
│       ├── Telegram/TelegramPlatform.php
│       ├── Bale/BalePlatform.php
│       ├── HttpBotPlatform.php
│       └── Contracts/MessagingPlatform.php
├── DTOs/                   # Value objects (TransactionIntent, AIResponse, etc.)
├── Enums/                  # PHP enums (Platform, TransactionType, etc.)
├── Http/Controllers/WebhookController.php
├── Jobs/ProcessIncomingMessage.php
├── Models/                 # Eloquent models
├── Services/               # Shared services
│   ├── AiCostCalculator.php
│   ├── JalaliDate.php
│   ├── PersianDigits.php
│   └── Messaging/PlatformRegistry.php
└── Providers/AppServiceProvider.php

config/
├── ai.php                  # AI provider config + price table
├── messaging.php           # Platform tokens, webhooks, media limits
└── logging.php             # Dedicated channels: webhooks, messaging, ai

database/
├── factories/              # Model factories for tests
└── migrations/             # All tables (users, messaging_accounts, transactions, etc.)

lang/fa/messages.php        # Full Persian string catalog

routes/web.php              # Webhook routes
```

## Database Schema

| Table | Purpose |
|---|---|
| `users` | Platform-independent internal users |
| `messaging_accounts` | Links a platform identity (Telegram/Bale) to a user |
| `webhook_updates` | Idempotency — deduplicates incoming platform updates |
| `media` | Downloaded audio/image metadata (no raw bytes) |
| `conversations` | Per-user conversation tracking |
| `conversation_messages` | Individual messages in a conversation |
| `pending_interactions` | Active clarification/confirmation prompts |
| `transactions` | Confirmed financial transactions |
| `counterparty_balances` | Owed-to/received-from balances per counterparty |
| `ai_requests` | Telemetry per AI call (tokens, latency, cost) |
| `link_codes` | Temporary codes for cross-platform identity linking |

## Prerequisites

- PHP 8.3+
- Composer
- MySQL (production) or SQLite (local dev / tests)
- Redis (recommended for queue + cache in production)
- An OpenAI-compatible API endpoint (or any provider serving the OpenAI chat-completions format)
- A Telegram Bot Token (from [@BotFather](https://t.me/botfather))
- A Bale Bot Token (from [@BaleBotFather](https://t.me/balerobot))

## Setup

### 1. Clone & install dependencies

```bash
git clone <repo-url> aiaccounting
cd aiaccounting
cp .env.example .env
composer install
```

### 2. Configure `.env`

Set the required values:

```ini
APP_KEY=base64:...
APP_URL=https://your-domain.com
APP_TIMEZONE=Asia/Tehran
APP_LOCALE=fa

# Database — MySQL for production
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=aiaccounting
DB_USERNAME=root
DB_PASSWORD=

# Queue — Redis for production
QUEUE_CONNECTION=database  # or redis

# AI provider
OPENAI_BASE_URI=https://api.openai.com/v1
OPENAI_API_KEY=sk-...

# Telegram
TELEGRAM_BOT_TOKEN=123456:ABC-DEF...
TELEGRAM_WEBHOOK_SECRET=your-shared-secret

# Bale
BALE_BOT_TOKEN=123456:ABC-DEF...

# Public webhook base URL (must be HTTPS)
MESSAGING_WEBHOOK_BASE_URL=https://your-domain.com
```

### 3. Generate app key & run migrations

```bash
php artisan key:generate
php artisan migrate
```

### 4. Configure the media-tmp disk

The `media-tmp` local disk is already configured at `storage/app/media-tmp/`. Ensure the web server can write to it:

```bash
mkdir -p storage/app/media-tmp
chmod 775 storage/app/media-tmp
```

### 5. Set up the queue worker

```bash
php artisan queue:work database --tries=3 --backoff=10 --timeout=120
```

For production, use a process monitor (Supervisor) to keep the worker running.

## Configuring Webhooks

### Telegram

```bash
php artisan bot:telegram test-connection
# Should print bot ID and @username

php artisan bot:telegram webhook-set
# Sets webhook to https://your-domain.com/webhooks/telegram
# with the configured secret_token for signed verification
```

**Important:** The `TELEGRAM_WEBHOOK_SECRET` you set in `.env` is sent as `secret_token` when registering the webhook. Telegram echoes it back as the `X-Telegram-Bot-Api-Secret-Token` header on every update. The app verifies this header before processing — if they don't match, the request is rejected with 401.

### Bale

```bash
php artisan bot:bale test-connection

php artisan bot:bale webhook-set
# Sets webhook to https://your-domain.com/webhooks/bale
```

**Security note:** Bale's API does not support a webhook secret token. Mitigations:
- Use an unguessable webhook path: set `BALE_WEBHOOK_PATH` to something like `webhooks/bale/a1b2c3d4-e5f6-...`
- Optionally configure `BALE_WEBHOOK_IP_ALLOWLIST` with Bale's egress IPs (comma-separated)
- The app validates the payload structure before processing

### Verification

```bash
php artisan bot:telegram webhook-set    # set + show getWebhookInfo
php artisan bot:bale   webhook-remove   # remove + verify empty
```

## Running the App

### Development server

```bash
php artisan serve
```

### Queue worker (required for processing messages)

```bash
php artisan queue:work database --tries=3 --backoff=10 --timeout=120
```

### Scheduler (for media cleanup)

```bash
php artisan schedule:work
```

The `media:cleanup` command runs hourly by default, purging temp files older than the configured retention window.

## Available Artisan Commands

| Command | Description |
|---|---|
| `bot:telegram {action}` | `webhook-set`, `webhook-remove`, or `test-connection` |
| `bot:bale {action}` | Same surface for Bale |
| `ai:usage` | Summarize AI token usage and cost. Options: `--since=`, `--days=`, `--user=` |
| `media:cleanup` | Purge expired temp media files. Option: `--hours=` |
| `link:code` | Generate a link code for cross-platform identity linking |

## AI Provider Configuration

The app uses an OpenAI-compatible endpoint configured in `config/ai.php`:

| Env Variable | Default | Description |
|---|---|---|
| `OPENAI_BASE_URI` | `https://api.openai.com/v1` | Any OpenAI-compatible chat-completions endpoint |
| `OPENAI_API_KEY` | — | API key |
| `OPENAI_MODEL` | `gpt-4o-mini` | Model that supports text + image + audio |
| `OPENAI_TIMEOUT` | `60` | Request timeout (seconds) |
| `OPENAI_MAX_RETRIES` | `2` | Retries on rate-limit / server errors |
| `OPENAI_TEMPERATURE` | `0.2` | Low temperature for deterministic intent extraction |
| `OPENAI_ENABLE_IMAGE` | `true` | Enable image modality |
| `OPENAI_ENABLE_AUDIO` | `true` | Enable audio modality |

### Price Table

The `config/ai.php` price table estimates cost per request. Update it to match your provider's billing:

```php
'prices' => [
    'default' => ['input' => 1.00, 'output' => 4.00, 'audio' => 4.00],
    'gpt-4o' => ['input' => 2.50, 'output' => 10.00, 'audio' => 40.00],
    // ...
],
```

View usage with:
```bash
php artisan ai:usage
php artisan ai:usage --days=7 --user=1
```

## Running Tests

```bash
# All tests
php artisan test

# Specific test suites
php artisan test --filter=ObservabilityTest
php artisan test --filter=BotCommandTest
php artisan test --filter=IntentExtractionTest
php artisan test --filter=MessagingPlatformTest
php artisan test --filter=WebhookIngressTest
```

Tests use an in-memory SQLite database (`RefreshDatabase` trait), so no external DB is needed.

## Key Design Decisions

1. **AI provider via `openai-php/laravel`** — standard SDK, configurable base URI for any OpenAI-compatible provider
2. **Multimodal input as content parts** — voice sent directly to the model (no STT)
3. **Structured output via JSON Schema** — `response_format: json_schema` for deterministic intent extraction
4. **Modular domain structure** — Interface-based isolation so AI, messaging, and finance don't leak across boundaries
5. **Laravel HTTP client for platform APIs** — no third-party bot SDKs; Telegram and Bale called directly
6. **Webhook security** — Telegram uses `secret_token` header; Bale uses unguessable path + optional IP allowlist
7. **Idempotent updates** — `(platform, update_id)` unique constraint prevents duplicate processing
8. **Queue for AI work** — webhook acks fast; heavy processing offloaded to the queue
9. **Pending interaction TTL** — stale clarification/confirmation prompts expire after 30 minutes
10. **Persian everywhere** — user-facing strings, AI prompts, dates, and digits all in Persian
11. **Observability** — dedicated log channels (`webhooks`, `messaging`, `ai`) + per-interaction UUID tracking + `ai_requests` telemetry
12. **Media validation** — MIME type, size, and dimension/duration checks before the model sees the bytes
13. **AI never writes to DB** — the model returns a validated DTO; persistence happens only after user confirmation
14. **Environment-driven config** — all secrets from `.env`; nothing hard-coded
15. **Artisan ops commands** — `bot:telegram` and `bot:bale` for webhook management and connection testing

## Known Limitations

- **Reporting queries deferred** — Questions like "این ماه چقدر خرج کردم؟" return a "not yet available" Persian message. The extension point is clean but the feature is not implemented.
- **No Mini App or web UI** — All interaction is through Telegram/Bale bots.
- **Cost estimates only** — The `ai:usage` command uses a manually-maintained price table; actual billing may differ.
- **Bale has no webhook secret** — Security relies on path obscurity and optional IP allowlisting.
- **Audio support depends on the model** — The configured model must accept audio input directly.
- **Forward-only migrations** — No rollback policy for MVP migrations.

## Recommended Next Steps

1. Deploy behind HTTPS with a process monitor (Supervisor) for the queue worker
2. Configure Redis for queue + cache in production
3. Set up log rotation and monitoring for the dedicated log channels
4. Implement the deferred reporting queries (section 14.1 in the tasks)
5. Add end-to-end smoke tests covering the full text/voice/image flow
6. Run `php artisan ai:usage` after real usage to validate cost estimates against invoices
