## Purpose

Classifies an inbound Persian text or voice message as either a transaction, a report request, or other, and — for report requests — extracts a validated `ReportRequest` DTO (kind, time period, filters) through the multimodal AI layer without ever trusting model output.

## ADDED Requirements

### Requirement: Message dispatch before extraction

Every inbound message (text OR voice) SHALL be classified by the AI layer into exactly one of `transaction`, `report`, or `other` before any transaction extraction runs. Voice messages SHALL be classified exactly like text messages and SHALL NOT bypass dispatch. The dispatch result SHALL determine which downstream stage runs: transaction extraction, report extraction, or a fallback.

#### Scenario: Text report request dispatched to report stage

- **WHEN** the user sends the text "این ماه چقدر خرج کردم؟"
- **THEN** the AI layer classifies the message as `report` and the system routes it to the report-extraction stage instead of transaction extraction

#### Scenario: Voice report request dispatched to report stage

- **WHEN** the user sends a voice message asking for a report
- **THEN** the AI layer classifies the voice message as `report` and routes it to the report-extraction stage, never to transaction extraction

#### Scenario: Transaction message dispatched to transaction stage

- **WHEN** the user sends "۵۰۰ هزار تومن به علی قرض دادم"
- **THEN** the AI layer classifies the message as `transaction` and the system proceeds with transaction extraction

#### Scenario: Other message is not extracted

- **WHEN** the user sends a message that is neither a transaction nor a report request (e.g. a greeting)
- **THEN** the AI layer classifies it as `other` and the system does not extract a transaction or run report extraction

### Requirement: Report kind extraction

For a message classified as `report`, a second AI stage SHALL extract the report kind as exactly one of `transaction_list`, `transaction_summary`, or `debt_details`. The kind SHALL be selected from the request's intent, not from any keyword table.

#### Scenario: Summary requested

- **WHEN** the user sends "این ماه چقدر خرج کردم؟"
- **THEN** the extracted report kind is `transaction_summary`

#### Scenario: List requested

- **WHEN** the user sends "تراکنش‌های این هفته رو نشون بده"
- **THEN** the extracted report kind is `transaction_list`

#### Scenario: Debt details requested

- **WHEN** the user sends "چقدر به علی بدهکارم؟"
- **THEN** the extracted report kind is `debt_details`

### Requirement: Time period extraction with relative-phrase resolution

Report extraction SHALL resolve the requested time period into a concrete Gregorian `from`/`to` date range. Persian relative date phrases (e.g. "امروز", "این هفته", "این ماه", "امسال") SHALL resolve to concrete ranges relative to the current date. When the user specifies no period, the system SHALL apply a per-kind default.

#### Scenario: Relative month resolves to a concrete range

- **WHEN** the user sends "این ماه چقدر خرج کردم؟"
- **THEN** the extracted period resolves to the first and last day of the current Jalali month, converted to Gregorian boundaries

#### Scenario: Default period applied

- **WHEN** the user sends "چقدر خرج کردم؟" with no period
- **THEN** the system applies the default period for the report kind and does not fail

### Requirement: Optional report filters

Report extraction SHALL support optional filters that the user may include in the request: a category, a counterparty, and an amount condition (`over`, `under`, or a `range` with `min` and `max`). Filters SHALL be optional; a report with no filters is valid.

#### Scenario: Category filter extracted

- **WHEN** the user sends "این ماه چقدر برای خوراک خرج کردم؟"
- **THEN** the extracted request carries a category filter matching the seeded food category

#### Scenario: Counterparty filter extracted

- **WHEN** the user sends "تراکنش‌هام با علی رو نشون بده"
- **THEN** the extracted request carries a counterparty filter for `علی`

#### Scenario: Amount range filter extracted

- **WHEN** the user sends "خرج‌های بین ۱۰۰ تا ۵۰۰ هزار تومن این ماه"
- **THEN** the extracted request carries an amount range filter with min and max normalized to base currency

### Requirement: Validate all report-extraction output

The system SHALL validate every report-extraction model response against the expected schema before any report query runs. Malformed, invalid-JSON, or schema-violating output SHALL be rejected and SHALL NOT trigger any database query. Untrusted model-supplied identifiers (category, counterparty) SHALL be resolved to real owned records by the query layer, never taken on trust.

#### Scenario: Malformed report request rejected

- **WHEN** the report-extraction model returns non-JSON or schema-violating output
- **THEN** the system rejects it, logs the failure, and asks the user in Persian to try again instead of running any report query

### Requirement: No invented filters or periods

The system SHALL NOT silently invent a category, counterparty, amount, or period that the user did not express. When a filter or period is ambiguous or missing, the model SHALL mark it absent and the system SHALL apply defaults or proceed without that filter — never fabricate a value.

#### Scenario: Unstated counterparty left absent

- **WHEN** the user sends "چقدر به علی بدهکارم؟" but the counterparty is genuinely ambiguous
- **THEN** the extracted request leaves the counterparty filter absent rather than guessing, and the system asks a clarifying question if needed

### Requirement: Limit extraction
The report-extraction stage SHALL support an optional `limit` field in the extracted report request. When the user explicitly requests a specific number of results (e.g. "۵ تراکنش", "۱۰ تا"), the model SHALL extract the count as an integer limit. When no count is expressed, the limit SHALL be absent (null). The prompt SHALL instruct the model to extract a limit only when the user explicitly states a number of results.

#### Scenario: Count extracted as limit
- **WHEN** the user sends "۵ تراکنش اخیرم رو نشون بده"
- **THEN** the extracted report request carries `limit: 5` in addition to the report kind

#### Scenario: No count means no limit
- **WHEN** the user sends "لیست تراکنش‌هام رو نشون بده" with no explicit number
- **THEN** the extracted report request has no limit field (null)

### Requirement: "Recent N" phrase handling
The report-extraction prompt SHALL recognise Persian "recent N" phrases (e.g. "آخرین ۵ تراکنش", "۱۰ خرج اخیر") and extract both the limit and the absence of a period filter. The system SHALL NOT apply a default date range when only a "recent N" phrase is present — instead, the query layer SHALL return the N most recent transactions regardless of date.

#### Scenario: "Recent N" without period
- **WHEN** the user sends "آخرین ۵ تراکنشم رو بده"
- **THEN** the extracted request has `kind: transaction_list`, `limit: 5`, and `period_token: none` (no date filter)

#### Scenario: "Recent N" with explicit period
- **WHEN** the user sends "۱۰ خرج اخیر این ماه"
- **THEN** the extracted request has `kind: transaction_list`, `limit: 10`, and the month's period — both limit and period are respected
