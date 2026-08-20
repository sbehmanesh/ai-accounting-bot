## 1. Persian strings and help text

- [ ] 1.1 Add new menu labels (`menu.transactions`, `menu.report`) to `lang/fa/messages.php`
- [ ] 1.2 Add sub-menu explanation messages and inline button labels for transaction list and account report sub-menus
- [ ] 1.3 Add custom report format strings (section headers, percentage format, period-too-long error, search/custom prompts)
- [ ] 1.4 Update `help.body` with informal Persian text covering all new menu features with emoji/icons

## 2. Callback domain and Jalali helpers

- [ ] 2.1 Add `DOMAIN_REPORT = 'rpt'` and action constants to `CallbackPayload`
- [ ] 2.2 Add `startOfWeek()` and `startOfMonth()` methods to `JalaliDate` returning Gregorian `Carbon` instances

## 3. Direct-query report handlers

- [ ] 3.1 Add `onTransactions()` and `onReportMenu()` methods to `HandleIncomingMessage` that send explanation text + inline keyboard
- [ ] 3.2 Add `handleReportCallback()` to `HandleIncomingMessage` that routes `rpt` domain callbacks to the correct handler
- [ ] 3.3 Implement direct-query handler for `۱۰ تراکنش اخیر` (construct `ReportRequest` with `kind: TransactionList, limit: 10`, call `ReportQuery`, render via `TransactionSummary`)
- [ ] 3.4 Implement direct-query handlers for today, yesterday, week-to-date, and month-to-date summaries (construct `ReportRequest` with computed period boundaries, call `ReportQuery`, render via `TransactionSummary`)

## 4. AI-assisted paths (search and custom report)

- [ ] 4.1 Add `AwaitingReport` type to `PendingInteractionType` enum
- [ ] 4.2 Implement search mode activation: create `PendingInteraction` with `AwaitingReport` type, send prompt
- [ ] 4.3 Implement custom report mode activation: same pattern, different prompt
- [ ] 4.4 Route `AwaitingReport` pending messages in `processNewMessage()` to the appropriate report extraction (search → `transaction_list`, custom → `transaction_summary`)
- [ ] 4.5 Validate custom report period ≤ 365 days before querying; reply with Persian error if exceeded

## 5. Richer custom summary rendering

- [ ] 5.1 Add `forCustomSummary()` method to `TransactionSummary` that renders split expense/income sections with percentages
- [ ] 5.2 Implement category ordering by amount descending within each section
- [ ] 5.3 Compute and render percentage for each category line
- [ ] 5.4 Handle edge cases: only expenses, only income, empty sections

## 6. Main menu integration

- [ ] 6.1 Update `primaryKeyboard()` to include the two new menu buttons in the grid
- [ ] 6.2 Update `menuCommandFromText()` to recognize the new button labels as commands
- [ ] 6.3 Add routing in `handleCommand()` for the new commands
- [ ] 6.4 Wire `handleCallback()` to dispatch `rpt` domain callbacks to `handleReportCallback()`
