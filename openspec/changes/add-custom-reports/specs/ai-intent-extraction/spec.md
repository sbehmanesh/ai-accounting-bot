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
