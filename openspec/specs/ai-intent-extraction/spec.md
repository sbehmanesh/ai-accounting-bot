## MODIFIED Requirements

### Requirement: Structured transaction intent output
The system SHALL extract a structured transaction intent from a Persian user message. The model output SHALL carry a `transactions` array whose elements are individual transaction intents (each with its own `transaction_type`, `amount`, `currency`, `category`, `transaction_date`, `counterparty`, `confidence`, `requires_confirmation`, and `missing_information`). A message describing a single transaction SHALL produce an array of exactly one element. A message describing N distinct transactions (each an independent amount + object joined by «،» or «و») SHALL produce an array of N elements — one per transaction — without collapsing or summing them. Each element SHALL be independently validatable and persistable.

#### Scenario: Persian expense extracted
- **WHEN** the user sends "امروز ۳۰۰ هزار تومن برای تاکسی دادم"
- **THEN** the structured intent carries a single-element `transactions` array whose element has `transaction_type=expense`, `amount=300000`, `transaction_date`=today, and the transportation category

#### Scenario: Multiple expenses in one message
- **WHEN** the user sends "امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم"
- **THEN** the structured intent carries a three-element `transactions` array: 20,000 tomans — breakfast (food); 50,000 tomans — lunch (food); 30,000 tomans — dinner (food) — none collapsed or summed

#### Scenario: Single transaction stays single-element
- **WHEN** the user sends a message describing exactly one transaction
- **THEN** the `transactions` array has exactly one element — legacy single-intent consumers see a one-element list and behave unchanged

## ADDED Requirements

### Requirement: Message dispatch classification

Before transaction extraction runs, the AI layer SHALL classify every inbound message (text OR voice) into exactly one of `transaction`, `report`, or `other`. Voice messages SHALL be classified on their audio content exactly like text messages and SHALL NOT bypass classification. Only messages classified as `transaction` SHALL proceed to transaction extraction; `report` SHALL route to the report-extraction stage; `other` SHALL take the fallback path. The classification output SHALL be validated before it drives routing.

#### Scenario: Voice classified the same as text

- **WHEN** a user sends a voice message that is a report request
- **THEN** the AI layer classifies it as `report` on the audio content, the same way it would for an equivalent text message, and the system routes it to report extraction rather than transaction extraction

