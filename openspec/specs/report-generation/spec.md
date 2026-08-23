## Purpose

Generates the three report types (transaction list, transaction summary, debt details) from the requesting user's own transactions and counterparty balances, with privacy scoping, row limits, and Persian/Jalali rendering.

## ADDED Requirements

### Requirement: Privacy scoping to the requesting user

Every report query SHALL be scoped to the requesting user's own transactions and counterparty balances. A user SHALL NEVER see another user's transactions, balances, or any data derived from them, regardless of what filters the request carries.

#### Scenario: Other users' data excluded

- **WHEN** a user requests a transaction list with a counterparty filter
- **THEN** the returned transactions all belong to the requesting user, and no transaction owned by another user is ever returned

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

### Requirement: Transaction summary report

A `transaction_summary` report SHALL return, for the period: the total sum of expenses, the total sum of income, and the combined sum per major category for both expenses and income. Only categories that have matching transactions in the period SHALL appear in the per-category breakdown. When rendered as a custom report (triggered via the `گزارش دلخواه` menu path), the summary SHALL additionally render expense and income categories in separate sections, each ordered by amount descending, with each category showing its percentage of the section total. The existing combined-category rendering SHALL remain unchanged for AI-extracted summaries.

#### Scenario: Summary totals returned

- **WHEN** the user requests "این ماه چقدر خرج کردم؟"
- **THEN** the system returns the sum of all expenses and the sum of all income for the month, rendered in Persian

#### Scenario: Per-category breakdown

- **WHEN** the user requests a summary for a month with expenses across multiple categories
- **THEN** the system returns a per-category combined sum for each category that has matching transactions, and omits empty categories

#### Scenario: Summary with category filter

- **WHEN** the user requests "جمع خرج‌های خوراک این ماه"
- **THEN** the summary is limited to the food category while still reporting expense and income totals for that category

#### Scenario: Custom summary with separate expense and income sections

- **WHEN** the user requests a custom summary via the `گزارش دلخواه` menu path for a period with both expenses and income
- **THEN** the report renders total expenses and a per-category expense breakdown with percentages, followed by total income and a per-category income breakdown with percentages, with categories ordered by amount descending within each section

#### Scenario: Custom summary with percentages

- **WHEN** the user requests a custom summary for a period where the food category accounts for 40% of total expenses
- **THEN** the food category line shows its sum and "۴۰٪" next to it

### Requirement: Debt details report

A `debt_details` report SHALL return either the balances for all counterparties (what each owes the user and what the user owes each) or the detailed balance and underlying loan/repayment history for a single named counterparty. A counterparty filter selects the single-counterparty form; absence of a counterparty filter selects the all-counterparties form.

#### Scenario: All counterparties

- **WHEN** the user sends "چقدر طلبکارم؟" with no counterparty filter
- **THEN** the system returns a per-counterparty summary of net balances — what is owed to the user and what the user owes — across all counterparties

#### Scenario: Single counterparty with history

- **WHEN** the user sends "چقدر به علی بدهکارم؟"
- **THEN** the system returns the net balance with `علی` and the underlying loan/repayment transactions that compose it

#### Scenario: Counterparty with no relationship

- **WHEN** the user asks about a counterparty with no transactions
- **THEN** the system replies in Persian that there is no outstanding balance with that counterparty

### Requirement: Persian rendering with Jalali dates

All report output SHALL be rendered in Persian with Jalali dates and Persian-digit amounts, reusing the centralized Jalali/Persian-digit services. Amounts SHALL be expressed in the user's currency presentation.

#### Scenario: Report dates are Jalali

- **WHEN** a transaction list is rendered for the current month
- **THEN** each transaction's date is shown as its Jalali equivalent and amounts use Persian digits

### Requirement: Filter resolution against owned data

A category or counterparty supplied by the report request SHALL be resolved by the query layer against the requesting user's own data (their categories, their counterparty names). A filter that matches no owned record SHALL yield an empty result with a Persian explanation, not an error.

#### Scenario: Unknown category filter

- **WHEN** the user requests a report filtered by a category that does not exist among the seeded categories
- **THEN** the system replies in Persian that no such category was found and returns no data

### Requirement: Report request does not persist data

A report request SHALL be read-only and SHALL NOT create, update, or delete any transaction, balance, or counterparty record.

#### Scenario: Report is read-only

- **WHEN** a user requests and receives a transaction list
- **THEN** no transactions, balances, or counterparty records are written or modified
