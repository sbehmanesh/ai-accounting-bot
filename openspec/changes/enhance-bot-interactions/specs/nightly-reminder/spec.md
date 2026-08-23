## Purpose

Automatically reminds users who have not interacted with the bot during the day to log their transactions, sent nightly at 10 PM Asia/Tehran time, so they don't forget to record their financial activity.

## ADDED Requirements

### Requirement: Nightly reminder at 10 PM Tehran time
The system SHALL run a scheduled job every night at 22:00 Asia/Tehran time that identifies users who have not sent any message to the bot that calendar day (in Tehran timezone) and sends them a Persian reminder message prompting them to share their transactions.

#### Scenario: User with no activity today receives reminder
- **WHEN** the scheduled job runs at 10 PM Tehran time
- **THEN** every user whose `last_interaction_at` is before the start of the current Tehran calendar day receives a Persian reminder message asking them to send their expenses, incomes, or debts

#### Scenario: User who interacted today does not receive reminder
- **WHEN** the scheduled job runs at 10 PM Tehran time
- **THEN** users whose `last_interaction_at` is within the current Tehran calendar day do NOT receive a reminder

#### Scenario: Reminder message is friendly and actionable
- **WHEN** a user receives the nightly reminder
- **THEN** the message is in Persian, friendly in tone, and explicitly asks the user to share their transactions (text, voice, or image)

### Requirement: Last interaction timestamp tracking
The system SHALL record the timestamp of each user's most recent interaction with the bot. This timestamp SHALL be updated on every incoming message the user sends (text, voice, image, or callback).

#### Scenario: Timestamp updated on text message
- **WHEN** a user sends a text message
- **THEN** the system updates the user's `last_interaction_at` to the current time

#### Scenario: Timestamp updated on voice message
- **WHEN** a user sends a voice message
- **THEN** the system updates the user's `last_interaction_at` to the current time

#### Scenario: Timestamp updated on callback
- **WHEN** a user taps an inline keyboard button (confirm, edit, cancel, etc.)
- **THEN** the system updates the user's `last_interaction_at` to the current time

### Requirement: Reminder is idempotent and non-duplicating
The system SHALL ensure each user receives at most one reminder per night. If the scheduled job runs multiple times (e.g., due to overlapping cron triggers or retries), duplicate reminders SHALL NOT be sent to the same user on the same calendar day.

#### Scenario: Scheduler runs twice within the same night
- **WHEN** the scheduled job executes more than once between 10 PM and midnight Tehran time
- **THEN** a user who already received a reminder that night does NOT receive a second one

### Requirement: Reminder respects user platform
The system SHALL send the reminder to each user through the messaging platform (Telegram or Bale) associated with their account, using the same platform abstraction as regular bot messages.

#### Scenario: Telegram user receives reminder on Telegram
- **WHEN** a user who interacts via Telegram qualifies for a reminder
- **THEN** the reminder is sent to their Telegram chat

#### Scenario: Bale user receives reminder on Bale
- **WHEN** a user who interacts via Bale qualifies for a reminder
- **THEN** the reminder is sent to their Bale chat
