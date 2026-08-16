## Why

The `ai_requests` table already records structured telemetry (token counts, latency, cost) but the raw LLM response content — the actual JSON the model returned before validation — is only logged at `debug` level as a PHP array, making it hard to search and correlate with specific requests. Debugging prompt issues, model hallucination, or schema compliance problems requires inspecting the exact raw response the provider sent back. Storing the raw response in the database alongside the existing telemetry row makes it queryable, preserves the 1:1 relationship with each AI request, and avoids log-file sprawl.

## What Changes

- Add `LLM_STORE_RAW_RESPONSE` env flag (defaults to `false`) to `.env`
- Add a nullable `raw_response` JSON column to the `ai_requests` table via a migration
- In `RecordAiRequest`, conditionally store the raw response JSON alongside the telemetry when the flag is enabled
- Optimize for performance: the column is nullable and only populated when the flag is on; JSON encoding is deferred behind the flag check

## Capabilities

### New Capabilities
- `llm-raw-response-logging`: Conditionally store the full raw LLM provider response as a JSON column in the `ai_requests` table when the `LLM_STORE_RAW_RESPONSE` env flag is enabled

### Modified Capabilities
<!-- None — existing AI behavior and logging are unchanged -->

## Impact

- `database/migrations/`: new migration adding `raw_response` JSON column to `ai_requests`
- `app/Models/AiRequest.php`: `raw_response` cast and nullable fillable
- `app/Actions/RecordAiRequest.php`: conditional storage of raw response
- `app/Domain/AI/OpenAiCompatibleAI.php`: may need to pass raw response data through to `RecordAiRequest`
- `app/DTOs/AIResponse.php`: may need a new field for the raw provider payload
- `.env` / `.env.example`: new `LLM_STORE_RAW_RESPONSE` flag
