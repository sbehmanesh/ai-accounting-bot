## Purpose

Guarantees that everything the user sees is Persian, that dates shown to the user are Jalali, and that Jalali↔Gregorian conversion is centralized and reusable so no part of the system reinvents date conversion or locale handling.

## ADDED Requirements

### Requirement: Persian user-facing text
All text the system sends to the user on Telegram or Bale SHALL be in Persian, including greetings, command responses, summaries, confirmation prompts, clarification questions, and error messages. System-internal logs MAY be in English.

#### Scenario: Error message is Persian
- **WHEN** an internal error occurs while processing a user message
- **THEN** the message shown to the user is a concise Persian phrase with no internal/English stack details

### Requirement: Jalali dates for users
All dates shown to the user SHALL be Jalali. The system SHALL store canonical Gregorian dates internally and convert them to Jalali only at the user-facing boundary.

#### Scenario: Transaction date displayed as Jalali
- **WHEN** the system shows a transaction summary with today's date
- **THEN** the date shown to the user is the Jalali equivalent of the internal Gregorian date

### Requirement: Centralized Jalali↔Gregorian conversion
The system SHALL provide one centralized conversion utility used by all user-facing code. Conversion SHALL be deterministic and round-trip stable, and SHALL not be reimplemented in multiple places.

#### Scenario: Round-trip stability
- **WHEN** a Gregorian date is converted to Jalali and back to Gregorian
- **THEN** the result equals the original Gregorian date

### Requirement: Persian number and amount formatting
Numbers and currency amounts shown to the user SHALL be rendered in Persian digits where appropriate, with amounts expressed in the user's currency (IRR base, with Persian presentation).

#### Scenario: Amount rendered in Persian
- **WHEN** the system shows an amount of 500000 IRR
- **THEN** it is rendered with Persian digits in the user-facing summary

### Requirement: Persian input accepted
The system SHALL accept Persian text and Persian voice as first-class input, including colloquial forms and Persian digits, and SHALL normalize Persian digits to a canonical form for internal processing where needed.

#### Scenario: Persian digits in text
- **WHEN** the user sends "۵۰۰ هزار تومن" using Persian digits
- **THEN** the system extracts the numeric amount correctly without requiring ASCII digits
