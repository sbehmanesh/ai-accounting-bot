## Purpose

Provides the category data model (table, seeded major Persian expense/income categories), attaches a category to each transaction, and extends expense/income extraction so the AI layer proposes a category constrained to the seeded set — keeping the user's own data private and categorized consistently.

## ADDED Requirements

### Requirement: Category data model

The system SHALL maintain a `categories` table holding major Persian expense and income categories seeded at deployment. Each transaction SHALL carry an optional, nullable category reference so existing transactions remain valid without a category. The category reference SHALL be indexed together with the owning user where relevant.

#### Scenario: Seeded categories present

- **WHEN** the system is deployed
- **THEN** the major Persian expense and income categories exist in the database via a seeder

#### Scenario: Existing transactions keep no category

- **WHEN** the category column is added to existing transactions
- **THEN** all pre-existing transactions keep a null category and are still queryable, rendering as «بدون دسته»

### Requirement: Category extraction on expense and income

For `expense` and `income` intents, the transaction-extraction stage SHALL propose a category selected from the seeded category set. The proposed category SHALL be validated against the seeded set before persistence; an out-of-set or unknown proposal SHALL be left null rather than persisted with a fabricated category.

#### Scenario: Expense categorized

- **WHEN** the user sends "۵۰ هزار تومن برای تاکسی دادم"
- **THEN** the extracted intent carries a category matching the seeded transportation category

#### Scenario: Unknown category left null

- **WHEN** the model proposes a category that is not in the seeded set
- **THEN** the system leaves the transaction's category null and still persists the transaction, rather than inventing one

### Requirement: Category shown in transaction summaries

When the system presents a transaction summary or confirmation to the user, it SHALL show the transaction's category in Persian, or «بدون دسته» when the category is null.

#### Scenario: Categorized transaction displayed

- **WHEN** the system shows a confirmation for a categorized expense
- **THEN** the Persian summary includes the category name

#### Scenario: Uncategorized transaction displayed

- **WHEN** the system shows a confirmation for a transaction with no category
- **THEN** the Persian summary shows «بدون دسته» in place of a category

### Requirement: Categories used as report filters

The seeded categories SHALL be usable as filters in report requests, matched by the query layer against the user's own transactions. A report filtered by category SHALL include only transactions whose category matches.

#### Scenario: Report filtered by seeded category

- **WHEN** the user requests "جمع خرج‌های خوراک این ماه"
- **THEN** the summary includes only transactions whose category is the seeded food category
