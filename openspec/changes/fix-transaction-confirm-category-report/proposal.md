## Why

Three gaps in the transaction confirmation and report pipeline prevent users from
fully controlling their data: the confirmation flow offers no way to edit the
AI-assigned category, the report system has no concept of a result-count limit,
and the report prompt lacks guidance for "recent N" phrases. Together these make
the Persian assistant feel incomplete — categorisation can't be corrected, and
natural requests like "لیست ۵ تراکنش اخیرم" produce no useful output.

## What Changes

- Add `category` to the editable fields in the confirmation inline keyboard so
  users can change the AI-assigned category before finalising
- Add `category` field button + ask/edit translations for the edit flow
- Add a `limit` parameter to `ReportRequest` and `ReportQuery` so the report
  pipeline can honour explicit row-count requests (e.g. "۵ تراکنش")
- Add "recent N" period handling so the report extraction prompt and validator
  can resolve phrases like "آخرین ۵ تراکنش", "۱۰ خرج اخیر" to a bounded list
  with the requested limit

## Capabilities

### New Capabilities
- `category-edit-confirmation`: category editing in the confirmation flow
- `report-limit-parameter`: limit parameter in report requests

### Modified Capabilities
- `transaction-confirmation`: editable fields now include category
- `report-request-extraction`: prompt + validator now support a limit field and
  "recent N" period resolution
- `report-generation`: `ReportQuery::transactionList` now honours a limit

## Impact

- `app/Actions/HandleIncomingMessage.php` — `EDITABLE_FIELDS`, `onEdit()`,
  `onEditField()`, `handleEditAnswer()`
- `app/DTOs/ReportRequest.php` — new `limit` field
- `app/Services/Reports/ReportQuery.php` — `transactionList()` honours limit
- `app/Domain/AI/ReportRequestValidator.php` — validate `limit`
- `app/AI/Prompts/ReportAnalysisPrompt.php` — prompt instructions for limit
- `lang/fa/messages.php` — new edit field + ask translations for category
