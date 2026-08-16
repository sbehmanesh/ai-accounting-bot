## Why

The MVP records expenses, incomes, and debts from Persian text/voice, but the user cannot read any of it back conversationally: free-form reporting queries ("این ماه چقدر خرج کردم؟", "چقدر به علی بدهکارم؟") hit a hardcoded "به‌زودی" deferral, and voice report requests bypass the deferral entirely and get mis-extracted as transactions. The data users accumulate is only useful if they can ask questions about it in the same channel they record it — this was explicitly deferred to this phase by the MVP (`transaction-confirmation` spec: "Reporting queries deferred").

## What Changes

- **Report intent routing**: every inbound message (text OR voice) is first classified as `transaction | report | other` by the AI layer before transaction extraction runs; report requests are routed to a report-extraction stage instead. This replaces the text-only keyword `ReportingQueryDetector` and fixes the voice gap.
- **Report extraction**: a second model stage turns a report request into a validated `ReportRequest` DTO — report kind (`transaction_list` | `transaction_summary` | `debt_details`), time period, and optional filters (category, counterparty, amount over/under/range).
- **Report generation**: a Laravel query layer generates three report types, always scoped to the requesting user's own data:
  - **Transaction list**: latest 20 matching transactions in a single message; when more match, a Persian hint to narrow the period (no pagination).
  - **Transaction summary**: sum of expenses, sum of income, and combined sums for major categories over the period.
  - **Debt details**: per-counterparty balances for all counterparties, or one counterparty's balance plus underlying loan/repayment history.
- **Transaction categories (new data model)**: a `categories` table seeded with major Persian expense/income categories; `transactions.category_id`; category extraction added to the expense/income extraction steps (prompt schema, DTO, validator). Existing transactions keep `category_id = null` and render as «بدون دسته».
- **Persian rendering**: all report output in Persian with Jalali dates and Persian digit formatting, reusing the centralized `JalaliDate` / `PersianDigits` services; new `reports` language group.
- The `reporting.deferred` Persian message and its keyword detector are removed.

## Capabilities

### New Capabilities
- `report-request-extraction`: classifying an inbound text/voice message as a report request and extracting a validated `ReportRequest` DTO (kind, period, filters) via the multimodal AI layer, never trusting model output.
- `report-generation`: generating the three report types from the user's own transactions and counterparty balances, with privacy scoping, limits, and Persian/Jalali rendering.
- `transaction-categorization`: the category data model, seeder, and category extraction on expense/income intents.

### Modified Capabilities
- `ai-intent-extraction`: adds message dispatch (transaction vs report vs other, for text and voice) before extraction, and adds a `category` field to the structured transaction intent output for expense/income.
- `conversation-context`: a detected report request supersedes any active pending interaction; report extraction receives conversation context to resolve follow-up refinement.
- `persian-localization`: report output must be Persian with Jalali dates and Persian digits; Persian relative date phrases resolve to concrete date ranges in report extraction.
- `transaction-confirmation`: removes the "Reporting queries deferred" requirement (now implemented by this change) and drops the deferral clause from the counterparty-balances requirement.

## Impact

- **Data model**: new `categories` migration + model + seeder; new `transactions.category_id` column (nullable, FK, indexed with `user_id`). No breaking schema change.
- **AI layer**: new prompt/schema/validator/DTO for report requests (`MultimodalAI` gains a report-analysis path); dispatch classification call added ahead of transaction extraction (one extra model call per non-report message); transaction prompt/schema extended with a category field constrained to the seeded category set.
- **Pipeline**: `HandleIncomingMessage::processNewMessage` routing changes — keyword detector removed, dispatch added, media no longer skips report detection; report requests supersede pending interactions like any new turn.
- **Query layer**: new report query service (net-new; only `TransactionSummary::forBalance` exists today).
- **Localization**: new `reports` group in `lang/fa/messages.php`; `reporting.deferred` removed.
- **Cost**: one extra (small) classification call per message; report extraction calls are user-visible value, logged in `ai_requests` as usual.
- **Dependencies**: none added (reuses `morilog/jalali`, existing SDK, existing keyboard/DTO patterns).
