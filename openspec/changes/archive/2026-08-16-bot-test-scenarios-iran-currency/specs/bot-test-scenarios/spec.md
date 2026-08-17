## Purpose

Provides a comprehensive test scenario document that captures all realistic user interactions with the LLM-powered accounting bot, including informal Persian, accent variations, currency ambiguity, edit flows, and long conversational follow-ups, serving as a QA reference for manual and automated testing.

## ADDED Requirements

### Requirement: Comprehensive test scenario file exists

The system SHALL include a test scenario file at `tests/scenarios/bot-conversation-scenarios.txt` that covers all categories of realistic user-bot interactions.

#### Scenario: File is present and readable

- **WHEN** a developer or QA engineer opens `tests/scenarios/bot-conversation-scenarios.txt`
- **THEN** the file contains structured, readable test scenarios in Persian with English annotations

### Requirement: Currency ambiguity scenarios for Iranian Toman

The test scenario file SHALL include scenarios covering the colloquial Iranian currency ambiguity where users say "X تومن" but mean different magnitudes depending on context and generation.

#### Scenario: "10 تومن" for small purchases

- **WHEN** the test scenario simulates a user saying "۱۰ تومن نون خریدم"
- **THEN** the scenario expects the bot to interpret this as 10,000 tomans (based on the price object "bread")

#### Scenario: "10 تومن" for larger purchases

- **WHEN** the test scenario simulates a user saying "۱۰ تومن بنزین زدم"
- **THEN** the scenario expects the bot to interpret this as 100,000 tomans or 1,000,000 tomans (based on fuel context)

#### Scenario: "10 تومن" for very large purchases

- **WHEN** the test scenario simulates a user saying "ماشینو ۱۰ تومن فروختم"
- **THEN** the scenario expects the bot to interpret this as 10,000,000 tomans or 100,000,000 tomans (based on car context)

#### Scenario: Explicit Toman amounts with no ambiguity

- **WHEN** the test scenario simulates a user saying "۵۰۰ هزار تومن"
- **THEN** the scenario expects the bot to interpret this as exactly 500,000 tomans

#### Scenario: Mixed informal and formal amounts in one message

- **WHEN** the test scenario simulates a user saying "۲۰ تومن تاکسی و ۲ میلیون اجاره دادم"
- **THEN** the scenario expects the bot to disambiguate both amounts based on their respective transaction objects

### Requirement: Informal Persian and accent variation scenarios

The test scenario file SHALL include scenarios with informal Persian, colloquialisms, spelling variations, and minor accent-influenced typing.

#### Scenario: Colloquial shortening

- **WHEN** the test scenario simulates a user saying "۵۰ دادم شارژ" (omitting units)
- **THEN** the scenario describes expected bot behavior for handling implicit currency units

#### Scenario: Accent-influenced spelling

- **WHEN** the test scenario simulates a user typing "داشتم میرفتم" as "داشتم میرفتم" or "داشتم میرفتم"
- **THEN** the scenario expects the bot to understand the intent regardless of minor spelling variations

#### Scenario: Mixed Persian and English

- **WHEN** the test scenario simulates a user saying "500 تومن gas زدم"
- **THEN** the scenario expects the bot to extract the amount and category correctly

#### Scenario: Typo-laden message

- **WHEN** the test scenario simulates a user saying "من ۵۰هرار تومن بابت قبا دادم" (typo for "پنجاه هزار")
- **THEN** the scenario expects the bot to recover the intended amount

### Requirement: Edit and correction scenarios

The test scenario file SHALL include scenarios where the user edits or corrects a previously stated transaction.

#### Scenario: User corrects amount

- **WHEN** the test scenario simulates:
  1. User: "۵۰ تومن ناهار"
  2. Bot: confirms 50,000 tomans for lunch
  3. User: "نه ۸۰ تومن بود"
- **THEN** the scenario expects the bot to update the amount to 80,000 tomans

#### Scenario: User corrects category

- **WHEN** the test scenario simulates:
  1. User: "۲۰۰ تومن تاکسی"
  2. Bot: confirms with transportation category
  3. User: "اسنپ بود نه تاکسی"
- **THEN** the scenario expects the bot to update the description while keeping the transaction

#### Scenario: User cancels a transaction

- **WHEN** the test scenario simulates:
  1. User: "۳۰ تومن کتاب"
  2. Bot: confirms
  3. User: "بیخیال، اشتباه گفتم"
- **THEN** the scenario expects the bot to discard the pending transaction

#### Scenario: Multi-turn edit with nested corrections

- **WHEN** the test scenario simulates:
  1. User: "۱۰۰ تومن رستوران"
  2. Bot: confirms
  3. User: "نه ۱۵۰"
  4. Bot: updates
  5. User: "آها نه ۱۲۰ تومن بود با احتساب انعام"
