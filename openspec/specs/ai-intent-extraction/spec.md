## MODIFIED Requirements

### Requirement: Structured transaction intent output
The model SHALL return structured JSON representing a transaction intent. The system SHALL parse it into typed DTOs/value objects, not arbitrary arrays. Output SHALL support at least `intent`, `transaction_type` (`expense`, `income`, `loan_given`, `loan_received`, `debt_repayment`, `receivable_repayment`, `transfer`, `unknown`), `amount`, `currency`, `counterparty` (name + confidence), `transaction_date`, optional `due_date`, optional `category` (proposed only for `expense` and `income`, constrained to the seeded category set), `description`, `confidence`, `requires_confirmation`, and `missing_information`.

#### Scenario: Persian expense extracted
- **WHEN** the user sends "امروز ۳۰۰ هزار تومن برای تاکسی دادم"
- **THEN** the model returns a structured intent with `transaction_type=expense`, amount normalized to the base currency, a transaction date of today, and a category matching the seeded transportation category

#### Scenario: Loan with due date
- **WHEN** the user sends "۵۰۰ هزار تومن به علی قرض دادم، گفت هفته بعد پس میده"
- **THEN** the structured intent carries `transaction_type=loan_given`, counterparty name `علی`, and a due date computed from "هفته بعد"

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
 The system SHALL recognize ambiguous input and SHALL NOT silently invent missing amounts, people, dates, or transaction types. When information is missing or ambiguous, the model SHALL return `requires_confirmation=true`, a confidence value, and a `missing_information` list, and the system SHALL ask the user a Persian clarifying question.
 
 #### Scenario: Ambiguous payment
 - **WHEN** the user sends "به علی پول دادم"
 - **THEN** the model returns `requires_confirmation=true` with `transaction_type` flagged as missing/ambiguous, and the system asks in Persian whether it was a loan or an expense
 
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
 
