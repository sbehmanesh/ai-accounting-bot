## 1. Category edit in confirmation flow

- [x] 1.1 Add `category` to `EDITABLE_FIELDS` const in `HandleIncomingMessage`
- [x] 1.2 Add category button to the inline keyboard in `onEdit()` using `messages.edit.field_category` and `CallbackPayload::ACTION_EDIT_FIELD` with field `category`
- [x] 1.3 Add `messages.edit.field_category` and `messages.edit.ask_category` translation keys to `lang/fa/messages.php`
- [x] 1.4 Verify `handleEditAnswer` already handles a `category` field merge correctly (the `editContext` prompt tells the model to extract the field; `IntentValidator::category()` resolves the name)

## 2. Report limit parameter — DTO and validator

- [x] 2.1 Add `public readonly ?int $limit = null` to `ReportRequest` constructor
- [x] 2.2 Add `limit` to `ReportRequest::toArray()` and `fromValidatedArray()`
- [x] 2.3 Add `limit` validation to `ReportRequestValidator`: parse as integer, cap at `LIST_LIMIT` (20), handle Gemini's 0 → null sentinel
- [x] 2.4 Add `limit` to `ReportRequestValidator::validate()` return

## 3. Report limit parameter — prompt

- [x] 3.1 Add `limit` field description to `ReportAnalysisPrompt::systemPrompt()`: integer, only when user explicitly states a count, null otherwise
- [x] 3.2 Add instruction for "recent N" phrases: `kind: transaction_list`, `limit: N`, `period_token: none`
- [x] 3.3 Add `limit` to `ReportAnalysisPrompt::jsonSchema()` as optional integer property
- [x] 3.4 Add `limit` to `ReportAnalysisPrompt::geminiJsonSchema()` with default 0

## 4. Report limit parameter — query

- [x] 4.1 Update `ReportQuery::transactionList()` to use `$request->limit ?? self::LIST_LIMIT` instead of the hardcoded constant
- [x] 4.2 Update the `hasMore` detection: when limit is explicit, `hasMore` is true only when the fetched count exceeds the explicit limit

## 5. Tests

- [x] 5.1 Add test for category edit field in confirmation (button appears, field accepted, category name resolved)
- [x] 5.2 Add test for `ReportRequest` with limit — serialization and deserialization round-trip
- [x] 5.3 Add test for `transactionList` with explicit limit: returns exactly N rows, `hasMore` correct
- [x] 5.4 Add test for `transactionList` with `limit` larger than matching rows: returns all, no `hasMore`
