## ADDED Requirements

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
