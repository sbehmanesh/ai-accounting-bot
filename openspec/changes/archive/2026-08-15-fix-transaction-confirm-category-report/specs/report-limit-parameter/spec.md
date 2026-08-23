## Purpose

Adds a `limit` parameter to the report-request pipeline so that users can request a specific number of transactions (e.g. "۵ تراکنش", "۱۰ خرج اخیر") and the system honours that count rather than always returning the full window.

## ADDED Requirements

### Requirement: Report request supports a limit field
The `ReportRequest` DTO and the report-extraction prompt SHALL support an optional `limit` field that specifies the maximum number of rows to return in a `transaction_list` report. The limit SHALL be an integer between 1 and 20 when present, and null when absent. When absent, the existing default of 20 SHALL apply.

#### Scenario: Limit extracted from user request
- **WHEN** the user sends "۵ تراکنش اخیرم رو نشون بده"
- **THEN** the extracted report request carries `kind: transaction_list` and `limit: 5`

#### Scenario: No limit means default
- **WHEN** the user sends "لیست تراکنش‌هام رو نشون بده" with no explicit count
- **THEN** the extracted report request has `limit: null` and the query returns up to the default 20 rows

#### Scenario: Limit beyond maximum is capped
- **WHEN** the user requests a limit larger than the maximum allowed (e.g. ۵۰)
- **THEN** the system caps the limit at the maximum of 20

### Requirement: Transaction list query honours the limit
The `transaction_list` query SHALL respect a non-null `limit` from the report request, returning at most the specified number of rows. When `limit` is null, the existing default of 20 SHALL be used.

#### Scenario: Query returns exactly the requested limit
- **WHEN** a report request carries `limit: 5` and there are 15 matching transactions
- **THEN** the query returns exactly the 5 most recent matching transactions

#### Scenario: Query returns fewer when fewer match
- **WHEN** a report request carries `limit: 10` and only 3 transactions match
- **THEN** the query returns all 3 matching transactions, with no "has more" hint

### Requirement: "Recent N" period resolution
When the user requests a bounded count without a specific time period (e.g. "آخرین ۵ تراکنش"), the report-extraction SHALL resolve the period to a "recent N" mode: no date filter is applied, but the limit is set to N. The query SHALL return the N most recent transactions regardless of date.

#### Scenario: "Recent N" without period
- **WHEN** the user sends "آخرین ۵ تراکنشم رو بده"
- **THEN** the extracted report request has `kind: transaction_list`, `limit: 5`, and no date filter (`period_token: none` or absent), and the query returns the 5 most recent transactions

#### Scenario: "Recent N" with period is respected
- **WHEN** the user sends "۱۰ خرج اخیر این ماه"
- **THEN** the extracted report request has `kind: transaction_list`, `limit: 10`, and the month's date range, and the query returns at most 10 transactions within that month