- **THEN** the scenario expects the bot to track the final correct amount of 120,000 tomans

### Requirement: Multi-transaction session scenarios

The test scenario file SHALL include scenarios with multiple transactions in a single conversational session.

#### Scenario: Multiple expenses in one message

- **WHEN** the test scenario simulates a user saying "امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم"
- **THEN** the scenario expects the bot to extract three separate transactions

#### Scenario: Sequential transactions over time

- **WHEN** the test scenario simulates a conversation spanning multiple messages:
  1. "۲۰ تومن تاکسی"
  2. (5 minutes later) "۳۰ تومن ناهار"
  3. (1 hour later) "۱۰۰ تومن خرید"
- **THEN** the scenario expects each transaction to be logged independently with correct timestamps

#### Scenario: Income and expense mixed in session

- **WHEN** the test scenario simulates:
  1. User: "۵۰ تومن حقوق گرفتم"
  2. User: "۲۰ تومنشو خرج کردم"
- **THEN** the scenario expects the bot to record one income and one expense, and optionally link them

### Requirement: Long follow-up conversation scenarios

The test scenario file SHALL include scenarios with extended conversational follow-ups beyond simple transaction entry.

#### Scenario: User asks for a report mid-conversation

- **WHEN** the test scenario simulates:
  1. User: "۲۰ تومن ناهار"
  2. Bot: confirms
  3. User: "کل خرج امروزم چقدر شد؟"
- **THEN** the scenario expects the bot to sum today's transactions and respond

#### Scenario: User asks about past transactions

- **WHEN** the test scenario simulates:
  1. User: "دیروز چقدر خرج کردم؟"
  2. Bot: responds with yesterday's total
  3. User: "اون ۵۰ تومن برای چی بود؟"
- **THEN** the scenario expects the bot to provide details of the specific transaction

#### Scenario: Conversational chit-chat mixed with transactions

- **WHEN** the test scenario simulates:
  1. User: "سلام خوبی؟"
  2. Bot: responds
  3. User: "امروز خیلی شلوغ بود"
  4. Bot: responds
  5. User: "راستی ۳۰ تومن ناهار دادم"
- **THEN** the scenario expects the bot to handle chit-chat and only extract the transaction from the relevant message

#### Scenario: User asks bot to edit a past transaction from days ago

- **WHEN** the test scenario simulates:
  1. User: "دیروز گفتم ۵۰ تومن ناهار ولی ۷۰ تومن بود"
- **THEN** the scenario expects the bot to locate and update the past transaction

### Requirement: Edge case and boundary scenarios

The test scenario file SHALL include edge cases and boundary conditions.

#### Scenario: Zero amount

- **WHEN** the test scenario simulates a user saying "امروز هیچی خرج نکردم"
- **THEN** the scenario expects the bot to acknowledge no transaction was recorded

#### Scenario: Very large amount

- **WHEN** the test scenario simulates a user saying "۵۰۰ میلیون تومن خونه خریدم"
- **THEN** the scenario expects the bot to correctly parse 500,000,000 tomans

#### Scenario: Amount with fractions

- **WHEN** the test scenario simulates a user saying "۱۰۰۰ تومن" (1000 tomans, the minimum meaningful unit)
- **THEN** the scenario expects the bot to accept 1000 tomans as valid (no sub-1000 amounts)

#### Scenario: User says "10" without currency unit

- **WHEN** the test scenario simulates a user saying "۱۰ تاکسی"
- **THEN** the scenario expects the bot to infer the unit as tomans and apply context-based magnitude

#### Scenario: User mixes currencies

- **WHEN** the test scenario simulates a user saying "۱۰ دلار دادم واسه فلان"
- **THEN** the scenario expects the bot to either reject or convert the foreign currency amount

#### Scenario: Repeated identical amounts across categories

- **WHEN** the test scenario simulates:
  1. "۲۰ تومن تاکسی"
  2. "۲۰ تومن ناهار"
  3. "۲۰ تومن شارژ"
- **THEN** the scenario expects the bot to correctly assign different categories to each

### Requirement: Prompt-engineering proposal for currency disambiguation

The test scenario file SHALL include or reference a companion proposal that describes how the LLM prompt can be augmented with real-world Iranian price examples to improve currency magnitude guessing.

#### Scenario: Price-anchoring examples in prompt

- **WHEN** the proposal is read
- **THEN** it includes a table of common Iranian goods/services with their approximate real-world prices in tomans, to be injected into the LLM system prompt

#### Scenario: Context-based magnitude inference

- **WHEN** the proposal describes the disambiguation logic
- **THEN** it explains that the LLM should use the transaction object (e.g., "bread", "taxi", "car", "house") as a key to look up the approximate price range and infer the intended magnitude of "X تومن"
