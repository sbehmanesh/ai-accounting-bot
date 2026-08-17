## MODIFIED Requirements

### Requirement: Ambiguity and missing information
The system SHALL recognize ambiguous input and SHALL NOT silently invent missing amounts, people, dates, or transaction types. When information is missing or ambiguous, the model SHALL return `requires_confirmation=true`, a confidence value, and a `missing_information` list, and the system SHALL ask the user a Persian clarifying question. A user message expressing **future intent** (a plan to spend/receive later, e.g. «فردا میخوام ۲۰۰ تومن خرید کنم») or a **hypothetical/conditional** (e.g. «اگه ۲۰۰ تومن میدادم چی میشد؟») SHALL be treated as not-yet-real and SHALL NOT be recorded as a confirmed transaction; the model SHALL return `transaction_type=unknown`, `amount=null`, `requires_confirmation=true`, and a `missing_information` list naming the reason (`future_intent` or `hypothetical`), and the system SHALL ask the user in Persian to confirm only once the event has actually occurred.

#### Scenario: Ambiguous payment
- **WHEN** the user sends "به علی پول دادم"
- **THEN** the model returns `requires_confirmation=true` with `transaction_type` flagged as missing/ambiguous, and the system asks in Persian whether it was a loan or an expense

#### Scenario: Future intent is not recorded
- **WHEN** the user sends "فردا میخوام ۲۰۰ تومن خرید کنم"
- **THEN** the model returns `transaction_type=unknown`, `amount=null`, and `requires_confirmation=true` with `future_intent` in `missing_information` — the system does not persist an expense for a future purchase, and instead asks the user to record it once it has happened

#### Scenario: Hypothetical is not recorded
- **WHEN** the user sends "اگه ۲۰۰ تومن میدادم چی میشد؟"
- **THEN** the model returns `transaction_type=unknown`, `amount=null`, and `requires_confirmation=true` with `hypothetical` in `missing_information` — no transaction is persisted for a "what if" statement

#### Scenario: Informational price statement is not recorded
- **WHEN** the user sends "قیمت دلار شده ۵۰ تومن"
- **THEN** no transaction is extracted — the message is informational, not a spent or received amount

## ADDED Requirements

### Requirement: Tense and modality rule in the transaction prompt
The Persian transaction-analysis prompt SHALL instruct the model to classify the tense/modality of the user’s message before extracting a transaction. A past or completed action («دادم», «گرفتم», «فروختم», «خریدم») SHALL be recorded normally. A future-tense action — marked by future/irrealis markers such as «فردا», «هفته بعد», «ماه آینده», «فردا … میخوام … کنم/بخرم/بدم» — SHALL be refused (not recorded). A hypothetical/conditional clause («اگه/اگر … می‌دادم/بود، چی میشد؟») SHALL be refused. The presence of an amount and an object SHALL NOT by itself cause a record; tense/modality takes priority. The refusal SHALL set `transaction_type=unknown`, `amount=null`, `requires_confirmation=true`, and name the reason in `missing_information`. The rule SHALL be present in both the OpenAI and Gemini prompt variants, and SHALL be accompanied by worked examples anchoring tense over the amount.

#### Scenario: Prompt carries the tense rule
- **WHEN** the transaction-analysis system prompt is rendered
- **THEN** it contains an explicit rule that future-tense and hypothetical messages are not recorded, and worked examples distinguishing «فردا … می‌کنم» (refused) from «دیروز … خریدم» (recorded)

#### Scenario: Gemini variant carries the same rule
- **WHEN** the Gemini prompt variant is rendered (the configured schema provider is `gemini`)
- **THEN** it contains the same tense/modality rule and worked examples as the OpenAI variant, in addition to its null-default note

#### Scenario: Past-tense purchase is still recorded
- **WHEN** the user sends "دیروز ۲۰۰ تومن خریدم"
- **THEN** the model records an expense of the resolved amount with `transaction_date` set to yesterday — the tense rule refuses only future/hypothetical, not past
