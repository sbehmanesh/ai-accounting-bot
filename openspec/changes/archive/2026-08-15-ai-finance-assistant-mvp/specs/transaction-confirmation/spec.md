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

### Requirement: Edit re-enters the flow via a field picker
When the user taps edit on a proposed transaction, the system SHALL present an inline field-picker keyboard (amount, transaction date, counterparty, type, and description, plus cancel) rather than a free-text "which field?" question. The original confirmation is superseded but the proposed transaction is carried forward as the reference copy. Selecting a field SHALL start an edit interaction that asks the user in Persian for a new value of just that field; the next user message (text or voice) SHALL be treated as the answer to that edit interaction, NOT as a new transaction.

#### Scenario: Edit tap shows field picker
- **WHEN** the user taps "ویرایش" on a proposed transaction
- **THEN** the system replies in Persian asking which part to change and shows inline buttons for مبلغ, تاریخ, طرف حساب, نوع, and توضیحات (and لغو), each carrying a callback payload identifying the reference transaction and the chosen field

#### Scenario: Selecting a field asks for the new value
- **WHEN** the user taps the "مبلغ" field button
- **THEN** the system supersedes the confirmation with an active edit interaction for the `amount` field (carrying the reference intent) and asks in Persian for the new amount

#### Scenario: Answer patches only the selected field
- **WHEN** the user replies to the edit interaction with a new value
- **THEN** the system extracts only the selected field from the reply, merges it onto the reference intent, re-validates the merged intent, and discards any other field the model may have drifted on; the reference values of all other fields survive untouched

#### Scenario: Multiple edits before confirm
- **WHEN** the user edits one field and is re-presented the confirmation, then taps edit again and selects another field
- **THEN** the system applies each edit onto the cumulative reference intent, so successive edits compose rather than resetting, and no transaction is persisted until the user explicitly taps "تأیید"

#### Scenario: Unusable answer re-asks for the same field
- **WHEN** the user's answer to an edit cannot yield a valid value for the selected field (e.g. no amount extracted, or `unknown` type)
- **THEN** the system does NOT present a confirmation; it re-asks in Persian for the same field and keeps the edit interaction active

#### Scenario: Stale field picker rejected
- **WHEN** the user taps a field button from a confirmation that has since been superseded (e.g. after an earlier edit started)
- **THEN** the system reports in Persian that the request has expired and leaves the currently active edit interaction untouched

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
