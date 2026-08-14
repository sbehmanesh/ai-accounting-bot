## Context

Greenfield Laravel project (PHP 8.3+, Laravel 11+, MySQL, Redis/Queue) — there is no application code yet, only `Docs/Bussiness-logic-ai-part.md` and this planning repo. See `proposal.md` for motivation and scope. The business brief specifies a multimodal Gemini architecture, but the user's hard constraint overrides it: the AI provider is an **OpenAI-compatible endpoint** consumed via the standard `openai-php/laravel` SDK, with voice sent directly to the model (no separate STT). The other hard constraints shaping the design: Telegram **and** Bale are the only UIs; everything user-facing is Persian with Jalali dates; bots need menu + reply + inline-keyboard confirmation flows; ops tooling (webhook setup + connection-test artisan commands); pervasive logging including per-interaction token usage for cost estimation.

Two external facts confirmed against the platform docs and bound the design:
- **Telegram Bot API** supports a `secret_token` echoed back as the `X-Telegram-Bot-Api-Secret-Token` request header, giving us a strong shared-secret webhook verification.
- **Bale Bot API** (`https://tapi.bale.ai/bot<token>/<method>`, per https://docs.bale.ai) is Telegram-shaped (same method names: `getMe`, `sendMessage`, `sendPhoto`, `sendVoice`, `getFile`, `setWebhook`, `getWebhookInfo`, `deleteWebhook`; same `reply_markup` with `ReplyKeyboardMarkup`/`InlineKeyboardMarkup`) but its `setWebhook` accepts **only** a `url` — there is **no secret-token mechanism**. This asymmetry drives the webhook-security decision below.

## Goals / Non-Goals

**Goals:**
- A clean, modular Laravel foundation where platform transport (Telegram/Bale), AI, media, conversation state, and finance persistence are isolated behind abstractions and independently testable.
- Swap the AI provider or add a platform without touching business logic.
- Deterministic business rules and persistence live in Laravel; the model only ever proposes a validated `TransactionIntent`.
- Operational confidence: signed/idempotent webhooks, friendly Persian errors, observability that yields a real cost estimate.
- Everything the user reads is Persian with Jalali dates; everything the model reads is Persian.

**Non-Goals:**
- No free-form Persian reporting queries (e.g. "این ماه چقدر خرج کردم؟") — §29 of the brief and the `transaction-confirmation` spec defer these to a later phase; we only leave a clean extension point.
- No Mini App, no separate STT/OCR pipeline, no LLM-generated SQL execution.
- No full finance domain (categories, budgets, multi-currency conversion, statements) — only enough to confirm an expense/income/debt and maintain basic counterparty balances.
- A *minimal* `/link` flow (link a second platform identity via a code) is in scope to satisfy the unified-identity spec; a polished multi-step account-management UX (unlink, profile editing, web-based linking) is deferred to a later phase.

## Decisions

### Decision 1 — AI provider via `openai-php/laravel`, configured against any OpenAI-compatible base URI
Depend on `openai-php/laravel` (the standard Laravel SDK for OpenAI-compatible providers). Configure `OPENAI_BASE_URI`, `OPENAI_API_KEY`, and a model in `config/ai.php`. All AI access goes through one app interface `MultimodalAI` (methods to build a chat-completions-style request from text+image+audio and return a parsed `AIResponse`), with a single concrete `OpenAiCompatibleAI` that wraps the SDK. Business logic depends on the interface, so another provider can replace it later. **Why over the brief's Gemini:** the user explicitly requires an OpenAI-compatible provider and the standard SDK; the SDK already handles auth, retries, and HTTP, so we avoid both a hand-rolled client and a provider-specific SDK. **Alternative considered:** calling the endpoint with Laravel HTTP Client only (brief's stated preference for platform APIs) — rejected for AI because the SDK gives us typed `usage` parsing, retry/backoff, and streaming hooks for free, while remaining provider-neutral.

### Decision 2 — Multimodal input as content parts; voice sent inline (no STT)
Build the request using the OpenAI chat-completions multimodal content shape: text as a text part, images as base64 image-url parts, and audio as an `input_audio` (base64) part. This sends voice *directly* to the model with no transcription stage, satisfying the "no STT" constraint and the spec scenario. The request DTO (`AIRequest`) holds an array of typed `ContentPart` values so new modalities are additive. **Why:** matches the OpenAI-compatible multimodal contract and keeps the brief's single-hop `media → model → intent` flow. **Trade-off:** correctness depends on the chosen model actually accepting audio input; the provider/model pair is the operator's responsibility and is checked by the connection/health path (Decision 11).

