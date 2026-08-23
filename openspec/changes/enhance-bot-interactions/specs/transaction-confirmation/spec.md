## MODIFIED Requirements

### Requirement: Edit re-enters the flow via a field picker
When the user taps edit on a proposed transaction, the system SHALL present an inline field-picker keyboard (amount, transaction date, counterparty, type, category, and description, plus cancel) rather than a free-text "which field?" question. The original confirmation is superseded but the proposed transaction is carried forward as the reference copy. Selecting a field SHALL start an edit interaction that asks the user in Persian for a new value of just that field; the next user message (text or voice) SHALL be treated as the answer to that edit interaction, NOT as a new transaction.

When the user answers an edit interaction, the system SHALL extract only the target field's new value from the reply and SHALL preserve every other field (including category, transaction date, counterparty, type, description, and amount) exactly as they appear in the reference intent. The AI SHALL be explicitly instructed with the full list of reference-field values it must copy verbatim; the merged result SHALL discard any model drift on non-target fields.

#### Scenario: Edit tap shows field picker with category
- **WHEN** the user taps "ویرایش" on a proposed transaction
- **THEN** the system replies in Persian asking which part to change and shows inline buttons for مبلغ, تاریخ, طرف حساب, نوع, دسته‌بندی, and توضیحات (and لغو), each carrying a callback payload identifying the reference transaction and the chosen field

#### Scenario: Selecting a field asks for the new value
- **WHEN** the user taps the "مبلغ" field button
- **THEN** the system supersedes the confirmation with an active edit interaction for the `amount` field (carrying the reference intent) and asks in Persian for the new amount

#### Scenario: Selecting category asks for the new category
- **WHEN** the user taps the "دسته‌بندی" field button
- **THEN** the system supersedes the confirmation with an active edit interaction for the `category` field (carrying the reference intent) and asks in Persian for the new category name

#### Scenario: Answer patches only the selected field
- **WHEN** the user replies to the edit interaction with a new value
- **THEN** the system extracts only the selected field from the reply, merges it onto the reference intent, re-validates the merged intent, and discards any other field the model may have drifted on; the reference values of all other fields survive untouched

#### Scenario: Editing price preserves category and date
- **WHEN** the user edits the amount of a transaction that has a category of "خوراک" and a date of "۲۵ مرداد"
- **THEN** the re-presented confirmation SHALL retain "خوراک" as the category and "۲۵ مرداد" as the date, with only the amount changed to the new value

#### Scenario: Editing category preserves price and other fields
- **WHEN** the user edits the category of a transaction that has amount "۵۰۰,۰۰۰ تومان" and type "expense"
- **THEN** the re-presented confirmation SHALL retain the original amount and type, with only the category changed

#### Scenario: Multiple edits before confirm
- **WHEN** the user edits one field and is re-presented the confirmation, then taps edit again and selects another field
- **THEN** the system applies each edit onto the cumulative reference intent, so successive edits compose rather than resetting, and no transaction is persisted until the user explicitly taps "تأیید"

#### Scenario: Unusable answer re-asks for the same field
- **WHEN** the user's answer to an edit cannot yield a valid value for the selected field (e.g. no amount extracted, or `unknown` type)
- **THEN** the system does NOT present a confirmation; it re-asks in Persian for the same field and keeps the edit interaction active

#### Scenario: Stale field picker rejected
- **WHEN** the user taps a field button from a confirmation that has since been superseded (e.g. after an earlier edit started)
- **THEN** the system reports in Persian that the request has expired and leaves the currently active edit interaction untouched

## ADDED Requirements

### Requirement: Edit context explicitly lists all reference fields
When the system builds the AI prompt context for an edit answer, it SHALL include an explicit, structured list of every field in the reference transaction with its current value (not just the target field and a summary). The prompt SHALL instruct the AI to copy every non-target field verbatim from this list and only extract the new value for the target field.

#### Scenario: Edit context includes all field values
- **WHEN** the system prepares the AI prompt for an edit answer on the `amount` field
- **THEN** the prompt context includes the current values of amount, transaction_date, counterparty, transaction_type, description, and category from the reference intent, and explicitly instructs the model to copy all fields except amount verbatim

#### Scenario: Category survives amount edit
- **WHEN** the AI processes an edit answer for amount and the reference intent has category set to a specific category ID
- **THEN** the AI response SHALL include the original category unchanged, and the merge logic SHALL preserve it in the final intent
