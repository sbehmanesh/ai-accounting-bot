## Why

This is a greenfield Laravel project. There is no application code yet — only this planning repo and the business-logic brief in `Docs/Bussiness-logic-ai-part.md`. We need a clean, production-capable MVP foundation for a Persian-language personal finance assistant whose only user interface is two messenger bots (Telegram and Bale). Users send text, voice, or images describing a transaction; a multimodal LLM extracts a structured intent; Laravel validates, persists, and asks for confirmation. The user has refined the brief with four hard constraints: use an OpenAI-compatible LLM (not Gemini) via the standard Laravel OpenAI SDK, make the entire UI Persian with Jalali dates, give the bots menus/reply/inline-keyboard confirmation flows for expenses/income/debts, and add operational tooling (webhook setup + connection-test artisan commands) plus pervasive logging including per-interaction token usage for cost estimation.

## What Changes

- **BREAKING / foundational**: Introduce the entire Laravel application from scratch — modular domain layout, migrations, models, queue, config, and tests.
- Introduce a unified, platform-independent user identity model (`users` + `messaging_accounts`) so the same real person can connect both their Telegram and Bale identities to one internal account. No user is identified solely by a platform ID.
- Introduce a `MessagingPlatform` abstraction and two implementations (Telegram, Bale) supporting webhooks, update parsing, text/voice/photo, reply keyboards, inline keyboards, menu + reply commands, media download, signature security, and idempotent update processing. Bale integration follows https://docs.bale.ai.
- Introduce a generic `Media` abstraction that normalizes Telegram/Bale audio and image payloads (metadata, MIME/size validation, temporary storage, `external_file_id`); large media is not kept permanently.
- Introduce a `MultimodalAI` abstraction backed by an **OpenAI-compatible provider** through the standard `openai-php/laravel` SDK (configurable `base_uri`, model, timeout, retries). The provider must accept text + image + audio inputs natively; voice is sent directly to the model — **no separate STT pipeline**.
- Introduce structured `TransactionIntent` DTOs (validated, schema-driven JSON) covering `expense`, `income`, `loan_given`, `loan_received`, `debt_repayment`, `receivable_repayment`, `transfer`, `unknown`, plus ambiguity/missing-information signals and confidence. Extensible to new transaction types.
- Introduce a persistent, simple conversation-state system so follow-up messages (e.g. "هفته بعد" answering a pending "کی پس میده؟") resolve against the prior interaction.
- Introduce a confirmation UX: for transactions the app asks the user to confirm an expense/income/debt via reply keyboard + inline-keyboard buttons (confirm / edit / cancel), plus menu and reply commands. Confirmed transactions are persisted; basic counterparty debt and receivable balances are tracked. Read/reporting queries (§29) are explicitly deferred to a later phase.
- Introduce Persian localization as a first-class behavior: all user-facing text is Persian, dates shown to users are Jalali, and the AI prompt operates on Persian conversational input including colloquial speech. Jalali↔Gregorian conversion is centralized and reusable.
- Introduce observability: structured logging across all app parts for debugging, plus AI operation telemetry (provider, model, request type, latency, success/failure, **per-interaction total token usage** and estimated cost). Raw audio is never logged.
- Introduce artisan ops commands: set/unset webhook and test bot connection for Telegram and for Bale.
- Environment-driven secrets and model config (`config/ai.php`, `config/messaging.php`); no hard-coded secrets.

## Capabilities

### New Capabilities
- `unified-identity`: Platform-independent internal users with connected Telegram/Bale messaging accounts; uniqueness per platform; resolving an incoming update to one internal user.
- `messaging-platforms`: Telegram and Bale transport behind a common `MessagingPlatform` abstraction — webhooks (signature security, idempotency), update parsing, text/voice/photo handling, reply + inline keyboards, menu and reply commands, media download, and the artisan webhook/connection-test commands.
- `media-handling`: Generic, platform-normalized media abstraction for audio and image (metadata, MIME/size validation, temporary storage, `external_file_id`); no permanent large-file storage.
- `ai-intent-extraction`: `MultimodalAI` abstraction over an OpenAI-compatible provider (text + image + audio, no STT), structured `TransactionIntent` JSON output, response validation, ambiguity/missing-info handling, confidence, and a dedicated prompt architecture for Persian.
- `conversation-context`: Simple persistent conversation state that associates follow-up messages with the pending interaction.
- `transaction-confirmation`: Confirmation UX (reply + inline keyboards, menu/reply commands) for expense/income/debt; persisting confirmed transactions; basic counterparty debt/receivable balances. Reporting queries deferred.
- `persian-localization`: All user-facing text in Persian, Jalali dates for users, centralized Jalali↔Gregorian conversion.
- `observability`: Pervasive structured logging for debugging across all parts, AI telemetry (latency, failures, per-interaction token usage + estimated cost), and no raw-audio logging.

### Modified Capabilities
<!-- None — greenfield project, no existing specs in openspec/specs/. -->

## Impact

- **New code**: Entire Laravel app under `app/` (Domain modules, Services, Actions, DTOs, Jobs, Models, Http, Providers), `routes/web.php`/`api.php` webhook routes, database migrations, config files.
- **New dependencies**: `openai-php/laravel` (standard Laravel SDK for OpenAI-compatible providers); Laravel core (HTTP client, Queue, Redis where useful). No third-party Telegram/Bale SDK or Gemini SDK — platform APIs are called via Laravel's HTTP client per the brief, with the OpenAI SDK as the only AI client.
- **External systems**: Telegram Bot API, Bale Bot API (https://docs.bale.ai), an OpenAI-compatible LLM endpoint, MySQL, Redis/Queue.
- **APIs**: Two webhook endpoints — `POST /webhooks/telegram`, `POST /webhooks/bale`. No other public APIs for the MVP.
- **New artisan commands**: webhook setup/teardown and connection-test commands for both platforms.
- **Database**: New tables including `users`, `messaging_accounts`, `conversations`, `conversation_messages`, `media`, `ai_requests` (and minimal transaction/counterparty tables to support confirmation + basic balances).
