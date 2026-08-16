## ADDED Requirements

### Requirement: Report output is Persian with Jalali dates

All report output (transaction lists, summaries, debt details, hints, and empty-result messages) SHALL be rendered in Persian, with dates shown as Jalali and amounts rendered with Persian digits, consistent with the rest of the system's user-facing text. Reports SHALL reuse the centralized Jalali conversion and Persian-digit services rather than reimplementing them.

#### Scenario: Report hint in Persian

- **WHEN** a transaction list exceeds the 20-item limit
- **THEN** the narrowing hint shown to the user is a Persian phrase with Persian digits

### Requirement: Persian relative date phrases resolve to concrete ranges

Persian relative date phrases in report requests (e.g. "امروز", "این هفته", "این ماه", "ماه گذشته", "امسال") SHALL resolve to concrete Gregorian date-range boundaries, computed relative to the current date and consistent with the Jalali calendar when the phrase refers to a Jalali unit (e.g. a Jalali month or year).

#### Scenario: Jalali month boundary

- **WHEN** the user sends "این ماه چقدر خرج کردم؟" on a date that falls in a Jalali month spanning a Gregorian month boundary
- **THEN** the resolved date range covers the entire current Jalali month, expressed as Gregorian boundaries

#### Scenario: Past month phrase

- **WHEN** the user sends "ماه گذشته چقدر درآورد داشتم؟"
- **THEN** the resolved range covers the entire previous Jalali month
