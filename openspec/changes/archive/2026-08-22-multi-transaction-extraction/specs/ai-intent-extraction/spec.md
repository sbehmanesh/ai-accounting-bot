## MODIFIED Requirements

### Requirement: Structured transaction intent output
The system SHALL extract a structured transaction intent from a Persian user message. The model output SHALL carry a `transactions` array whose elements are individual transaction intents (each with its own `transaction_type`, `amount`, `currency`, `category`, `transaction_date`, `counterparty`, `confidence`, `requires_confirmation`, and `missing_information`). A message describing a single transaction SHALL produce an array of exactly one element. A message describing N distinct transactions (each an independent amount + object joined by «،» or «و») SHALL produce an array of N elements — one per transaction — without collapsing or summing them. Each element SHALL be independently validatable and persistable.

#### Scenario: Persian expense extracted
- **WHEN** the user sends "امروز ۳۰۰ هزار تومن برای تاکسی دادم"
- **THEN** the structured intent carries a single-element `transactions` array whose element has `transaction_type=expense`, `amount=300000`, `transaction_date`=today, and the transportation category

#### Scenario: Multiple expenses in one message
- **WHEN** the user sends "امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم"
- **THEN** the structured intent carries a three-element `transactions` array: 20,000 tomans — breakfast (food); 50,000 tomans — lunch (food); 30,000 tomans — dinner (food) — none collapsed or summed

#### Scenario: Multiple expenses with mixed categories
- **WHEN** the user sends "۲۰ تومن تاکسی، ۵۰ تومن ناهار و ۱۰ تومن شارژ"
- **THEN** the structured intent carries three elements with the resolved categories: 20,000 — transportation; 50,000 — food; 10,000 — utilities

#### Scenario: Single transaction stays single-element
- **WHEN** the user sends a message describing exactly one transaction
- **THEN** the `transactions` array has exactly one element — legacy single-intent consumers see a one-element list and behave unchanged

### Requirement: Ambiguity and missing information
The system SHALL recognize ambiguous input and SHALL NOT silently invent missing amounts, people, dates, or transaction types. When information is missing or ambiguous for a given element, that element SHALL carry `requires_confirmation=true`, a confidence value, and a `missing_information` list. A message that mixes one clear transaction with one ambiguous one SHALL produce a `transactions` array whose clear element is a normal intent and whose ambiguous element carries `requires_confirmation=true` — the bot SHALL NOT collapse the whole message to ambiguous when some elements are clear.

#### Scenario: Ambiguous payment
- **WHEN** the user sends "به علی پول دادم"
- **THEN** the single-element `transactions` array carries an element with `requires_confirmation=true` and `transaction_type` flagged as missing/ambiguous, and the system asks in Persian whether it was a loan or an expense

## ADDED Requirements

### Requirement: Multi-transaction split rule in the transaction prompt
The Persian transaction-analysis prompt SHALL instruct the model to split a message into one `transactions` element per distinct transaction before extracting. A transaction is delimited by an independent amount + object pair; the connectors «،» (Persian comma) and «و» joining such pairs delimit separate transactions. A connector joining an amount to a single shared object (e.g. «۲۰ تومن ناهار با نوشابه», Scenario 6.7) SHALL NOT split — it remains one transaction. The split rule SHALL be present in both the OpenAI and Gemini prompt variants and SHALL be accompanied by worked examples.

#### Scenario: Prompt carries the split rule
- **WHEN** the transaction-analysis system prompt is rendered
- **THEN** it contains an explicit rule to emit one `transactions` element per distinct amount+object pair, and a worked example splitting «۲۰ تومن ناهار و ۱۰ تومن نوشابه» into two elements

#### Scenario: "با" does not split
- **WHEN** the user sends "۲۰ تومن ناهار با نوشابه"
- **THEN** the `transactions` array has exactly one element (20,000 tomans for lunch with drink), not two

#### Scenario: Gemini variant carries the same rule
- **WHEN** the Gemini prompt variant is rendered (the configured schema provider is `gemini`)
- **THEN** it contains the same multi-transaction split rule and worked examples as the OpenAI variant, in addition to its null-default note

## ADDED Requirements (batch confirmation UX)

### Requirement: Batch confirmation — multiple active confirmations
When a single user message yields N transactions, the system SHALL create N
pending confirmation interactions that are all active simultaneously. The user
SHALL be able to confirm, cancel, or edit each one independently. Confirming or
cancelling one SHALL NOT affect the other N−1 confirmations.

#### Scenario: Three confirmations from one message all stay active
- **WHEN** the user sends "۲۰ تومن ناهار و ۱۰ تومن نوشابه" and the model extracts 2 transactions
- **THEN** the bot sends 2 confirmation messages, each with its own confirm/cancel/edit inline buttons
- **AND** clicking confirm on the first one succeeds (not "expired")
- **AND** clicking cancel on the second one succeeds (not "expired"), even after the first was confirmed, cancelled, or edited

### Requirement: Edit conflict resolution
When the user taps "edit" on a confirmation while an edit is already in
progress on a different confirmation, the system SHALL detect the conflict
and SHALL present a resolution prompt with two inline buttons:
"باشه ویرایش همون قبلی رو ادامه می‌دم" and "ولش کن بریم برای ویرایش این یکی".
The system SHALL NOT silently supersede the in-progress edit.

#### Scenario: Edit conflict detected and resolved
- **WHEN** the user has 2 active confirmations (A and B)
- **AND** the user taps "edit" on A, then taps "edit" on B while A's edit is active
- **THEN** the bot shows the conflict resolution message with two buttons
- **AND** tapping "continue old edit" acks the callback and keeps A's edit active
- **AND** tapping "abandon old, start new" supersedes A's edit and starts B's edit

#### Scenario: No conflict when editing the same transaction
- **WHEN** the user has 2 active confirmations (A and B)
- **AND** the user taps "edit" on A, then taps "edit" on A again (double-tap)
- **THEN** the system treats it as the same edit — no conflict message, no
  duplicate edit row

### Requirement: Batch row isolation during edit
When the user edits one transaction in a batch, the system SHALL NOT supersede
any sibling batch confirmation rows. The other N−1 confirmations SHALL remain
active and their confirm/cancel buttons SHALL continue to work. An edit
operation on transaction A SHALL only affect the edit row for A; the
confirmation rows for B, C, … SHALL be untouched.

#### Scenario: Editing one transaction does not expire others
- **WHEN** the user has 3 active confirmations (A, B, C) from one message
- **AND** the user taps "edit" on A and selects a field
- **THEN** B and C confirmation rows are still active
- **AND** tapping confirm on B succeeds (not "expired")

### Requirement: Confirmation/cancel message edit
When the user confirms or cancels a transaction, the system SHALL edit the
original confirmation message to replace the inline keyboard with a status
indicator showing the result.

#### Scenario: Confirm edits the message
- **WHEN** the user taps "confirm" on a pending transaction
- **THEN** the bot edits the original message to show "✅ تأیید شد" without the inline keyboard