#### Scenario: Only transaction-classified messages are extracted

 - **WHEN** the dispatch stage classifies a message as `report` or `other`
 - **THEN** transaction extraction SHALL NOT run for that message
 
 ### Requirement: Swappable multimodal AI abstraction
 The system SHALL depend on a multimodal AI interface, not on any specific provider. A concrete implementation SHALL talk to an OpenAI-compatible endpoint via the standard Laravel OpenAI SDK. Another provider implementation MAY be introduced later without changing business logic.
 
 #### Scenario: Replace provider without touching business logic
 - **WHEN** the OpenAI-compatible implementation is swapped for a different provider implementation of the same interface
 - **THEN** business logic, intent validation, and confirmation flows are unchanged
 
 ### Requirement: OpenAI-compatible provider configuration
 The provider endpoint, API key, model, timeout, and retries SHALL be environment-driven and configurable. The system SHALL route requests to a configurable base URI so any OpenAI-compatible endpoint can be used.
 
 #### Scenario: Point at a different compatible endpoint
 - **WHEN** the operator sets a different base URI and model in configuration
 - **THEN** subsequent AI requests use that endpoint and model with no code change
 
 ### Requirement: Multimodal input including audio (no STT)
 The system SHALL accept text, image, and audio as model input — including combinations such as image + text and audio + text. Voice SHALL be sent directly to the model and SHALL NOT pass through a separate speech-to-text stage.
 
 #### Scenario: Voice to model directly
 - **WHEN** a user sends a Persian voice message describing a transaction
 - **THEN** the audio is forwarded to the model as audio input and the system does not transcribe it through a separate STT service first
 
 #### Scenario: Image plus caption
 - **WHEN** a user sends a receipt image with a Persian caption
 - **THEN** the system sends both the image and the caption text to the model in one request
 
 ### Requirement: Extensible transaction types
 The transaction-type set SHALL be designed so additional types can be added without rewriting the extraction or confirmation pipeline.
 
 #### Scenario: Add a new type later
 - **WHEN** a new transaction type is introduced in a later phase
 - **THEN** it is added through configuration/typing without altering the existing extraction-to-confirmation contract for existing types
 
 ### Requirement: Validate all AI output
 The system SHALL validate every model response against the expected schema before any business logic consumes it. Malformed, invalid-JSON, or schema-violating output SHALL be rejected and SHALL NOT trigger any database write.
 
 #### Scenario: Malformed JSON
 - **WHEN** the model returns non-JSON or schema-violating output
 - **THEN** the system rejects it, logs the failure, and asks the user in Persian to try again instead of persisting anything

 ### Requirement: Ambiguity and missing information
 The system SHALL recognize ambiguous input and SHALL NOT silently invent missing amounts, people, dates, or transaction types. When information is missing or ambiguous for a given element, that element SHALL carry `requires_confirmation=true`, a confidence value, and a `missing_information` list. A message that mixes one clear transaction with one ambiguous one SHALL produce a `transactions` array whose clear element is a normal intent and whose ambiguous element carries `requires_confirmation=true` — the bot SHALL NOT collapse the whole message to ambiguous when some elements are clear.
 
 #### Scenario: Ambiguous payment
 - **WHEN** the user sends "به علی پول دادم"
 - **THEN** the single-element `transactions` array carries an element with `requires_confirmation=true` and `transaction_type` flagged as missing/ambiguous, and the system asks in Persian whether it was a loan or an expense
 
 ### Requirement: Persian prompt architecture
 The prompt SHALL be defined in dedicated prompt definitions, not inside controllers or webhook handlers. It SHALL instruct the model to understand Persian conversational and colloquial language, analyze audio/image/text, identify intent, extract entities, infer relative dates, identify ambiguity, avoid inventing missing information, return structured JSON, provide confidence, and distinguish observed, inferred, and uncertain information.
 
 #### Scenario: Colloquial speech understood
 - **WHEN** the user speaks colloquial Persian such as "امروز یه میلیون به رضا قرض دادم"
 - **THEN** the structured intent correctly extracts the amount and counterparty despite the colloquial phrasing
 
 #### Scenario: No invented values
 - **WHEN** input lacks an amount or date
 - **THEN** the model marks the field missing rather than fabricating a value, and the system asks the user to supply it
 
 ### Requirement: Provider error handling
 The system SHALL handle provider timeouts, rate limits, malformed responses, and unsupported media gracefully, SHALL retry where appropriate up to configured limits, and SHALL expose only a friendly Persian message to the user when the request ultimately fails.
 
 #### Scenario: Rate limited provider
 - **WHEN** the provider returns a rate-limit error after retries are exhausted
 - **THEN** the system logs the failure and tells the user in Persian to try again shortly, without exposing the provider error
 
 ### Requirement: Never let AI write to the database
 The system SHALL NOT allow model output to perform database operations directly. All persistence SHALL be performed by Laravel business logic after validation.
 
 #### Scenario: Intent does not persist itself
 - **WHEN** the model returns a complete transaction intent
 - **THEN** the transaction is only persisted after Laravel validation and the user's confirmation, never by the AI layer
 
 ## Purpose
 
 Turns a user's Persian text, voice, or image input into a validated structured transaction intent using a swappable multimodal LLM behind an OpenAI-compatible provider — with voice sent directly to the model (no separate speech-to-text pipeline) — while keeping Laravel as the source of truth and never trusting model output.
 
### Requirement: Toman magnitude disambiguation

When a user states an amount as bare «X تومن» (or «X» with the unit elided) without an explicit unit word (`هزار`, `میلیون`, `میلیارد`), the transaction-extraction stage SHALL resolve the true magnitude from the transaction object before emitting `amount`. It SHALL NOT record the literal digit X as a clean toman amount. The resolution SHALL follow, in order: (1) explicit units, when present, take absolute priority; (2) the transaction object is matched to the price-anchoring reference table and X is placed as the most-significant digits in the middle of that object's toman range; (3) no resolved amount below 1,000 tomans is ever emitted as a clean transaction; (4) when two magnitudes are equally plausible for an object, the lower one is chosen; (5) when the object is absent from the table, the model falls back to general price knowledge using the same magnitude logic. A resolved amount that cannot be confidently placed in any range SHALL be flagged ambiguous (`requires_confirmation=true`), never silently recorded.

#### Scenario: Bare «10 تومن» for a car sale resolves to milliard magnitude, not the literal 10
- **WHEN** the user sends «ماشینو ۱۰ تومن فروختم»
- **THEN** the extracted intent carries an income `amount` in the milliard-magnitude range derived from the car entry of the price-anchoring table — never the literal `10`

#### Scenario: Bare «10 تومن» for rent resolves to the million magnitude
- **WHEN** the user sends «۱۰ تومن اجاره دادم»
- **THEN** the extracted intent carries an expense `amount` of 10,000,000 tomans (rent range 5,000,000–50,000,000; «10» placed as 10,000,000), never the literal `10`

#### Scenario: Bare «10 تومن» for salary resolves to the million magnitude
- **WHEN** the user sends «۱۰ تومن حقوق گرفتم»
- **THEN** the extracted intent carries an income `amount` of 10,000,000 tomans (salary range 5,000,000–50,000,000), never the literal `10`

#### Scenario: Bare «10 تومن» for bread resolves to the thousand magnitude
- **WHEN** the user sends «۱۰ تومن نون خریدم»
- **THEN** the extracted intent carries an expense `amount` of 10,000 tomans (bread range 5,000–50,000)

