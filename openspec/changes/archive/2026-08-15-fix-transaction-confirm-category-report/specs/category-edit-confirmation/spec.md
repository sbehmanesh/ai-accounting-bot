## Purpose

Lets the user change the AI-assigned transaction category in the confirmation flow before the transaction is persisted, using the same inline-keyboard field-picker pattern already used for amount, date, counterparty, type, and description.

## ADDED Requirements

### Requirement: Category is an editable field in confirmation
The confirmation edit field-picker keyboard SHALL include a category button alongside the existing amount, date, counterparty, type, and description buttons. The system SHALL treat category as a valid editable field, selectable through the same callback-payload mechanism.

#### Scenario: Category button appears in the edit keyboard
- **WHEN** the user taps "ویرایش" on a proposed transaction
- **THEN** the system presents an inline keyboard that includes a "دسته‌بندی" (category) button among the other field buttons

#### Scenario: Selecting category asks for a new value
- **WHEN** the user taps the "دسته‌بندی" field button
- **THEN** the system supersedes the confirmation with an active edit interaction for the `category` field and asks the user in Persian for the new category name

### Requirement: Category edit resolves against the seeded vocabulary
When the user provides a new category value during an edit, the system SHALL resolve the provided name against the seeded category vocabulary (by name or slug). An out-of-vocabulary name SHALL leave the category as null (uncategorized) rather than rejecting the edit. The resolved category SHALL be merged onto the reference intent and re-presented for confirmation.

#### Scenario: Valid category name applied
- **WHEN** the user replies to the category edit with "خوراک"
- **THEN** the system resolves it to the seeded food category, merges it onto the reference intent, and re-presents the confirmation with the updated category visible

#### Scenario: Unknown category name leaves category null
- **WHEN** the user replies to the category edit with a name not in the seeded vocabulary
- **THEN** the system sets the category to null (uncategorized), merges the intent, and re-presents the confirmation — the edit is not rejected

#### Scenario: Unusable answer re-asks for the category
- **WHEN** the user's answer to a category edit cannot yield any value (e.g. empty text)
- **THEN** the system re-asks in Persian for the category and keeps the edit interaction active
