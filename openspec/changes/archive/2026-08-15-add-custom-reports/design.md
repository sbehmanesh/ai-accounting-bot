## Context

The MVP records expenses/incomes/debts from Persian text or voice but offers no way to read the data back conversationally. A text-only keyword detector (`app/Services/ReportingQueryDetector.php`) short-circuits to a "به‌زودی" deferral inside `HandleIncomingMessage::processNewMessage` (`app/Actions/HandleIncomingMessage.php:311-316`), and the `$media === null` guard means **voice report requests bypass detection entirely** and are mis-extracted as transactions. This change replaces that stub with a real report path.

The seams that shape the design:

- **Routing** lives in one invokable action, `HandleIncomingMessage`. `processNewMessage` (lines 293-340) records the message, checks pending interactions, then calls `extractAndRoute` (lines 487-510), which calls `MultimodalAI::analyzeTransaction`. The `ReportingQueryDetector` short-circuit at lines 311-316 is the insertion point.
- **AI layer** is a single-contract adapter: `MultimodalAI::analyzeTransaction(AIRequest): AIResponse` (`app/Domain/AI/Contracts/MultimodalAI.php`), implemented by `OpenAiCompatibleAI` (`app/Domain/AI/OpenAiCompatibleAI.php`) backed by the OpenAI-compatible SDK (Gemini-compatible via `config('ai.intent_schema_provider')`). One prompt class (`app/AI/Prompts/TransactionAnalysisPrompt.php`) builds the system prompt + OpenAI/Gemini JSON schemas; one hand-rolled `IntentValidator` (`app/Domain/AI/IntentValidator.php`) gates model output into a readonly `TransactionIntent` DTO (`app/DTOs/TransactionIntent.php`).
- **Categories do not exist** — confirmed: no `categories` table, model, or seeder. `transactions` (`database/migrations/2026_08_11_000007_create_transactions_table.php`) has `user_id`, `type`, `amount`, `currency`, `counterparty`, `transaction_date`, `due_date`, `description`; indexes on `['user_id','type']`, `['user_id','counterparty']`, `transaction_date`.
- **Query surface** today is `TransactionSummary::forBalance(User)` (`app/Services/Finance/TransactionSummary.php:61-92`), which reads denormalized `counterparty_balances`, not `transactions`. All Persian rendering already funnels through this class plus `JalaliDate` (`app/Services/JalaliDate.php`) and `PersianDigits` (`app/Services/PersianDigits.php`), both using `morilog/jalali`.
- **Localization** is a single nested array `lang/fa/messages.php`; the `reporting` group (lines 175-177) currently holds only the `deferred` key.
- **Telemetry**: every AI call is logged via `RecordAiRequest::record(AIResponse, requestType, ...)` (`app/Actions/RecordAiRequest.php`); `ai_requests.request_type` is a free string, so new `dispatch`/`report` modalities need no schema change.

See `proposal.md` for motivation and `specs/` for the requirement deltas this design implements.

## Goals / Non-Goals

