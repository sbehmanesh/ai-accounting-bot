## Purpose

Allow operators to conditionally persist the full raw LLM provider response payload alongside the existing `ai_requests` telemetry row for debugging prompt issues, model hallucination, and schema compliance problems, without affecting normal operation or query performance.

## ADDED Requirements

### Requirement: Opt-in raw response storage

The system SHALL store the full raw LLM provider response (the entire chat-completion response object, serialized as JSON) in the `ai_requests` table only when the `LLM_STORE_RAW_RESPONSE` environment variable is set to `true`. When the flag is absent or set to any other value, the `raw_response` column SHALL remain null.

#### Scenario: Flag enabled
- **WHEN** `LLM_STORE_RAW_RESPONSE=true` is set in the environment
- **THEN** every AI request row written to `ai_requests` includes the full raw provider response JSON in the `raw_response` column

#### Scenario: Flag disabled or absent
- **WHEN** `LLM_STORE_RAW_RESPONSE` is not set, or is set to `false`
- **THEN** the `raw_response` column is null for every new `ai_requests` row

### Requirement: Nullable column with no performance impact when disabled

The `raw_response` column SHALL be nullable and SHALL NOT be included in any index. When the flag is disabled, the column SHALL remain null, and the JSON serialization SHALL be skipped entirely so that the write path has zero overhead beyond the existing telemetry insert.

#### Scenario: Normal insert path unchanged
- **WHEN** `LLM_STORE_RAW_RESPONSE` is disabled
- **THEN** the `ai_requests` insert performs identically to before the column was added — no JSON encoding, no extra data, no query change

### Requirement: Raw response captured before validation

The raw response SHALL be captured as soon as the provider returns it, before the content is validated or parsed into DTOs. This ensures that even malformed or schema-violating responses are stored for debugging.

#### Scenario: Malformed response stored
- **WHEN** the LLM provider returns a non-JSON or schema-violating response and the flag is enabled
- **THEN** the raw provider response is still stored in the `raw_response` column alongside the failure telemetry row

### Requirement: No impact on existing behavior

Enabling raw response storage SHALL NOT change the LLM request flow, the existing `ai` channel telemetry, validation logic, token/cost accounting, or any user-facing behavior. The feature SHALL be purely additive and opt-in.

#### Scenario: Normal flow unchanged
- **WHEN** raw response storage is enabled
- **THEN** the existing `ai` log channel still records the same structured telemetry, the `AIResponse` DTO is produced identically, and the `RecordAiRequest` action stores the same telemetry fields