### Decision 3 — Structured output via JSON Schema (`response_format`) with validated-DTO fallback
Request structured JSON with a `response_format: { type: "json_schema", json_schema: … }` describing the `TransactionIntent` (intent, transaction_type enum, amount, currency, counterparty{name,confidence}, transaction_date, due_date?, description?, confidence, requires_confirmation, missing_information[]). The response is parsed into typed readonly PHP DTOs (`TransactionIntent`, `Counterparty`, etc.) and validated through a dedicated `IntentValidator` before any business logic runs. We **do not** trust `json_schema` strictness alone — every field is re-validated server-side (amount ≥ 0, enum membership, date parseability, confidence range) and malformed/invalid output is rejected with a friendly Persian retry prompt. No DTO library (e.g. spatie/laravel-data) is added; hand-rolled readonly DTOs + Laravel's `Validator` keep dependencies minimal per the brief. **Why:** typed DTOs satisfy the "no arbitrary arrays" rule and keep validation in Laravel (the source of truth), not the model.

### Decision 4 — Modular domain layout with Laravel conventions, not a rigid framework
Use a light modular layout under `app/`: `Domain/{User,Messaging,AI,Finance}` for models, DTOs, and platform implementations; `app/Services` for cross-cutting services (`JalaliDate`, `MediaDownloader`, `AiCostCalculator`); `app/Actions` for single-purpose use cases (`ResolveUserFromUpdate`, `HandleIncomingMessage`, `ConfirmTransaction`); `app/Jobs` for queued work. This follows the brief's suggested structure without over-engineering into a full module system. Platform code lives only in `Domain/Messaging/{Telegram,Bale}`; domain classes never branch on platform.

### Decision 5 — One `MessagingPlatform` interface, two HTTP-Client implementations
`MessagingPlatform` (interface) exposes: `verifyWebhook(Request): bool`, `parseUpdate(array): IncomingMessage`, `downloadMedia(IncomingMessage, MediaRef): string`, `sendText(chatId, text, ?Keyboard)`, `sendMessage(chatId, OutboundMessage)`, `answerCallback(callbackId, text)`, `setWebhook(url, secret?)`, `deleteWebhook()`, `getMe()`, `getWebhookInfo()`. `TelegramPlatform` and `BalePlatform` implement it with Laravel `Http`. `IncomingMessage` is the common normalized object (`platform`, `external_user_id`, `chat_id`, `message_id`, `text`, `media[]`, `reply_to_message`, `callback_query?`). Outbound keyboards are platform-neutral value objects (`ReplyKeyboard`, `InlineKeyboard`) that each implementation renders to its own `reply_markup` JSON — Telegram's native shape and Bale's identical `ReplyKeyboardMarkup`/`InlineKeyboardMarkup`. **Why over a Telegram/Bale SDK:** the brief requires it, and the two APIs are similar enough that one small HTTP client per platform is simpler than abstracting a third-party SDK's object model.

### Decision 6 — Asymmetric webhook security (Telegram secret-token; Bale URL+structure verification)
- **Telegram:** register a random `secret_token` via `setWebhook`; verify the `X-Telegram-Bot-Api-Secret-Token` header on every `POST /webhooks/telegram`. Reject and log unsigned/mismatched requests.
- **Bale:** `setWebhook` exposes no secret mechanism, so verification = (a) HTTPS + an unguessable webhook path segment, (b) structural validation that the payload is a real Bale `Update` (has `update_id` + exactly one of `message`/`callback_query`/… and a resolvable `from`), and (c) optionally an IP allowlist of Bale's egress IPs. **Why:** this is the strongest verification each platform actually offers; we do not pretend Bale has a secret it lacks.

### Decision 7 — Idempotency via a `webhook_updates` table + processed-state columns
Each inbound update is deduplicated by `(platform, external_update_id)` using a unique index on a `webhook_updates` table: insert the update id inside the webhook handler; a unique violation means redelivery and the handler short-circuits with 200 OK and no side effects. Confirmation callbacks are additionally idempotent via a status column on the pending transaction (`pending → confirmed`) guarded by an atomic transition, so a double-tapped confirm callback cannot create a duplicate. **Why over a cache lock:** a DB unique constraint survives restarts and gives a durable idempotency record; it also makes redelivery auditable.

