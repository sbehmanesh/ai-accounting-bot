## 1. Configuration

- [x] 1.1 Add `LLM_STORE_RAW_RESPONSE` to `.env` (default `false`) and `.env.example`
- [x] 1.2 Add `store_raw_response` config key in `config/ai.php` reading from `LLM_STORE_RAW_RESPONSE` env (default `false`)

## 2. Database

- [x] 2.1 Create migration to add nullable `raw_response` JSON column to `ai_requests` table (no index, no default)
- [x] 2.2 Add `raw_response` to `AiRequest` model's `$fillable` and `$casts` (cast to `json`)

## 3. Core Implementation

- [x] 3.1 Add nullable `?array $rawProviderPayload` field to `AIResponse` DTO
- [x] 3.2 In `OpenAiCompatibleAI::toResponse()`, conditionally populate `rawProviderPayload` from `$created->toArray()` when `config('ai.store_raw_response', false)` is true
- [x] 3.3 In `RecordAiRequest::record()`, conditionally store `$response->rawProviderPayload` in the `raw_response` column when the DTO carries it

## 4. Verification

- [x] 4.1 Verify `raw_response` column is populated when flag is enabled
- [x] 4.2 Verify `raw_response` column is null when flag is disabled
- [x] 4.3 Verify existing `ai_requests` telemetry and `ai` log channel are unchanged
- [x] 4.4 Verify `ai:usage` command output is unchanged
