## Context

`OpenAiCompatibleAI::toResponse()` receives the raw `$created` SDK response object and produces an `AIResponse` DTO with `rawContent` (the extracted `choices[0].message.content` string), token counts, and latency. `RecordAiRequest` then persists these to `ai_requests`. The `rawContent` is the validated/parsed JSON string — not the full provider envelope. Currently, `RecordAiRequest` has no access to the full `$created` object.

The `ai_requests` table stores telemetry with a nullable `error` column for failures. A `raw_response` JSON column would be a natural extension — nullable, unindexed, and populated only when the flag is on.

## Goals / Non-Goals

**Goals:**
- Store the full `$created->toArray()` as a JSON column in the existing `ai_requests` row
- Gate the storage behind `LLM_STORE_RAW_RESPONSE=true`
- Keep the write path zero-overhead when the flag is off (no JSON encoding, no extra data)
- Thread the raw payload through `AIResponse` so `RecordAiRequest` can access it without touching the AI domain layer

**Non-Goals:**
- No querying or indexing of `raw_response` — it's a debug column, not a query surface
- No logging of raw request payloads (system prompts, user messages, media)
- No changes to the `ai:usage` command or `AiCostCalculator`
- No changes to the `HandleIncomingMessage` orchestration

## Decisions

**Decision 1: Carry the raw payload in `AIResponse` DTO, not as a separate parameter**

Currently `AIResponse` carries `rawContent` (the `choices[0].message.content` string). Adding an optional `rawProviderPayload` field (nullable array) keeps the DTO the single source of truth for everything the AI layer produced. `RecordAiRequest` already receives `AIResponse` — it just reads the new field when the flag is on.

*Alternative considered*: Pass the raw payload as a separate parameter to `RecordAiRequest::record()`. Rejected because it would require changing every call site in `HandleIncomingMessage` (6+ calls, including `recordFailure`).

**Decision 2: Encode the JSON in `OpenAiCompatibleAI::toResponse()`, store a `?array` in the DTO**

The `$created` object is an SDK type. Converting it to an array in `toResponse()` via `$created->toArray()` keeps the DTO framework-agnostic (it holds a plain PHP array, not an SDK object). The `RecordAiRequest` action then does `json_encode()` only when writing to the DB — which is the right place for persistence concerns.

*Alternative considered*: Store raw JSON string in the DTO. Rejected because `RecordAiRequest` may need to serialize differently for different DB drivers, and keeping it as an array is more flexible.

**Decision 3: Skip encoding entirely when the flag is off**

The check `if (config('ai.store_raw_response', false))` happens in `toResponse()` before `$created->toArray()`. When disabled, the DTO's `rawProviderPayload` stays null and no array conversion or JSON serialization happens anywhere in the write path. This satisfies the "zero overhead when disabled" requirement.

**Decision 4: Use `config('ai.store_raw_response')`, not `config('logging.llm_raw_response')`**

The flag controls data storage behavior, not logging. The `config/ai.php` file already houses all AI-related configuration (provider, model, pricing, retries). Adding `store_raw_response` there keeps AI config in one place.

**Decision 5: `raw_response` column type: `json` (nullable)**

MySQL/PostgreSQL/SQLite all support JSON columns. A `json` cast in the Eloquent model means `$aiRequest->raw_response` returns a decoded array and `->create(['raw_response' => $array])` auto-encodes. No manual `json_encode`/`json_decode` needed in `RecordAiRequest`.

*Alternative considered*: `text` column. Rejected because `json` provides validation and native query functions if ever needed.

**Decision 6: No index on `raw_response`**

The column is for debugging, not querying. Adding an index on a large JSON column would slow down writes and bloat the index. The `ai:usage` command doesn't need it.

## Risks / Trade-offs

- **Row size**: A raw response can be 2–10 KB of JSON. At hundreds of requests per day, the table grows faster. → Mitigation: The flag is off by default. Operators enable it only during debugging sessions, then disable it. The `created_at` index still supports pruning old rows.
- **Sensitive data**: Raw responses may contain user financial data. → Mitigation: The flag is off by default. The `ai_requests` table is not exposed via any API endpoint. Access requires direct DB access.
- **Write latency**: JSON encoding adds ~0.5–1ms. → Mitigation: LLM calls already take 500ms–5s; the overhead is negligible. The guard ensures zero overhead when disabled.

## Migration Plan

1. Deploy migration to add nullable `raw_response` JSON column (no default, no index)
2. Deploy code changes: `AIResponse` field, `OpenAiCompatibleAI` guard, `RecordAiRequest` storage, `AiRequest` model cast, `config/ai.php` key
3. Rollback: Remove the migration (drop column), revert code changes; no data migration needed
4. No breaking changes — the column is nullable and all existing rows get `null`

## Open Questions

None.
