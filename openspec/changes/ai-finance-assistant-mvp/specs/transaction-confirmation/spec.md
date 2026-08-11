## Purpose

Lets the user confirm, edit, or cancel an expense, income, or debt that the AI extracted, using reply and inline keyboards in Telegram and Bale, and persists the confirmed transaction with basic counterparty debt/receivable balances — while deferring read/reporting queries to a later phase.

## ADDED Requirements

### Requirement: Confirmation request with inline keyboard
When the system has extracted a transaction intent, it SHALL send the user a Persian summary of the proposed transaction with an inline keyboard offering at least confirm, edit, and cancel actions. The summary SHALL show amount, type, counterparty (if any), and Jalali date in Persian.

#### Scenario: Confirm a loan
- **WHEN** the user sends "۵۰۰ هزار تومن به علی قرض دادم"
- **THEN** the system sends a Persian summary of the proposed `loan_given` with inline "تأیید", "ویرایش", and "لغو" buttons

#### Scenario: Confirm an expense from voice
- **WHEN** the user sends a voice message describing an expense
- **THEN** the system sends a Persian summary of the extracted expense with the inline confirm/edit/cancel keyboard

### Requirement: Confirm persists the transaction
When the user confirms, the system SHALL validate the final intent and persist the transaction through Laravel business logic (not the AI layer). The confirmed transaction SHALL update the relevant counterparty balances where applicable.

#### Scenario: Confirmed expense stored
- **WHEN** the user taps "تأیید" on a proposed expense
- **THEN** the system persists the expense transaction and confirms to the user in Persian

#### Scenario: Confirmed loan updates counterparty debt
- **WHEN** the user confirms a `loan_given` to علی
- **THEN** the system records the transaction and increases the recorded amount علی owes the user

### Requirement: Edit re-enters the flow
When the user taps edit, the system SHALL ask which field to correct (e.g. amount, counterparty, date, type) and re-run the relevant clarification, then re-present the summary.

#### Scenario: Correct the amount
- **WHEN** the user taps "ویرایش" and indicates the amount is wrong
- **THEN** the system asks for the correct amount in Persian and re-presents the updated summary with the confirm/edit/cancel keyboard

### Requirement: Cancel discards
When the user taps cancel, the system SHALL discard the pending transaction without persisting and SHALL clear the pending interaction.

#### Scenario: Cancel before confirm
- **WHEN** the user taps "لغو" on a proposed transaction
- **THEN** the system discards the pending item, clears the pending interaction, and acknowledges in Persian

### Requirement: Supported transaction types
The confirmation flow SHALL support at least `expense`, `income`, `loan_given`, `loan_received`, `debt_repayment`, `receivable_repayment`, and `transfer`, and SHALL treat `unknown` or ambiguous intents as needing clarification rather than confirmation.

#### Scenario: Ambiguous intent goes to clarification
- **WHEN** the extracted intent has `transaction_type=unknown` or `requires_confirmation=true` with missing fields
- **THEN** the system asks a clarifying question instead of presenting a confirm keyboard

### Requirement: Idempotent confirmation
The system SHALL ensure a single pending transaction is confirmed at most once; a repeated confirm callback (e.g. double-tap or redelivery) SHALL NOT create a duplicate transaction.

#### Scenario: Repeated confirm callback
- **WHEN** the same confirm callback is delivered twice for one pending transaction
- **THEN** the system confirms the transaction once and ignores the duplicate

### Requirement: Basic counterparty balances
The system SHALL maintain basic per-counterparty balances for loans and repayments (amount owed to the user and amount the user owes), updated as confirmed transactions are persisted. The balances SHALL be available to the confirmation/menu flow (e.g. a balance summary command), but detailed read/reporting queries are deferred to a later phase.

#### Scenario: Balance summary command
- **WHEN** a user invokes the balance menu command
- **THEN** the system shows in Persian a simple summary of outstanding debts owed to and by the user based on persisted transactions

### Requirement: Reporting queries deferred
For this phase the system SHALL NOT implement free-form Persian reporting queries (e.g. "من چقدر به علی بدهکارم؟", "این ماه چقدر خرج کردم؟"). The architecture SHALL leave a clean extension point for those read queries in a later phase.

#### Scenario: Read query not yet implemented
- **WHEN** the user asks a reporting query like "این ماه چقدر خرج کردم؟"
- **THEN** the system responds in Persian that this query type is not yet available, without failing