### Decision 8 — Webhook acks fast; heavy work on the queue
The webhook handler verifies the signature, records `update_id` (idempotency), resolves the user, sends the Persian processing message "در حال بررسی پیام شما…", dispatches `ProcessIncomingMessage`, and returns 200 — all synchronously fast work. `ProcessIncomingMessage` (queue) does: normalize → resolve/download media → build `AIRequest` → call `MultimodalAI` → validate → then either ask a clarifying question (record pending interaction), present the confirm/edit/cancel inline keyboard (record pending transaction), or handle a follow-up against the pending interaction. **Why:** AI latency must not hold the webhook; the brief requires this and it keeps Telegram/Bale retries from piling up.

### Decision 9 — Conversation state: one pending interaction per user
A per-user `pending_interaction` record (type: `clarification` | `confirmation` | `edit`, the question asked, the partial intent JSON, an opaque token for inline `callback_data`, the selected `pending_field` for edits, `expires_at`, status). On each new message the action layer checks for an active, unexpired pending interaction and routes the message as a response to it before treating it as a new transaction. Pending interactions are cleared on resolution, cancel, supersession, or TTL expiry (configurable); creating a new one first supersedes any active row so at most one is outstanding per user. Conversation history (`conversation_messages`) stores role/platform/text-summary/timestamps/media-reference — never raw audio bytes. **Why:** the brief forbids a heavy agent framework; one row per user captures the "هفته بعد" follow-up case with zero ceremony, and the `edit` type lets the bot treat a reply as the answer to a specific field edit rather than a new transaction.

### Decision 10 — Persian + Jalali as first-class, centralized conversions
- All user-facing strings live in `lang/fa/messages.php` (Persian); logs may stay English.
- One `JalaliDate` service centralizes Jalali↔Gregorian conversion (Gregorian stored internally, Jalali rendered only at the user boundary) and Persian-digit/amount formatting. Round-trip stability is asserted by a unit test.
- We add the focused, well-tested `morilog/jalali` package as the conversion engine. **Why:** hand-rolling a Jalali calendar algorithm is error-prone and the spec demands deterministic round-trip stability; this single-purpose dependency is "necessary" in the sense the brief cares about (no heavy/multi-purpose framework). Persian-digit normalization (fa→ASCII) is a tiny helper reused for amount parsing.

### Decision 11 — Observability: structured logging everywhere + per-interaction token cost
- A `LogContext` pattern (per-request/contextual `Log::withContext([...])`) plus dedicated channels in `config/logging.php` (e.g. `messaging`, `ai`, `webhooks`) so debugging each part is isolated.
- Every `MultimodalAI` call records an `ai_requests` row: provider, model, request type (text/image/audio/multimodal), latency, success/failure, `prompt_tokens`, `completion_tokens`, `total_tokens`, and `estimated_cost` from a configurable per-(model, modality) price table in `config/ai.php` (`AiCostCalculator`). The `usage` block comes from the SDK response.
- An artisan `ai:usage` command sums `total_tokens` and `estimated_cost` over a window (optionally per user) to give the operator the cost estimate they asked for.
- Raw audio is never logged (only that a voice message occurred + its Media reference).

### Decision 12 — Media: validate, download to temp disk, keep metadata + `external_file_id`, never permanent
A `Media` model records `user_id`, `platform`, `type`, `mime_type`, `size`, `duration?`, `external_file_id`, `storage_path`, `metadata`. Downloads go to a dedicated `media-tmp` Storage disk and are cleaned by a scheduled task per a retention policy; the platform `external_file_id` is retained so media can be re-fetched within the platform's validity window (Bale file links are valid ~1h; Telegram `file_id` is reusable). MIME is checked both by declared type and by content sniffing (`finfo`); size and dimension/duration caps are enforced; mismatched/disguised MIME is rejected before the model ever sees it.

### Decision 13 — Confirmation → Laravel persistence + basic counterparty balances
The inline confirm callback drives `ConfirmTransaction`, which re-validates the final intent and persists through Laravel business logic (transactional). Confirmed `loan_given`/`loan_received`/repayments mutate a lightweight per-counterparty balance (`counterparty_balances`: amount owed to user, amount user owes); `expense`/`income`/`transfer` simply persist. A `/balance` (Persian "باقی‌مانده") menu command renders the summary in Persian/Jalali. The model never writes to the DB.

