## 1. Categories data model

- [x] 1.1 Create `categories` table migration: `id`, `name` (Persian display), `slug` (unique), `kind` enum `expense|income`, `timestamps`. File: `database/migrations/YYYY_MM_DD_HHMMSS_create_categories_table.php`.
- [x] 1.2 Create `add_category_id_to_transactions` migration: nullable `category_id` FK (`foreignId()->nullable()->constrained()->nullOnDelete()`) + composite index `['user_id', 'category_id']`.
- [x] 1.3 Add `Category` model (`app/Models/Category.php`): `$fillable`, `transactions()` HasMany, scope helpers by `kind`/`slug`.
- [x] 1.4 Add `category()` BelongsTo and `category_id` to `$fillable`/`$casts` on `Transaction` (`app/Models/Transaction.php`).
- [x] 1.5 Write `CategorySeeder` with major Persian expense/income categories (food, transport, housing, utilities, health, shopping, entertainment, salary, side-income, etc.), `updateOrCreate` by slug (idempotent). Register via `$this->call([CategorySeeder::class])` in `DatabaseSeeder::run()`.

## 2. Dispatch classification (AI layer)

- [x] 2.1 Refactor `OpenAiCompatibleAI` to extract a private `complete(AIRequest, Prompt, Validator): AIResponse` helper from the existing `analyzeTransaction`/`payload`/`toResponse` trio, without changing behavior (green existing tests).
- [x] 2.2 Add `DispatchResult` readonly DTO (`app/DTOs/DispatchResult.php`): `type` enum (`transaction|report|other`), `confidence`, `rawContent`. Add `DispatchType` enum.
- [x] 2.3 Add `DispatchClassificationPrompt` (`app/AI/Prompts/DispatchClassificationPrompt.php`): Persian system prompt + minimal OpenAI/Gemini JSON schema (`{type: enum, confidence: number}`), `temperature: 0`.
- [x] 2.4 Add `DispatchValidator` (`app/Domain/AI/DispatchValidator.php`): `validate(array): DispatchResult`, rejecting malformed/invalid output (throws `IntentExtractionException` KIND_SCHEMA).
- [x] 2.5 Add `classifyDispatch(AIRequest): DispatchResult` to `MultimodalAI` contract and `OpenAiCompatibleAI` impl.
- [x] 2.6 Unit-test dispatch: text report, voice report (audio part), transaction, greeting → correct `DispatchType`; malformed model output → exception.

## 3. Report extraction (AI layer + period resolution)

- [x] 3.1 Add `ReportKind` enum (`transaction_list|transaction_summary|debt_details`) and `AmountCondition` value object (`over|under|range{min,max}`).
- [x] 3.2 Add `ReportRequest` readonly DTO (`app/DTOs/ReportRequest.php`): `kind`, `?Carbon $from/$to`, `?int $categoryId`, `?string counterpartyName`, `?AmountCondition`, `?string periodToken`. `toArray()`/`fromValidatedArray()`.
- [x] 3.3 Add `PeriodResolver` service (`app/Services/Reports/PeriodResolver.php`): maps period tokens (`today|this_week|this_month|last_month|this_year|none|custom`) to concrete Gregorian `Carbon` from/to via `JalaliDate`/`morilog/jalali`. Unit-test Jalali-month-spanning-Gregorian-boundary and last-month cases with fixed reference dates.
- [x] 3.4 Add `ReportAnalysisPrompt` (`app/AI/Prompts/ReportAnalysisPrompt.php`): system prompt instructing no fabrication of absent filters, JSON schema for `{kind, period_token, ?from, ?to, ?category, ?counterparty, ?amount{op,min,max}}`; category constrained to the seeded set (pass seeded names into prompt).
- [x] 3.5 Add `ReportRequestValidator` (`app/Domain/AI/ReportRequestValidator.php`): validates model output, resolves period via `PeriodResolver`, normalizes amount to base currency, leaves absent filters null. Rejects malformed output (no DB query runs).
- [x] 3.6 Add `extractReport(AIRequest): ReportRequest` to `MultimodalAI` contract + `OpenAiCompatibleAI` impl.
- [x] 3.7 Unit-test report extraction: summary/list/debt kinds, category/counterparty/amount-range filters, missing-period default, ambiguous-counterparty-left-absent, malformed rejection.

## 4. Report generation query layer

