## Context

The current report flow is entirely AI-driven: every message is classified (1 AI call), then if classified as `report`, a second AI call extracts the `ReportRequest` DTO. The extracted request is then run through `ReportQuery` and rendered by `TransactionSummary`. The reply keyboard has only three buttons: balance, help, cancel. Reports are not discoverable from the menu.

The existing `CallbackPayload` uses a single domain (`DOMAIN_TRANSACTION = 'tx'`) for confirm/edit/cancel inline buttons on pending transactions. The `HandleIncomingMessage` handler routes callbacks through `handleCallback()` which only processes `DOMAIN_TRANSACTION`.

For the proposed change, see proposal.md - Why.

## Goals / Non-Goals

**Goals:**
- Add two new reply-keyboard buttons and their inline sub-menus
- Implement 6 deterministic report paths (10 recent, today, yesterday, week, month, and their empty cases) with zero AI calls
- Implement 2 AI-assisted paths (search, custom report) that reuse the existing `handleReport` pipeline
- Render a richer custom summary with percentages and split expense/income sections
- Validate custom report period ≤ 365 days
- Update help text

**Non-Goals:**
- Adding new report kinds (only `transaction_list` and `transaction_summary` are used)
- Changing the AI prompt or extraction pipeline
- Modifying the existing combined-category summary rendering
- Adding pagination or "load more" for reports
- Supporting custom report period validation for non-menu AI paths (user can still ask AI for any period via natural language)

## Decisions

### Decision 1: New callback domain `rpt` instead of overloading `tx`

**Choice:** Add `DOMAIN_REPORT = 'rpt'` to `CallbackPayload` with its own action constants.

**Rationale:** The `tx` domain carries transaction-specific semantics (confirm, edit, cancel) tied to `PendingInteraction` tokens. Report menu buttons are stateless callbacks — they don't reference a pending interaction. A separate domain keeps the callback handler clean and avoids accidental coupling.

**Alternatives considered:**
- Overloading `tx` with new actions: confusing, mixes concerns
- Using text commands instead of inline callbacks: would require another AI classification round-trip, defeating the zero-LLM goal

### Decision 2: Direct `ReportQuery` calls for fixed-period reports

**Choice:** Construct `ReportRequest` DTOs directly in the handler with computed period boundaries, bypassing AI entirely.

**Rationale:** The `ReportQuery` service already accepts `ReportRequest` and returns `ReportResult`. The AI extraction layer is only needed to parse natural language. For fixed periods, we know the boundaries exactly, so we can construct the DTO and call the query directly.

### Decision 3: Jalali week/month computation in `JalaliDate`

**Choice:** Add `startOfWeek()` and `startOfMonth()` methods to the existing `JalaliDate` service.

**Rationale:** `JalaliDate` is already the centralized boundary for Jalali↔Gregorian conversion. Week boundaries (Saturday = 0 in Jalali's `getDayOfWeek()`) and month boundaries (`getFirstDayOfMonth()`) are natural extensions. Keeping them here avoids reimplementing conversion logic elsewhere.

**Jalali week semantics:** `Jalalian::getDayOfWeek()` returns 0 for Saturday (شنبه) through 6 for Friday (جمعه). The week start is computed by subtracting `getDayOfWeek()` days from today.

### Decision 4: Richer summary as a separate rendering method

**Choice:** Add a new `forCustomSummary()` method on `TransactionSummary` that renders the split-section, percentage-enhanced format, leaving `forReport()` unchanged.

**Rationale:** The existing `summaryReport()` renders a combined category list used by AI-extracted reports. The custom summary is a different visual format. A separate method avoids conditional branching inside the existing renderer and keeps each format self-contained.

**Category ordering:** For the custom summary, expense categories are sorted by `$total->expense` descending, and income categories by `$total->income` descending — separately, not mixed.

**Percentage computation:** For each category in the expense section, `round($category->expense / $totalExpenses * 100)`. Same for income. If total is 0, the section is omitted entirely.

### Decision 5: Custom report period validation in the handler, not in ReportQuery

**Choice:** After AI extraction of the custom report request, validate `$to->diffInDays($from) <= 365` in `HandleIncomingMessage` before calling `ReportQuery`.

**Rationale:** `ReportQuery` is a pure query layer — it should not enforce business rules about what constitutes a valid period. The 365-day limit is a UX constraint specific to the menu-driven custom report path, not a general data constraint.

### Decision 6: Pending interaction for free-text modes

**Choice:** When the user taps `جست‌وجوی تراکنش‌ها` or `گزارش دلخواه`, create a `PendingInteraction` with a new type to capture the user's next message and route it to the appropriate report extraction.

**Rationale:** The existing `PendingInteraction` system already handles "awaiting user response" flows (clarification, edit, confirmation). Adding a new type `AwaitingReportSearch` or similar reuses the same pattern. The alternative — ad-hoc state tracking — would be inconsistent with the codebase.

**Alternative considered:** Using a simple cache key instead of `PendingInteraction`. Rejected because `PendingInteraction` already provides the lifecycle (active, superseded, cancelled) and cleanup that we need.

### Decision 7: Main menu layout

**Choice:** 5 buttons in a 2-per-row grid: `📋 لیست تراکنش‌ها`, `📊 گزارش حساب`, `💰 بدهی ها و طلبکاری ها`, `📚 راهنما`, `✖️ لغو`.

**Rationale:** The existing grid uses `perRow: 2`. With 5 buttons, the layout becomes rows of [2, 2, 1]. This is standard Telegram keyboard behavior and keeps the menu compact.

## Risks / Trade-offs

- **[Risk] PendingInteraction type proliferation** → Only one new type is added (`AwaitingReport`), and it reuses the existing lifecycle. The `processNewMessage` dispatch already handles pending interactions before AI classification, so the routing is natural.
- **[Risk] Jalali week boundary edge cases** → Verified that `Jalalian::getDayOfWeek()` returns 0=Saturday. The computation `today->subDays(today->getDayOfWeek())` correctly finds the most recent Saturday. The `morilog/jalali` library is already a dependency and is well-tested.
- **[Risk] Custom report period validation only applies to menu path** → Users can still request arbitrary periods via natural language AI queries. This is intentional — the menu path adds a guardrail, but the AI path remains flexible. Documented as a non-goal.
- **[Trade-off] Two summary formats exist** → The combined format and the split-section format coexist. This is acceptable because they serve different UX needs: quick AI summaries vs. detailed menu-driven reports. If the formats diverge further, a strategy pattern could be introduced later.

## Bug 1: Menu commands not routed to handlers

### Decision 8: Add `transactions` and `report` to the early-return command gate

**Bug:** The `process()` method at line 96 has an early-return gate that checks for `['start', 'help', 'balance', 'cancel', 'link']` but omits `transactions` and `report`. When the user taps `📋 لیست تراکنش‌ها` or `📊 گزارش حساب`, the command is correctly resolved to `transactions` or `report` by `menuCommandFromText()`, but the early-return gate does not recognize these commands, so the message falls through to `processNewMessage()` and is treated as a regular AI-classified message.

**Fix:** Add `transactions` and `report` to the `in_array` check at line 96 so that these commands also hit the early return and route to `handleCommand()` which dispatches to `onTransactions()` and `onReportMenu()` respectively.

**Impact:** This is a one-line fix. The complete `in_array` check becomes:
```php
if (in_array($command, ['start', 'help', 'balance', 'cancel', 'link', 'transactions', 'report'], true)) {
```
