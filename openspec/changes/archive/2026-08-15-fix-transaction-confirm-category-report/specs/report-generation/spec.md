## MODIFIED Requirements

### Requirement: Transaction list report
A `transaction_list` report SHALL return the latest matching transactions, ordered by most recent first. When the report request carries a non-null `limit`, the list SHALL return at most that many transactions. When the limit is absent (null), the existing default of 20 SHALL apply. The list SHALL respect all active filters (period, category, counterparty, amount condition).

#### Scenario: List within limit
- **WHEN** the user requests a list and 12 transactions match the filters
- **THEN** the system returns all 12 in a single Persian message

#### Scenario: List exceeds limit
- **WHEN** the user requests a list and more than the limit (or default 20) transactions match the filters
- **THEN** the system returns the latest rows up to the limit and appends a Persian hint suggesting the user narrow the period to see more

#### Scenario: List with explicit limit
- **WHEN** the user requests "۵ تراکنش اخیر" and 15 transactions exist
- **THEN** the system returns exactly the 5 most recent transactions

#### Scenario: List with filters applied
- **WHEN** the user requests "خرج‌های خوراک این ماه بیش از ۱۰۰ هزار تومن"
- **THEN** the returned list contains only matching expenses: within the month, in the food category, above the amount threshold

#### Scenario: Empty list
- **WHEN** the user requests a list and no transactions match
- **THEN** the system replies in Persian that no matching transactions were found