**Goals:**
- Make report requests a first-class turn type for both text and voice, classified by the AI layer before transaction extraction runs.
- Add categories as a real (nullable, FK'd, seeded) data dimension, including extraction on expense/income intents.
- Generate the three report kinds with privacy scoping, row limits, and Persian/Jalali rendering, all through the existing centralized services.
- Keep the AI layer's "never trust model output" invariant: every model response is validated before any DB query runs.

**Non-Goals:**
- No pagination, infinite scroll, or multi-message report continuation. The 20-row limit + narrow-the-period hint is the full UX (see `report-generation` spec).
- No scheduled/recurring reports, no PDF/CSV export, no chart rendering.
- No category management UI for users — categories are a seeded fixed set (extensible later by admin, not in scope).
- No cross-user consolidation or multi-currency conversion in reports; amounts render in the user's base currency (`IRR`) as today.
- No re-categorization of historical transactions; existing rows stay `category_id = null` and render «بدون دسته».

## Decisions

### Decision 1: Two-stage AI pipeline — dispatch, then (report|transaction) extraction

**Choice.** Replace the keyword short-circuit with a first model call that classifies the message into exactly one of `transaction | report | other`. Only `transaction` proceeds to the existing `analyzeTransaction` path; `report` routes to a new `extractReport` path; `other` takes the fallback. This mirrors the `report-request-extraction` / `ai-intent-extraction` spec requirements.

**Rationale.** The spec requires voice be classified "exactly like text" — a keyword detector over `message->text` cannot satisfy this because voice has no text until transcribed. Letting the multimodal model see the audio (via the same `AIRequest` parts used today) and emit a one-token-ish classification is the only path that handles voice uniformly. It also moves intent detection from fragile substring matching to the model, which the MVP already trusts for the harder task of amount/type extraction.

**Alternatives considered.**
- *Keep `ReportingQueryDetector` as a fast pre-filter, fall through to the model only on miss.* Rejected: it preserves the voice gap (detector is text-only), and a keyword hit on text but a voice equivalent would route differently — violating the "voice classified the same as text" scenario.
- *One mega-prompt that classifies AND extracts in a single call.* Rejected: couples two concerns, bloats the JSON schema, and forces the model to do extraction work for `other`/greeting messages. Two small calls are cheaper per non-report message than one huge call, and the dispatch call can use a minimal schema + low temperature. Cost is bounded (one extra small call per inbound message; logged in `ai_requests` as `request_type='dispatch'`).

### Decision 2: Extend `MultimodalAI` with two methods + two prompt/validator pairs

**Choice.** Add `classifyDispatch(AIRequest): DispatchResult` and `extractReport(AIRequest): ReportResult` to the `MultimodalAI` contract, implemented in `OpenAiCompatibleAI`. Each gets its own prompt class (`DispatchClassificationPrompt`, `ReportAnalysisPrompt`) and validator (`DispatchValidator`, `ReportRequestValidator`), paralleling `TransactionAnalysisPrompt` + `IntentValidator`. `OpenAiCompatibleAI::payload()` and `toResponse()` are already structured to accept an alternate prompt+validator pair — refactor them to take the prompt/validator as parameters (or extract a small private `complete(AIRequest, Prompt, Validator): AIResponse`) rather than copy-pasting the SDK call.

**Rationale.** The existing code deliberately isolates prompt-building and schema-validation per stage. Cloning that pattern keeps each schema narrow (dispatch ≈ `{type: enum}`; report ≈ `{kind, period{from,to}, filters?}`) and each validator focused. Generalizing the SDK-call helper avoids three near-duplicate `client()->chat()->create()` loops.

**Alternatives considered.**
- *A single `AIResponse` carrying an untyped `array` payload, switched on a `stage` field.* Rejected: loses the typed-DTO invariant the codebase enforces (`TransactionIntent`, `Counterparty`), and makes the validator dispatching implicit. Typed DTOs per stage keep validation explicit.
- *A separate `ReportAI` contract.* Rejected: it's the same provider, same SDK client, same telemetry — splitting the contract would duplicate `client()`/`payload()`/`toResponse()` for no isolation benefit.

### Decision 3: `ReportRequest` DTO resolves periods and never invents filters

**Choice.** `ReportRequest` is a readonly DTO carrying `kind` (`transaction_list|transaction_summary|debt_details`), a resolved `Carbon $from/$to` period, and optional filters (`?CategoryId`, `?string counterpartyName`, `?AmountCondition` with `over|under|range`). The `ReportRequestValidator` resolves Persian relative phrases ("امروز", "این هفته", "این ماه", "ماه گذشته", "امسال") to concrete Gregorian boundaries **in PHP**, using `JalaliDate`, rather than asking the model to emit dates. The model emits a *period token* (`today|this_week|this_month|last_month|this_year|none|custom`) plus optional `from`/`to` for explicit dates; PHP computes the boundaries. Any absent filter stays `null`; the model is instructed (and the validator enforces) that absent ≠ fabricated.

**Rationale.** The `persian-localization` spec demands Jalali-consistent boundaries (e.g. "این ماه" = current Jalali month → Gregorian edges). Asking the model to compute calendar math is the failure mode the invariant exists to prevent. A small `PeriodResolver` service centralizes the phrase→range logic and is independently unit-testable.

**Alternatives considered.**
- *Let the model emit `from`/`to` directly.* Rejected: the "Jalali month spanning a Gregorian boundary" scenario is exactly where a model will drift; deterministic PHP resolution is the point.
- *Hardcode period detection in a keyword detector.* Rejected: that's the pattern being removed; the model handles phrasing variety ("ماه گذشته" vs "همون ماهی که گذشت").

### Decision 4: Report generation as a new query service, privacy by builder scoping

**Choice.** Add `ReportQuery` (or extend `TransactionSummary`) with three methods — `transactionList(User, ReportRequest)`, `transactionSummary(User, ReportRequest)`, `debtDetails(User, ReportRequest)` — each building an Eloquent query **rooted at `where('user_id', $user->id)`** (or `CounterpartyBalance::where('user_id', ...)`) before applying any filter the request carries. The requesting user is always the scope root; filters are intersected on top, never a substitute for it.

**Rationale.** The `report-generation` spec's first requirement is that a user can never see another's data "regardless of what filters the request carries." Making `user_id` the immutable query root (not a filter the model could omit) structurally guarantees this. `TransactionSummary::forBalance` already demonstrates the `where('user_id', $user->id)` pattern.

**Filter resolution.** A model-supplied category name resolves to a `Category` row (matched against the seeded set, by Persian name/slug); a counterparty name resolves against the user's own `CounterpartyBalance.counterparty_name` (or `transactions.counterparty`). Unresolved filters yield an empty result with a Persian explanation — never an error, never a guess (per `report-generation`: "Filter resolution against owned data").

**Limits & ordering.** `transaction_list` orders by `transaction_date desc, id desc`, `take(21)` (21 to detect "more than 20" for the hint without a second count query), renders 20. Summary aggregates with `groupBy` over category for expenses and income, omitting empty categories. Debt-details all-form reads `counterparty_balances` scoped to the user; single-counterparty form additionally lists the underlying `transactions` (loan/repayment types) for that counterparty.

**Alternatives considered.**
- *Authorize via a policy/middleware instead of builder scoping.* Rejected as primary defense: policies protect entry points, not query assembly; a missed scope in a builder is the classic leak. Builder-root scoping is defense-in-depth alongside the natural per-user data partition.
- *Pre-aggregate summaries into a table.* Rejected for scope: the MVP has no reporting load; ad-hoc aggregation over an indexed `['user_id','type']` + `transaction_date` is sufficient. Revisit if latency demands.

### Decision 5: Categories — nullable FK, seeded fixed set, `[user_id, category_id]` index

**Choice.** New `categories` migration (`id`, `name` Persian, `slug`, `kind` enum `expense|income`, `timestamps`) + `Category` model + `CategorySeeder` registered in `DatabaseSeeder::run()`. A second migration adds `transactions.category_id` (`foreignId()->nullable()->constrained()->nullOnDelete()`) plus a composite index `['user_id', 'category_id']` to support the summary `groupBy` and category-filtered lists. The `TransactionAnalysisPrompt` JSON schema and `IntentValidator` gain an optional `category` field (proposed only for `expense`/`income`), validated against the seeded set; out-of-set proposals are coerced to `null` and the transaction still persists (per `transaction-categorization` spec).

**Rationale.** Nullable FK keeps existing rows valid (`category_id = null` → «بدون دسته») with zero backfill. The composite index serves both the per-category summary breakdown and category-filtered list queries — the two report paths that touch `category_id`. Seeding a fixed set (rather than user-created tags) matches the spec ("major Persian expense/income categories") and keeps the model's category vocabulary closed and validatable.

**Alternatives considered.**
- *Per-user categories.* Rejected: spec says seeded major categories; per-user tags add ownership, naming-collision, and filter-resolution complexity out of scope.
- *Store category as a free string on `transactions`.* Rejected: defeats filtering/aggregation and the "validated against the seeded set" requirement; FK gives referential integrity and a clean `groupBy`.

### Decision 6: Centralize Persian report rendering in `TransactionSummary`

**Choice.** Add `forReport(User, ReportResult): string` (and small private builders) to `TransactionSummary`, pulling all strings from a new `reporting.*` key group in `lang/fa/messages.php`, formatting dates via `JalaliDate::formatJalali` and amounts via `PersianDigits::formatAmount`. Remove `reporting.deferred`.

**Rationale.** All user-facing transaction text already composes here; adding reports keeps one rendering bottleneck (consistent digits/dates/labels) and one localization file. `TransactionSummary::amount()` and `balanceLine()` are reused for the debt-details report.

## Risks / Trade-offs

- **[Extra latency/cost on every message]** The dispatch call adds one model round-trip to every inbound message, including greetings. → Mitigation: dispatch uses a minimal schema and `temperature: 0`; it is the cheapest possible call. Logged in `ai_requests` as `request_type='dispatch'` so cost is observable. If cost becomes a concern, a conservative keyword pre-filter can short-circuit obvious `transaction` messages to skip dispatch — but only as an optimization, never as the voice path.
- **[Model misclassifies transaction as report, or vice versa]** A misroute either drops a transaction or runs extraction on a report. → Mitigation: low temperature + narrow enum schema make drift unlikely; a report kind the validator can't match falls back to a Persian "couldn't understand the report, try again" rather than a silent failure. The `extractAndRoute` path is unchanged for true transactions.
- **[Period resolution edge cases]** Jalali↔Gregorian boundary math is fiddly (leap years, month lengths). → Mitigation: `morilog/jalali` (already a dependency, already used by `JalaliDate`) does the conversion; `PeriodResolver` is pure and unit-tested against fixed reference dates.
- **[Category model drift]** The model may propose a category outside the seeded set. → Mitigation: validator resolves the proposal against the seeded `categories` rows; unresolved → `null`, transaction still persists. No fabricated category is ever stored.
- **[Privacy leak via a missed scope]** A report query that forgets `where('user_id', ...)` would expose others' data. → Mitigation: `user_id` is the query root in every report method, not a filter; the contract is "filter on top of the user-scoped base." Code review + tests with two users asserting cross-user isolation are required (covered in `tasks.md`).
- **[21-row take for the ">20" hint]** Using `take(21)` to detect overflow assumes the hint logic is correct. → Mitigation: trivial, but the test asserts exactly-20 (no hint) and 21+ (hint) boundaries.
- **[Removing `reporting.deferred` is a breaking lang change]** Any caller still referencing it would get a missing-key string. → Mitigation: `grep` confirms the only emitter is `HandleIncomingMessage:313`, removed in the same change.

## Migration Plan

1. **Schema (additive, non-breaking):** `create_categories_table` migration → `add_category_id_to_transactions` migration (nullable FK + `['user_id','category_id']` index). Both run via `php artisan migrate`. Rollback: `migrate:rollback` drops the column/table; existing transactions are untouched (nullable).
2. **Seed:** `CategorySeeder` seeded with major Persian expense/income categories; wired into `DatabaseSeeder::run()`. Run via `php artisan db:seed --class=CategorySeeder` (idempotent — `updateOrCreate` by slug) so it's safe to re-run on existing deployments.
3. **Code (no data migration):** Add `MultimodalAI` methods + prompts/validators/DTOs; rewire `HandleIncomingMessage::processNewMessage` to dispatch before extraction; add `ReportQuery`; extend `TransactionSummary`; extend `lang/fa/messages.php`. Deploy as a normal release. No `transactions` row needs rewriting — `category_id` stays `null` for old rows.
4. **Removal:** Delete the `ReportingQueryDetector` short-circuit in `HandleIncomingMessage` and the `reporting.deferred` lang key. Keep `ReportingQueryDetector` itself only if retained as an optional fast-path (Decision 1 mitigation); otherwise remove the class.
5. **Rollback strategy:** Revert the code deploy (dispatch reverts to the keyword path) — but the keyword detector/`deferred` key must be restored in the same revert. Schema additions are safe to leave in place (nullable). Seed rows are harmless to leave.

## Open Questions

- Should the single-counterparty debt-details history list all loan/repayment transactions, or only those still contributing to the outstanding balance? The spec says "underlying loan/repayment transactions that compose it" — interpreted here as all loan/repayment rows for that counterparty, with the net balance recomputed. Confirm during implementation against the existing `counterparty_balances` semantics (does `owed_to_user`/`owed_by_user` already represent net, or gross?).
- Default period per report kind when the user specifies none: `transaction_list`/`transaction_summary` defaulting to current Jalali month and `debt_details` defaulting to "all time" is the natural choice, but the spec only says "apply a default." Confirming these defaults in implementation; safe to adjust without changing specs.
