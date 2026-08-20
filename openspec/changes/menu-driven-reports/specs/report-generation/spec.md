## MODIFIED Requirements

### Requirement: Transaction summary report

A `transaction_summary` report SHALL return, for the period: the total sum of expenses, the total sum of income, and the combined sum per major category for both expenses and income. Only categories that have matching transactions in the period SHALL appear in the per-category breakdown. When rendered as a custom report (triggered via the `گزارش دلخواه` menu path), the summary SHALL additionally render expense and income categories in separate sections, each ordered by amount descending, with each category showing its percentage of the section total. The existing combined-category rendering SHALL remain unchanged for AI-extracted summaries.

#### Scenario: Summary totals returned

- **WHEN** the user requests "این ماه چقدر خرج کردم؟"
- **THEN** the system returns the sum of all expenses and the sum of all income for the month, rendered in Persian

#### Scenario: Per-category breakdown

- **WHEN** the user requests a summary for a month with expenses across multiple categories
- **THEN** the system returns a per-category combined sum for each category that has matching transactions, and omits empty categories

#### Scenario: Summary with category filter

- **WHEN** the user requests "جمع خرج‌های خوراک این ماه"
- **THEN** the summary is limited to the food category while still reporting expense and income totals for that category

#### Scenario: Custom summary with separate expense and income sections

- **WHEN** the user requests a custom summary via the `گزارش دلخواه` menu path for a period with both expenses and income
- **THEN** the report renders total expenses and a per-category expense breakdown with percentages, followed by total income and a per-category income breakdown with percentages, with categories ordered by amount descending within each section

#### Scenario: Custom summary with percentages

- **WHEN** the user requests a custom summary for a period where the food category accounts for 40% of total expenses
- **THEN** the food category line shows its sum and "۴۰٪" next to it
