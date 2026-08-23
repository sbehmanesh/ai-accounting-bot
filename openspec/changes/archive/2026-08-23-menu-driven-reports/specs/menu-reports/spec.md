## Purpose

Provides deterministic, menu-driven access to the most common report shapes through reply- and inline-keyboard buttons, eliminating AI round-trips for fixed-period queries and offering a richer custom-period summary format.

## ADDED Requirements

### Requirement: Main menu includes transaction list and account report buttons

The main reply keyboard SHALL include two new buttons alongside the existing `💰 بدهی ها و طلبکاری ها`, `📚 راهنما`, and `✖️ لغو`: `📋 لیست تراکنش‌ها` and `📊 گزارش حساب`. Tapping either button SHALL send the corresponding label as a text message, which the system SHALL recognize as a command and respond with an explanation message and an inline keyboard.

#### Scenario: User taps transaction list button

- **WHEN** the user taps the `📋 لیست تراکنش‌ها` reply-keyboard button
- **THEN** the system sends a Persian explanation message with an inline keyboard containing `۱۰ تراکنش اخیر` and `جست‌وجوی تراکنش‌ها`

#### Scenario: User taps account report button

- **WHEN** the user taps the `📊 گزارش حساب` reply-keyboard button
- **THEN** the system sends a Persian explanation message with an inline keyboard containing `گزارش حساب امروز`, `گزارش حساب دیروز`, `گزارش حساب از اول هفته`, `گزارش حساب از اول ماه`, and `گزارش دلخواه`

### Requirement: Recent transactions direct query

When the user taps `۱۰ تراکنش اخیر`, the system SHALL query the 10 most recent transactions for the user directly, without invoking the AI layer. The result SHALL be rendered as a Persian transaction list using the existing list-rendering path.

#### Scenario: Recent transactions returned

- **WHEN** the user taps `۱۰ تراکنش اخیر` and has at least one transaction
- **THEN** the system returns the 10 most recent transactions in Persian, ordered newest-first, with zero AI calls

#### Scenario: No transactions exist

- **WHEN** the user taps `۱۰ تراکنش اخیر` and has no transactions
- **THEN** the system replies in Persian that no transactions were found

### Requirement: Fixed-period summary reports

Tapping any of `گزارش حساب امروز`, `گزارش حساب دیروز`, `گزارش حساب از اول هفته`, or `گزارش حساب از اول ماه` SHALL compute the period boundaries deterministically without any AI call and run a transaction summary query. Week boundaries SHALL use the Jalali calendar where the week starts on Saturday; month boundaries SHALL use the first day of the current Jalali month.

#### Scenario: Today's summary

- **WHEN** the user taps `گزارش حساب امروز`
- **THEN** the system queries transactions from today's Gregorian date, renders totals and per-category breakdown in Persian, with zero AI calls

#### Scenario: Yesterday's summary

- **WHEN** the user taps `گزارش حساب دیروز`
- **THEN** the system queries transactions from yesterday's Gregorian date, renders the summary in Persian, with zero AI calls

#### Scenario: Week-to-date summary

- **WHEN** the user taps `گزارش حساب از اول هفته` on a Wednesday (Jalali)
- **THEN** the period starts on the most recent Jalali Saturday and ends today, and the summary is rendered in Persian

#### Scenario: Month-to-date summary

- **WHEN** the user taps `گزارش حساب از اول ماه`
- **THEN** the period starts on the 1st of the current Jalali month and ends today, and the summary is rendered in Persian

#### Scenario: Empty period

- **WHEN** the user taps any fixed-period summary button and no transactions exist in that period
- **THEN** the system replies in Persian that no matching transactions were found

### Requirement: Transaction search reuses AI extraction

When the user taps `جست‌وجوی تراکنش‌ها`, the system SHALL enter a free-text mode where the user's next message is routed to the existing AI report-extraction pipeline with report kind forced to `transaction_list`. The system SHALL acknowledge the mode switch with a Persian prompt asking the user to describe what they are looking for.

