# Tasks — ai-finance-assistant-mvp

Implementation checklist. See `proposal.md` (what/why), `specs/` (requirements), and `design.md` (decisions/how). Ordered by dependency. Each task is small and verifiable.

## 1. Project scaffold & dependencies

- [x] 1.1 Confirm/initialize the Laravel 11+ app (PHP 8.3+) in the repo root; verify `php artisan` boots with a MySQL + Redis connection configured in `.env`.
- [x] 1.2 Add `openai-php/laravel` via Composer and publish its config; alias it under `config/ai.php` so the app talks only to our `MultimodalAI` interface (Decision 1).
- [x] 1.3 Add `morilog/jalali` (Jalali engine for the centralized `JalaliDate` service, Decision 10).
- [x] 1.4 Create the modular directory skeleton: `app/Domain/{User,Messaging,AI,Finance}`, `app/Services`, `app/Actions`, `app/Jobs`, `app/DTOs`, and an `Ai/Prompts` location (Decision 4).
- [x] 1.5 Set up Pest/PHPUnit test bootstrap and a base `TestCase` with a refresh-migrations trait; add a `Helpers`/factory foundation for tests.

## 2. Configuration & localization foundation

- [x] 2.1 Write `config/ai.php`: `base_uri`, `api_key`, `model`, `timeout`, `max_retries`, modality flags (`text`/`image`/`audio`), and the per-(model, modality) price table consumed by `AiCostCalculator` (Decision 11).
- [x] 2.2 Write `config/messaging.php`: per-platform (`telegram`, `bale`) `bot_token`, `webhook_url`, `webhook_path`, `webhook_secret` (Telegram), `webhook_ip_allowlist` (Bale), and media limits (`max_size`, `allowed_mime`, `max_duration`, `max_dimensions`) (Decisions 6, 12, 14).
- [x] 2.3 Add all required env keys to `.env.example` (`OPENAI_BASE_URI`, `OPENAI_API_KEY`, `OPENAI_MODEL`, `OPENAI_TIMEOUT`, `OPENAI_MAX_RETRIES`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_WEBHOOK_SECRET`, `BALE_BOT_TOKEN`, `MESSAGING_WEBHOOK_BASE_URL`, etc.); ensure no secret is hard-coded.
- [x] 2.4 Create `lang/fa/messages.php` with the full Persian string catalog: greetings, `/start`, `/help`, processing state ("در حال بررسی پیام شما…"), confirmation labels ("تأیید"/"ویرایش"/"لغو"), clarifications, errors, balance summary, not-yet-implemented reporting reply (spec: persian-localization, transaction-confirmation).
- [x] 2.5 Configure dedicated log channels in `config/logging.php` (`webhooks`, `messaging`, `ai`) and set Laravel default locale to `fa`.

## 3. Database migrations & models

- [x] 3.1 `users` migration/model — platform-independent internal user (id, name?, created_at…); no platform id on this table (spec: unified-identity).
- [x] 3.2 `messaging_accounts` — `user_id` FK, `platform` enum, `external_user_id`, `username`, `display_name`, `metadata` json; unique `(platform, external_user_id)`; relation to `users` (Decision 4; spec: unified-identity).
- [x] 3.3 `webhook_updates` — `platform`, `external_update_id`, `payload_hash?`, `processed_at`; unique `(platform, external_update_id)` for idempotency (Decision 7; spec: messaging-platforms idempotency).
- [x] 3.4 `media` — `user_id`, `platform`, `type` (audio/image), `mime_type`, `size`, `duration`, `external_file_id`, `storage_path`, `metadata` json (spec: media-handling).
- [x] 3.5 `conversations` + `conversation_messages` — per-user conversation, messages with role/platform/text_summary/timestamps/media_id (nullable FK); never stores raw audio (spec: conversation-context).
- [x] 3.6 `pending_interactions` — `user_id`, `type` (clarification/confirmation), `question`, `partial_intent` json, `token` (opaque, for `callback_data`), `status`, `expires_at` (Decision 9; spec: conversation-context).
- [x] 3.7 Finance tables: `transactions` (user_id, type enum extensible, amount, currency, counterparty?, transaction_date, due_date?, description?, source interaction, created_at) and `counterparty_balances` (user_id, counterparty_name, owed_to_user, owed_by_user) (Decision 13; spec: transaction-confirmation).
- [x] 3.8 `ai_requests` — user_id?, provider, model, request_type, latency_ms, success, prompt_tokens, completion_tokens, total_tokens, estimated_cost, error?, created_at; indexes for the `ai:usage` query (Decision 11; spec: observability).
- [x] 3.9 `link_codes` — for the minimal `/link` flow (code, user_id, expires_at, consumed_at) (Decision 13/Non-Goals; spec: unified-identity linking).
- [x] 3.10 Add Eloquent models with casts (`enum` via native PHP enum + cast, json→array), strict typing, fillable guards, and the key relationships; no mass-assignment of platform/AI-derived data without explicit assignment.

## 4. Persian / Jalali & formatting services

- [x] 4.1 Implement `app/Services/JalaliDate.php`: `toJalali(Carbon)`, `fromJalali(string): Carbon`, and `formatJalali(...)` for user-facing dates; centralize all Jalali↔Gregorian conversion here (Decision 10; spec: persian-localization).
- [x] 4.2 Implement Persian-digit helpers: `toPersianDigits`, `normalizePersianDigitsToAscii` (for amount parsing) and amount/currency rendering (`formatAmount(IRR)` → Persian digits) (spec: persian-localization).
- [x] 4.3 Unit test: round-trip stability Gregorian→Jalali→Gregorian equals original; Persian-digit normalization is idempotent (spec: persian-localization scenarios).

## 5. Unified identity

- [x] 5.1 Implement `ResolveUserFromUpdate` action: given `(platform, external_user_id, username, display_name)`, upsert the internal user + messaging account, returning the internal `User`; uniqueness enforced by DB (spec: unified-identity scenarios).
- [x] 5.2 Implement display-name/username refresh on returning users without affecting identity (spec: unified-identity metadata scenario).
- [x] 5.3 Implement the link mechanism + refusal: link a free platform identity, refuse an already-owned identity (returns the Persian "already connected" message) (spec: unified-identity linking scenarios).
- [x] 5.4 Implement the minimal `/link` flow: generate a short-lived code on platform A, redeem it on platform B to attach a `messaging_accounts` row (Decision 13; spec: unified-identity).
- [x] 5.5 Tests: new-user creation, returning-user no-dup, same-person-across-platforms link, duplicate-link refusal, unresolvable-update logged-and-skipped.

## 6. Messaging abstraction + Telegram + Bale

- [x] 6.1 Define the `MessagingPlatform` interface and platform-neutral value objects: `IncomingMessage`, `MediaRef`, `ReplyKeyboard`, `InlineKeyboard`, `OutboundMessage`, `CallbackQuery` (Decision 5; spec: messaging-platforms).
- [x] 6.2 Implement `TelegramPlatform` over Laravel `Http`: `setWebhook`/`deleteWebhook`/`getWebhookInfo` (with `secret_token`), `getMe`, `sendMessage`/`sendPhoto`/`sendVoice`, `getFile`+download, `answerCallbackQuery`, and rendering of reply/inline keyboards to Telegram `reply_markup` (spec: messaging-platforms).
- [x] 6.3 Implement `BalePlatform` over Laravel `Http` against `https://tapi.bale.ai/bot<token>/<method>`: same method surface (`setWebhook(url)`, `deleteWebhook`, `getWebhookInfo`, `getMe`, `sendMessage`, `sendPhoto`, `sendVoice`, `getFile`+download via `tapi.bale.ai/file/bot<token>/<path>`), rendering `ReplyKeyboardMarkup`/`InlineKeyboardMarkup` (Decision 5; spec: messaging-platforms; docs.bale.ai).
- [x] 6.4 Implement `verifyWebhook` per platform: Telegram = `X-Telegram-Bot-Api-Secret-Token` header check; Bale = unguessable path + structural `Update` validation + optional IP allowlist (Decision 6; spec: messaging-platforms signature scenarios).
- [x] 6.5 Implement `parseUpdate` for both: text, voice/audio, photo (+caption), and `callback_query` (with `callback_data`) → normalized `IncomingMessage`; reject unresolvable/sparse updates with a log (spec: messaging-platforms parsing scenarios; unified-identity unresolvable scenario).
- [x] 6.6 Bind the active platform per route via a small resolver/container service so domain code depends only on `MessagingPlatform`.
- [x] 6.7 Tests: Telegram update parse (text/voice/photo+caption/callback), Bale update parse, keyboard rendering shape, unresolvable-update skip.

## 7. Webhook ingress, idempotency & queue

- [x] 7.1 Add routes `POST /webhooks/telegram` and `POST /webhooks/bale` (spec: messaging-platforms; brief §23); protect with rate limiting and the per-platform `verifyWebhook` (Decision 6).
- [x] 7.2 Implement the webhook controller: verify → record `(platform, external_update_id)` in `webhook_updates` (unique → skip redelivery with 200) → resolve user → send Persian "در حال بررسی پیام شما…" → dispatch `ProcessIncomingMessage` → return 200 fast (Decisions 7, 8; spec: messaging-platforms quick-ack + idempotency scenarios).
- [x] 7.3 Implement `ProcessIncomingMessage` job (queue) orchestrating: normalize → resolve/download media → build AI request → call `MultimodalAI` → validate → route to clarification/confirmation/follow-up (Decisions 2, 8; brief §15/§17).
- [x] 7.4 Wire the queue (Redis/database), set `tries`/`backoff`, configure failed-job retention, and add a `media-tmp` cleanup scheduler (Decisions 8, 12).
- [x] 7.5 Tests: idempotent redelivery (no duplicate side effects), signature rejection, fast-ack behavior, job dispatch.

## 8. Media handling

- [x] 8.1 Implement `MediaDownloader` service: download to the `media-tmp` disk via the platform `downloadMedia`, create the `Media` record linked to the resolved user, retain `external_file_id` (Decision 12; spec: media-handling).
- [x] 8.2 Enforce validation before the model sees media: declared MIME vs `finfo` content sniff, size cap, duration/dimension caps; reject disguised/oversized/unsupported with a Persian message + log (spec: media-handling validation scenarios).
- [x] 8.3 Implement the retention/cleanup: keep metadata + `external_file_id`, remove local temp files per policy; never log raw audio bytes (Decision 12; spec: media-handling, observability).
- [x] 8.4 Tests: image from Telegram and from Bale converge to one Media shape; oversized/disguised MIME rejected; ownership recorded on the resolved user.

## 9. AI abstraction, OpenAI-compatible provider & structured intent

- [x] 9.1 Define `MultimodalAI` interface and the `AIRequest`/`AIResponse`/`ContentPart` DTOs (text/image-base64/audio-base64) so new modalities are additive (Decisions 1, 2; spec: ai-intent-extraction).
- [x] 9.2 Define `TransactionIntent`, `Counterparty`, and supporting DTOs as typed readonly objects; implement a `TransactionType` enum (`expense`, `income`, `loan_given`, `loan_received`, `debt_repayment`, `receivable_repayment`, `transfer`, `unknown`) designed to be extended (Decisions 1, 3; spec: ai-intent-extraction).
- [x] 9.3 Implement `OpenAiCompatibleAI` wrapping the `openai-php/laravel` client, configured by `config/ai.php`; build multimodal content parts (image+text, audio+text) and send voice directly with no STT (Decisions 1, 2; spec: ai-intent-extraction no-STT scenarios).
- [x] 9.4 Implement `TransactionAnalysisPrompt` in `app/AI/Prompts/` (not in controllers): Persian conversational/colloquial understanding, entity/date extraction, ambiguity detection, no fabricated values, observed/inferred/uncertain distinction, structured JSON, confidence (spec: ai-intent-extraction prompt scenario; brief §25).
- [x] 9.5 Request structured output via `response_format: json_schema` for the intent schema; implement `IntentValidator` that re-validates every field (amount, enum, dates, confidence, missing_information) regardless of model adherence (Decision 3; spec: ai-intent-extraction validate scenario).
- [x] 9.6 Parse validated responses into the DTOs; reject malformed/invalid JSON → log + ask the user in Persian to retry, never persist (spec: ai-intent-extraction validate + ambiguity scenarios).
- [x] 9.7 Implement ambiguity handling: `requires_confirmation=true` + `missing_information[]` → system asks a Persian clarifying question instead of confirming (spec: ai-intent-extraction ambiguity scenario).
- [x] 9.8 Provider error handling: timeout, rate limit, malformed response, unsupported media → retry within `max_retries`/backoff, then friendly Persian message; no internal details exposed (spec: ai-intent-extraction provider-error scenario).
- [x] 9.9 Guarantee the AI layer never writes to the DB — persistence only via Laravel actions after validation + confirmation (Decision 13; spec: ai-intent-extraction "never let AI write").
- [x] 9.10 Tests (mocked OpenAI-compatible client): success, malformed JSON, timeout, rate-limit, invalid schema, ambiguous transaction ("به علی پول دادم"), and Persian extraction examples (امروز ۵۰۰ هزار تومن به علی قرض دادم / رضا ۲ میلیون بهم قرض داد / امروز ۳۰۰ هزار تومن برای تاکسی دادم / loan with due date).

## 10. Conversation context & pending interactions

- [x] 10.1 Implement per-user conversation/message persistence; record each turn (role/platform/text_summary/media reference) without raw audio (spec: conversation-context history scenario).
- [x] 10.2 Implement `pending_interactions` lifecycle: record on clarify/confirm, resolve on answer/confirm, clear on cancel/supersede, expire past TTL (Decision 9; spec: conversation-context clearing scenarios).
- [x] 10.3 Implement follow-up routing: on a new message, check for an active unexpired pending interaction and treat the message as its answer before a fresh extraction (e.g. "هفته بعد" → supplies the due date) (Decision 9; spec: conversation-context).
- [x] 10.4 Tests: multi-message flow ("۵۰۰ هزار تومن به علی قرض دادم" → "کی پس میده؟" → "هفته بعد"); pending state cleared on resolution; expired pending state ignored.

## 11. Transaction confirmation & counterparty balances

- [x] 11.1 Implement confirmation presentation: Persian summary (amount, type, counterparty, Jalali date, Persian digits) with inline keyboard "تأیید"/"ویرایش"/"لغو"; `callback_data` carries the pending token (spec: transaction-confirmation).
- [x] 11.2 Implement confirm callback → `ConfirmTransaction`: re-validate final intent, persist transaction via Laravel (transactional), atomic `pending→confirmed` transition so repeated callbacks cannot duplicate (Decisions 7, 13; spec: transaction-confirmation idempotency).
- [x] 11.3 Implement counterparty balance updates for `loan_given`/`loan_received`/`debt_repayment`/`receivable_repayment` on confirm (spec: transaction-confirmation balance scenario).
- [x] 11.4 Implement edit flow: tapping "ویرایش" shows an inline field-picker keyboard (مبلغ/تاریخ/طرف حساب/نوع/توضیحات/لغو); a field tap supersedes the confirmation with an `edit` pending interaction carrying the reference intent + selected field; the user's next text/voice reply is answered against a field-scoped AI context, only that field is merged onto the reference intent and re-validated (drift on other fields discarded); a usable answer re-presents the confirmation, an unusable answer re-asks for the same field; multiple edits compose; stale taps report expiry (Decision 14; spec: transaction-confirmation edit scenarios).
- [x] 11.5 Implement cancel: discard pending transaction without persisting, clear pending interaction, Persian ack (spec: transaction-confirmation cancel scenario).
- [x] 11.6 Implement `/balance` (Persian "باقی‌مانده") menu/reply command rendering a simple Persian/Jalali summary of outstanding debts owed to and by the user (Decision 13; spec: transaction-confirmation balance scenario).
- [x] 11.7 Implement menu/reply commands: `/start`, `/help` (Persian + show reply keyboard), and the primary reply keyboard (Persian) on bot open/return (spec: messaging-platforms menu/reply + reply-keyboard scenarios).
- [x] 11.8 Implement reporting-query deferral: queries like "این ماه چقدر خرج کردم؟" get the Persian "not yet available" reply without failing; leave a clean extension point (Decision 13; spec: transaction-confirmation reporting-deferred).
- [x] 11.9 Tests: confirm expense (voice) and loan, balance updates, idempotent double-confirm, edit re-entry, cancel clears state, ambiguous intent → clarification not confirmation.
- [x] 11.10 Tests (structured edit): callback payload round-trips the `field` segment; edit tap presents the field-picker keyboard; field tap supersedes confirmation with an `edit` pending; answer patches only the target field (model drift on other fields discarded); counterparty answer carries the counterparty object; unusable/null/`unknown` answers re-ask for the same field; multiple edits compose then explicit confirm persists the final intent; stale field tap reports expiry (spec: transaction-confirmation edit scenarios; Decision 14).

## 12. Observability (logging + token/cost)

- [x] 12.1 Add structured, contextual logging across webhook ingress, messaging, media, AI, and confirmation actions using the dedicated channels and a `Log::withContext` per interaction (Decision 11; brief §19).
- [x] 12.2 Record an `ai_requests` row per `MultimodalAI` call (provider, model, request_type, latency, success/failure, token usage from the SDK response) (Decision 11; spec: observability).
- [x] 12.3 Implement `AiCostCalculator` using the `config/ai.php` price table to store `estimated_cost` per interaction; confirm raw audio is never logged (Decision 11; spec: observability).
- [x] 12.4 Implement `ai:usage` artisan command to sum `total_tokens` and `estimated_cost` over a window, optionally per user (Decision 11; user requirement).
- [x] 12.5 Tests: `ai_requests` recorded with token usage; cost calculation correct; `ai:usage` aggregates as expected.

## 13. Artisan ops commands

- [x] 13.1 `bot:telegram {webhook-set|webhook-remove|test-connection}`: set/remove via `setWebhook`/`deleteWebhook` (+ `secret_token`), print confirmed `getWebhookInfo`; `test-connection` calls `getMe` and prints username/id or exits non-zero with the platform error (Decision 15; spec: messaging-platforms artisan scenarios).
- [x] 13.2 `bot:bale {webhook-set|webhook-remove|test-connection}`: same surface against `tapi.bale.ai` (`setWebhook(url)`, `deleteWebhook`, `getWebhookInfo`, `getMe`) (Decision 15; spec: messaging-platforms).
- [x] 13.3 Tests: successful connection-test output; invalid-token path exits non-zero; webhook-set/remove round-trip (against a mocked HTTP client).

## 14. End-to-end verification & polish

- [x] 14.1 End-to-end smoke (test or scripted): text transaction → confirm → persist → `/balance`; then a voice path; then an image/receipt path.
- [x] 14.2 Verify Definition of Done from brief §31 item-by-item (migrations run, both webhooks work, unified identity, text/voice/image processed, structured intents validated, ambiguity clarifies, conversation follow-ups work, AI logged with token usage, secrets env-driven, queue works, tests green, no business logic in controllers/webhooks, provider isolated behind `MultimodalAI`).
- [x] 14.3 Run static analysis/linting if configured (Pint/PHPStan); fix findings.
- [x] 14.4 Write the project README covering: architecture summary, files created/modified, DB schema summary, required env vars, how to configure Telegram & Bale webhooks and the AI provider, how to run the app + queue worker, how to run tests, known limitations, recommended next step (brief §32 final output list).