- [x] 4.1 Add `ReportQuery` service (`app/Services/Reports/ReportQuery.php`) with all queries rooted at `where('user_id', $user->id)` (transactions) / `CounterpartyBalance::where('user_id', ...)`.
- [x] 4.2 Implement `transactionList(User, ReportRequest)`: apply period/category/counterparty/amount filters, `orderBy('transaction_date','desc')->orderBy('id','desc')->take(21)`, return DTO with 20 rows + `hasMore` flag.
- [x] 4.3 Implement `transactionSummary(User, ReportRequest)`: total expenses, total income, per-category combined sums for expense+income `groupBy('category_id')`, omit empty categories.
- [x] 4.4 Implement `debtDetails(User, ReportRequest)`: all-counterparties form (net balances from `counterparty_balances` scoped to user) when no counterparty filter; single-counterparty form (net balance + underlying loan/repayment `transactions` for that counterparty) when filter present. Confirm `owed_to_user`/`owed_by_user` net-vs-gross semantics during impl.
- [x] 4.5 Implement filter resolution: category name → `Category` row by slug/name (against seeded set); counterparty → user's owned `counterparty_name`. Unresolved → empty result + Persian explanation, never error.
- [x] 4.6 Add `ReportResult` readonly DTO(s) carrying rows/totals/balances + an "empty reason" enum (`no_matches|unknown_category|unknown_counterparty|no_relationship`).
- [x] 4.7 Tests: two-user privacy isolation (user A never sees user B's data across all three report kinds); empty-list and empty-result paths; the 20-exactly (no hint) and 21+ (hint) boundaries.

## 5. Persian rendering & localization

- [x] 5.1 Add `reporting.*` keys to `lang/fa/messages.php`: titles, totals (`total_expenses`, `total_income`), `by_category`, list row template, debt line templates, narrowing hint (>20), empty-result messages (no matches / unknown category / unknown counterparty / no relationship), default-period note.
- [x] 5.2 Add `forReport(User, ReportResult): string` (+ private builders) to `TransactionSummary`, reusing `JalaliDate::formatJalali` for dates, `PersianDigits::formatAmount` for amounts, `TransactionType::persianKey()` for labels.
- [x] 5.3 Render category name in Persian, or «بدون دسته» when `category_id` is null, in confirmations and reports (extends existing `forIntent` summary).
- [x] 5.4 Tests: report output is Persian with Persian digits and Jalali dates; «بدون دسته» shown for uncategorized; narrowing hint present only when `hasMore`.

## 6. Transaction categorization on extraction

- [x] 6.1 Extend `TransactionAnalysisPrompt` JSON schema (OpenAI + Gemini variants) with optional `category` field (string from seeded set), proposed only for `expense`/`income`.
- [x] 6.2 Extend `IntentValidator` to validate `category`: resolve proposed name to a seeded `Category` row; out-of-set/unknown → leave `null`, transaction still valid. Add `?int $categoryId` to `TransactionIntent` DTO + `toArray`/`fromValidatedArray`.
- [x] 6.3 Persist `category_id` from validated intent in the transaction-confirmation/persist path.
- [x] 6.4 Tests: "۵۰ هزار تومن برای تاکسی دادم" → transportation category; unknown proposal → null + still persisted.

## 7. Pipeline rewiring (HandleIncomingMessage)

- [x] 7.1 In `processNewMessage`, remove the `ReportingQueryDetector` short-circuit (`$media === null && ...` block at lines 311-316); replace with a `classifyDispatch` call after the message is recorded.
- [x] 7.2 Route on `DispatchType`: `transaction` → existing `extractAndRoute`; `report` → new `handleReport` (clear pending interaction first, then `extractReport` → `ReportQuery` → `TransactionSummary::forReport` → reply); `other` → fallback reply.
- [x] 7.3 Make a `report` dispatch supersede any active pending interaction (Clarification/Edit/Confirmation) before report extraction runs — mirror the existing supersede logic.
- [x] 7.4 Pass conversation context to `extractReport` (via `conversations->recentContext`) so a follow-up narrows the prior report request; merge refinement filters onto the previous `ReportRequest`.
- [x] 7.5 Log dispatch + report AI calls via `RecordAiRequest::record` with `request_type='dispatch'` / `'report'`.
- [x] 7.6 Handle report-extraction failure: reject, log, reply Persian "couldn't understand the report, try again" — never run a report query.
- [x] 7.7 Delete `ReportingQueryDetector` class and the `reporting.deferred` lang key; grep confirms no remaining emitter.

## 8. Integration & end-to-end

- [ ] 8.1 End-to-end: text "این ماه چقدر خرج کردم؟" → summary with totals + per-category.
- [ ] 8.2 End-to-end: voice report request → same routing as text (never mis-extracted as transaction).
- [ ] 8.3 End-to-end: filtered list "خرج‌های خوراک این ماه بیش از ۱۰۰ هزار تومن" → matching rows only.
- [ ] 8.4 End-to-end: "چقدر به علی بدهکارم؟" → single-counterparty balance + history; "چقدر طلبکارم؟" → all-counterparties.
- [ ] 8.5 End-to-end: follow-up "فقط خوراک رو" refines the prior month summary with food filter.
- [ ] 8.6 End-to-end: report while an edit interaction is active → edit cleared, report runs.
- [ ] 8.7 Run full test suite (`php artisan test`); confirm no regressions in transaction recording/confirmation.
- [ ] 8.8 `openspec validate add-custom-reports --strict` passes.