#### Scenario: Search mode activated

- **WHEN** the user taps `جست‌وجوی تراکنش‌ها`
- **THEN** the system sends a Persian prompt asking the user to describe their search and awaits their next message, which is routed to the existing AI report extraction

#### Scenario: Search result rendered

- **WHEN** the user types "خرج‌های خوراک مرداد" after entering search mode
- **THEN** the system extracts a report request via AI, runs the transaction list query, and renders the result in Persian

### Requirement: Custom report with period validation

When the user taps `گزارش دلخواه`, the system SHALL enter a free-text mode where the user's next message is routed to the existing AI report-extraction pipeline with report kind forced to `transaction_summary`. After extraction, the system SHALL validate that the requested period does not exceed 365 days. If the period exceeds the limit, the system SHALL reject the request with a Persian message asking the user to narrow the range. If valid, the system SHALL render the richer custom summary format.

#### Scenario: Custom report mode activated

- **WHEN** the user taps `گزارش دلخواه`
- **THEN** the system sends a Persian prompt asking the user to describe the period they want a report for

#### Scenario: Valid custom period

- **WHEN** the user types "از اول فروردین تا آخر خرداد" and the period is ≤365 days
- **THEN** the system extracts the period via AI, runs the summary query, and renders the richer custom summary format

#### Scenario: Period exceeds one year

- **WHEN** the user requests a period longer than 365 days
- **THEN** the system replies in Persian that the period must not exceed one year and asks the user to narrow the range

#### Scenario: Ambiguous custom report

- **WHEN** the user types something that cannot be parsed as a period
- **THEN** the system replies in Persian asking the user to try again with a clearer time range

### Requirement: Richer custom summary format

The custom summary report SHALL render expense and income in separate sections. Each section SHALL list categories ordered by total amount descending, with each category showing its sum and its percentage of the section total. Categories with zero transactions in the period SHALL be omitted. All amounts SHALL use Persian digits with number formatting.

#### Scenario: Custom summary with both expense and income

- **WHEN** the user requests a custom summary for a period with both expenses and income
- **THEN** the report renders total expenses, a per-category expense breakdown with percentages, total income, and a per-category income breakdown with percentages, all in Persian digits

#### Scenario: Custom summary with only expenses

- **WHEN** the user requests a custom summary for a period with only expenses
- **THEN** the report renders total expenses and a per-category expense breakdown with percentages, and omits the income section entirely

#### Scenario: Custom summary with only income

- **WHEN** the user requests a custom summary for a period with only income
- **THEN** the report renders total income and a per-category income breakdown with percentages, and omits the expense section entirely

### Requirement: Help text includes all menu features

The `/help` command and `📚 راهنما` button SHALL display an updated help text that lists all menu-driven features in informal Persian, including emoji/icons where appropriate. The text SHALL mention the transaction list, account report, and their sub-options.

#### Scenario: Help shows all features

- **WHEN** the user sends `/help` or taps `📚 راهنما`
- **THEN** the system replies with a Persian help message that includes the new menu items alongside existing features

### Requirement: Menu button commands route to the correct handler

When the user taps the `📋 لیست تراکنش‌ها` or `📊 گزارش حساب` reply-keyboard button, the system SHALL route the message to the correct sub-menu handler (`onTransactions` or `onReportMenu` respectively) instead of falling through to the AI classification pipeline. The command routing SHALL include `transactions` and `report` in the set of commands that bypass AI processing.

#### Scenario: Transactions button routes to sub-menu

- **WHEN** the user taps `📋 لیست تراکنش‌ها`
- **THEN** the system SHALL dispatch to `onTransactions()` and show the transaction list sub-menu, without any AI call

#### Scenario: Report button routes to sub-menu

- **WHEN** the user taps `📊 گزارش حساب`
- **THEN** the system SHALL dispatch to `onReportMenu()` and show the account report sub-menu, without any AI call