### Decision 14 — Structured edit via a field-picker keyboard, single-field merge
Editing a proposed transaction uses a **deterministic inline field picker**, not free-text field interpretation. Tapping "ویرایش" sends an inline keyboard (مبلغ / تاریخ / طرف حساب / نوع / توضیحات / لغو); each button's `callback_data` is `tx|edit_field|<token>|<field>`, resolving to the reference pending interaction plus the selected field. The field tap supersedes the confirmation with an `edit` pending interaction (reference intent + `pending_field`); the user's next message (text or voice) is answered against a field-scoped AI context ("extract only «مبلغ» from this reply"), and **only that field** is extracted, merged onto the reference intent's array, and re-validated server-side (`IntentValidator`) — drift on any other field the model returns is discarded. A usable answer resolves the edit and presents a fresh confirmation (so multiple edits compose); an unusable answer (missing value, `unknown` type, failed re-validation) re-asks for the same field. Nothing persists until an explicit confirm tap. Stale taps on a superseded token report expiry. **Why over reply-sniffing or free-text "which field?" parsing:** field selection is deterministic (no model call to interpret "کدوم بخش"), and patching one field onto a re-validated reference intent is immune to model drift corrupting fields the user never touched — the two failure modes that made the free-text approach fragile.

### Decision 14 — Config & secrets fully environment-driven
`config/ai.php` (base_uri, key, model, timeout, retries, modality flags, price table) and `config/messaging.php` (per-platform token, webhook url/secret/path, webhook IP allowlist, media size/MIME limits). `.env` holds all secrets; no hard-coded secrets anywhere.

### Decision 15 — Artisan ops commands
`bot:telegram {webhook-set|webhook-remove|test-connection}` and `bot:bale {webhook-set|webhook-remove|test-connection}`. `test-connection` calls `getMe` and prints the bot username/id or exits non-zero with the platform error; `webhook-set/remove` call `setWebhook`/`deleteWebhook` and print the confirmed `getWebhookInfo`.

## Risks / Trade-offs

- **[Chosen model may not accept audio]** → The "no STT" design only works with a model whose OpenAI-compatible endpoint ingests audio. Mitigation: keep audio behind the `MultimodalAI` interface; the provider/model is operator-configured and exercised by `bot:* test-connection` plus an AI smoke test. If audio is unsupported, swapping the model is the fix, not a rewrite.
- **[Bale has no webhook secret]** → Higher spoofing surface than Telegram. Mitigation: unguessable webhook path, strict structural validation of the `Update`, optional IP allowlist; treat all input as untrusted regardless.
- **[JSON Schema strict mode not supported by some compatible endpoints]** → `response_format: json_schema` may be ignored. Mitigation: prompt-level JSON instructions + mandatory server-side `IntentValidator`; invalid output never reaches the DB (graceful Persian retry).
- **[Webhook redelivery / double-tap confirm]** → Duplicate transactions or double balances. Mitigation: `webhook_updates` unique constraint + atomic `pending→confirmed` transition (Decision 7), covered by tests.
- **[Cost estimate drift]** → Estimated cost depends on a manually-maintained price table and may diverge from the real invoice. Mitigation: clearly label as an estimate; prices are config; `ai:usage` is a planning aid, not billing.
- **[morilog/jalali dependency]** → Adds one package against the "avoid packages" guidance. Mitigation: it is single-purpose and removes a class of correctness bugs; acceptable trade-off documented here.
- **[Queue dependency for core flow]** → If the queue worker is down, users get the "در حال بررسی…" message and no result. Mitigation: reliable `redis`/database queue, failed-job retention, and monitoring hooks in logs; the webhook itself stays healthy because it acks fast.

## Migration Plan

Greenfield — there is nothing to migrate. Deploy order:
1. Provision env (`APP_KEY`, DB, Redis, `OPENAI_*`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_WEBHOOK_SECRET`, `BALE_BOT_TOKEN`).
2. `php artisan migrate` (creates all tables incl. `webhook_updates`).
3. Configure the queue worker (`php artisan queue:work redis --tries=3 --backoff=…`) and the `media-tmp` cleanup scheduler.
4. Expose `POST /webhooks/telegram` and `POST /webhooks/bale` over HTTPS (Telegram accepts any HTTPS port; Bale requires 443 or 88).
5. `php artisan bot:telegram webhook-set` and `php artisan bot:bale webhook-set`; verify with each platform's `test-connection`.
6. Smoke-test a text transaction end-to-end (extract → confirm → persist → balance), then voice, then image.

**Rollback:** since this is the initial application, rollback = un-deploy the release and run `bot:{platform} webhook-remove`. Migrations are forward-only for the MVP (no down-policy complexity needed yet).

## Open Questions

- **Account-linking UX** — resolved: a minimal `/link` code flow is in scope (satisfies the unified-identity spec's linking scenarios and the "already-owned" refusal). A richer account-management UX is deferred. This does not change the data model.
- **AI request timeouts/retry values and the modality price table** are operator-tunable config decided at deploy time, not now.
- **Scheduled cleanup cadence for `media-tmp`** — pick a sensible default (e.g. hourly, files older than 1h) and confirm during ops setup; does not affect the design.
