## Why

Users currently must type natural-language queries to get reports, which requires an AI round-trip for every single request — even for common, deterministic queries like "today's summary" or "last 10 transactions." This is slow, expensive, and undiscoverable. Adding structured menu buttons for the most frequent report types eliminates AI latency for the majority of use cases, makes the feature discoverable, and keeps the user experience fast and predictable.

## What Changes

- Add two new reply-keyboard buttons to the main menu: `📋 لیست تراکنش‌ها` and `📊 گزارش حساب`
- Each button opens an inline-keyboard sub-menu with deterministic or AI-assisted options:
  - **Transaction list sub-menu**: `۱۰ تراکنش اخیر` (direct query, zero LLM), `جست‌وجوی تراکنش‌ها` (free-text, reuses existing AI report extraction)
  - **Account report sub-menu**: `گزارش حساب امروز`, `گزارش حساب دیروز`, `گزارش حساب از اول هفته`, `گزارش حساب از اول ماه` (all direct queries, zero LLM), `گزارش دلخواه` (free-text with ≤1 year period validation, reuses existing AI report extraction)
- Week and month boundaries use the Jalali calendar (week starts Saturday, month starts on Jalali 1st)
- The custom report (`گزارش دلخواه`) renders a richer summary format than the existing one: separate expense/income sections, each category with its sum and percentage of total, ordered by most spent/received, all with Persian digits and number formatting
- Update the `/help` text to include all new menu items in informal Persian with emoji/icons
- Zero-LLM paths work entirely through the existing `ReportQuery` and `TransactionSummary` services — no new query layer needed

### Bug Fixes
- **Bug**: The `transactions` and `report` menu commands are not included in the early-return command gate in `process()`, causing both menu buttons to fall through to AI processing instead of showing their respective sub-menus. The early-return gate at line 96 only checks for `['start', 'help', 'balance', 'cancel', 'link']` but omits `transactions` and `report`, so tapping `📋 لیست تراکنش‌ها` or `📊 گزارش حساب` is treated as a regular message and routed to the AI classification pipeline instead of `onTransactions()` or `onReportMenu()`.

## Capabilities

### New Capabilities
- `menu-reports`: Deterministic, menu-driven access to the three most common report shapes (recent transactions, period summary, search) through reply- and inline-keyboard buttons, with zero AI cost for the fixed-period paths and a richer custom-period summary format

### Modified Capabilities
- `report-generation`: The custom-period summary report now renders expense and income categories in separate sections, each with a percentage-of-total, ordered by amount descending. The existing flat combined-category rendering is unchanged for AI-extracted summaries.

## Impact

- `lang/fa/messages.php`: new menu labels, sub-menu messages, custom report format strings, updated help text
- `app/Domain/Messaging/CallbackPayload.php`: new `DOMAIN_REPORT = 'rpt'` domain and helpers
- `app/Actions/HandleIncomingMessage.php`: new callback routing for report domain, direct-query handlers, custom-report period validation
- `app/Services/Finance/TransactionSummary.php`: new richer summary renderer (percentages, split sections)
- `app/Services/JalaliDate.php`: `startOfWeek()`, `startOfMonth()` helpers
- `app/Services/Reports/ReportQuery.php`: no changes needed (reused as-is)
