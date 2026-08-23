## Purpose

Provides a clear, proactive onboarding experience when a user first interacts with the bot via the `/start` command, guiding them to immediately send a transaction in text, voice, or image form.

## ADDED Requirements

### Requirement: /start command with call-to-action
When a user sends the `/start` command, the system SHALL greet the user in Persian and SHALL explicitly ask them to send a text, voice, or image of their expenses, incomes, or debts. The greeting SHALL make the next action obvious by including a direct call-to-action rather than a passive welcome message.

#### Scenario: First-time user sends /start
- **WHEN** a new user sends `/start` on Telegram or Bale
- **THEN** the system replies with a Persian greeting, explains that the bot can receive expenses, incomes, and debts as text, voice, or image, and asks the user to send one now

#### Scenario: Returning user sends /start
- **WHEN** an existing user sends `/start` again
- **THEN** the system replies with the same welcoming call-to-action message as a first-time user

#### Scenario: /start also shows reply keyboard
- **WHEN** the system responds to `/start`
- **THEN** the response SHALL include the primary Persian reply keyboard with the main menu commands

### Requirement: /start supports multiple input modes
The `/start` greeting SHALL inform the user that they can send transactions in any of three formats: text message, voice message, or image (receipt photo). The system SHALL use Persian terms that are natural and clear for each format.

#### Scenario: Greeting mentions all input modes
- **WHEN** the bot sends the `/start` greeting
- **THEN** the message explicitly mentions that the user can send متن (text), صدا (voice), or عکس (image) of their financial transactions