#### Scenario: Explicit units override context guessing
- **WHEN** the user sends «۵۰۰ هزار تومن شارژ خریدم»
- **THEN** the extracted amount is exactly 500,000 tomans — no magnitude inference is performed because the explicit `هزار` unit is present

#### Scenario: Ambiguous magnitude is flagged, not silently recorded
- **WHEN** a bare «X تومن» amount cannot be confidently placed in the object's price range
- **THEN** the intent carries `requires_confirmation=true` and the system asks the user to confirm the magnitude, rather than persisting a guessed value as a clean transaction

### Requirement: Price-anchoring reference in the transaction prompt

The Persian transaction-analysis prompt SHALL include a curated price-anchoring table mapping common Iranian goods and services (bread, milk, taxi, fuel, mobile top-up, utility bills, rent, house, car, salary, loan, etc.) to their approximate real-world toman price ranges, plus a worked-example block showing how a bare «X تومن» resolves against the table. The table and examples SHALL be present in both the OpenAI and Gemini prompt variants. The prompt SHALL instruct the model to use this table as the primary magnitude reference and to fall back to general price knowledge only for objects not in the table.

#### Scenario: Prompt carries the anchoring table
- **WHEN** the transaction-analysis system prompt is rendered
- **THEN** it contains the price-anchoring table with toman ranges for at least bread, taxi, fuel, rent, car, and salary, and a worked example mapping «۱۰ تومن ماشین» to a milliard-magnitude amount

#### Scenario: Gemini variant carries the same table
- **WHEN** the Gemini prompt variant is rendered (the configured schema provider is `gemini`)
- **THEN** it contains the same price-anchoring table and magnitude rules as the OpenAI variant, in addition to its null-default note

### Requirement: Multi-transaction split rule in the transaction prompt
The Persian transaction-analysis prompt SHALL instruct the model to split a message into one `transactions` element per distinct transaction before extracting. A transaction is delimited by an independent amount + object pair; the connectors «،» (Persian comma) and «و» joining such pairs delimit separate transactions. A connector joining an amount to a single shared object (e.g. «۲۰ تومن ناهار با نوشابه») SHALL NOT split — it remains one transaction. The split rule SHALL be present in both the OpenAI and Gemini prompt variants and SHALL be accompanied by worked examples.

#### Scenario: Prompt carries the split rule
- **WHEN** the transaction-analysis system prompt is rendered
- **THEN** it contains an explicit rule to emit one `transactions` element per distinct amount+object pair, and a worked example splitting «۲۰ تومن ناهار و ۱۰ تومن نوشابه» into two elements

#### Scenario: "با" does not split
- **WHEN** the user sends "۲۰ تومن ناهار با نوشابه"
- **THEN** the `transactions` array has exactly one element (20,000 tomans for lunch with drink), not two

#### Scenario: Gemini variant carries the same rule
- **WHEN** the Gemini prompt variant is rendered (the configured schema provider is `gemini`)
- **THEN** it contains the same multi-transaction split rule and worked examples as the OpenAI variant, in addition to its null-default note

### Requirement: Batch confirmation — multiple active confirmations
When a single user message yields N transactions, the system SHALL create N
pending confirmation interactions that are all active simultaneously. The user
SHALL be able to confirm, cancel, or edit each one independently. Confirming or
cancelling one SHALL NOT affect the other N−1 confirmations.

#### Scenario: Three confirmations from one message all stay active
- **WHEN** the user sends "۲۰ تومن ناهار و ۱۰ تومن نوشابه" and the model extracts 2 transactions
- **THEN** the bot sends 2 confirmation messages, each with its own confirm/cancel/edit inline buttons
- **AND** clicking confirm on the first one succeeds (not "expired")
- **AND** clicking cancel on the second one succeeds (not "expired"), even after the first was confirmed, cancelled, or edited

### Requirement: Edit conflict resolution
When the user taps "edit" on a confirmation while an edit is already in
progress on a different confirmation, the system SHALL detect the conflict
and SHALL present a resolution prompt with two inline buttons:
"باشه ویرایش همون قبلی رو ادامه می‌دم" and "ولش کن بریم برای ویرایش این یکی".
The system SHALL NOT silently supersede the in-progress edit.

#### Scenario: Edit conflict detected and resolved
- **WHEN** the user has 2 active confirmations (A and B)
- **AND** the user taps "edit" on A, then taps "edit" on B while A's edit is active
- **THEN** the bot shows the conflict resolution message with two buttons
- **AND** tapping "continue old edit" acks the callback and keeps A's edit active
- **AND** tapping "abandon old, start new" supersedes A's edit and starts B's edit

### Requirement: Confirmation/cancel message edit
When the user confirms or cancels a transaction, the system SHALL edit the
original confirmation message to replace the inline keyboard with a status
indicator showing the result.

#### Scenario: Confirm edits the message
- **WHEN** the user taps "confirm" on a pending transaction
- **THEN** the bot edits the original message to show "✅ تأیید شد" without the inline keyboard
