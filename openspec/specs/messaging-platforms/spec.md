## Purpose

Provides a single abstraction over Telegram and Bale so the domain layer receives and sends messages without knowing which platform they came from, and gives operators the artisan tooling to provision and verify those bot connections.

## ADDED Requirements

### Requirement: Common messaging abstraction
The system SHALL expose one platform-neutral interface for receiving inbound messages and sending outbound messages. Telegram-specific and Bale-specific logic SHALL remain inside their respective platform implementations and SHALL NOT appear in domain classes. All inbound messages SHALL be normalized to a common internal message representation carrying at least `platform`, `external_user_id`, `chat_id`, `message_id`, `text`, `media`, and `reply_to_message`.

#### Scenario: Domain is platform-agnostic
- **WHEN** an inbound update arrives from either Telegram or Bale
- **THEN** the domain layer processes the same normalized internal message object without any platform branch

### Requirement: Webhook ingress with signature verification
The system SHALL accept inbound updates at `POST /webhooks/telegram` and `POST /webhooks/bale`. Where the platform supports it (e.g. Telegram secret-token / X-Telegram-Bot-Api-Secret-Token), the webhook SHALL verify a shared secret before processing; otherwise it SHALL reject the request. Invalid or unsigned requests SHALL be rejected and logged.

#### Scenario: Valid signed Telegram webhook
- **WHEN** Telegram sends an update with the correct secret token header
- **THEN** the system accepts and processes the update

#### Scenario: Unsigned or wrong-secret webhook
- **WHEN** a webhook request arrives without or with a mismatched secret token
- **THEN** the system rejects it with an HTTP error and logs the rejection without processing

### Requirement: Idempotent update processing
The system SHALL process each inbound update at most once by its platform update identifier. A repeated delivery of the same update SHALL NOT create a duplicate transaction, duplicate media, or duplicate AI request.

#### Scenario: Duplicate delivery
- **WHEN** the same update identifier is delivered again
- **THEN** the system detects the already-processed update and skips reprocessing without side effects

### Requirement: Inbound media and text parsing
The system SHALL parse inbound text, voice/audio, and photo messages from both platforms, and SHALL normalize voice and photo into the common media abstraction.

#### Scenario: Voice message
- **WHEN** a voice message update arrives
- **THEN** the system parses it into a normalized internal message with a media entry of type audio and the platform file identifier

#### Scenario: Photo with caption
- **WHEN** a photo update with a Persian caption arrives
- **THEN** the system parses it into a normalized internal message carrying both the image media entry and the caption text

### Requirement: Reply keyboard
The system SHALL send reply keyboards (persistent menu buttons) to users on both platforms to expose primary commands, and SHALL present them in Persian.

#### Scenario: User opens the bot
- **WHEN** a user starts or returns to the bot
- **THEN** the system presents a Persian reply keyboard with the primary commands as buttons

### Requirement: Inline keyboard for confirmation
When the system sends a message asking the user to confirm an expense, income, or debt, the message SHALL carry inline keyboard buttons offering at least confirm, edit, and cancel actions. The chosen action SHALL be delivered back to the system through a callback/inline query carrying enough context to resolve the pending item.

#### Scenario: Confirm an expense
- **WHEN** the user taps the inline "تأیید" (confirm) button on a proposed expense
- **THEN** the system resolves the pending transaction from the callback payload and confirms it

#### Scenario: Cancel a proposed transaction
- **WHEN** the user taps the inline "لغو" (cancel) button
- **THEN** the system discards the pending transaction without persisting it and acknowledges in Persian

### Requirement: Menu and reply commands
The system SHALL support bot menu commands and reply (slash/text) commands on both platforms for at least start/help and balance summary, and SHALL respond to them in Persian.

#### Scenario: /start command
- **WHEN** a user sends the `/start` command on either platform
- **THEN** the system greets the user in Persian and shows the primary reply keyboard

### Requirement: Quick webhook acknowledgement
The system SHALL acknowledge each webhook request quickly and SHALL dispatch latency-sensitive work (AI analysis, media processing) to a queue rather than blocking the webhook response. The user SHALL receive a short Persian processing-state message (e.g. "در حال بررسی پیام شما…") while work is pending.

#### Scenario: Heavy AI request offloaded
- **WHEN** a message requires AI analysis
- **THEN** the webhook responds promptly and the AI analysis runs on a queue, with a Persian processing message sent to the user meanwhile

### Requirement: Friendly error responses
On platform API errors, media download failures, or queue failures, the system SHALL NOT expose internal errors to the user and SHALL send a concise, friendly Persian message.

#### Scenario: Outbound send failure
- **WHEN** sending a response to a platform fails
- **THEN** the system logs the failure with context and does not surface internal details to the user

### Requirement: Artisan webhook provisioning commands
The system SHALL provide artisan commands to set and to remove the webhook for each platform (Telegram and Bale), using the configured bot token and webhook URL/secret, and SHALL report the resulting webhook info.

#### Scenario: Set Telegram webhook
- **WHEN** an operator runs the Telegram webhook-set command
- **THEN** the system registers the webhook with Telegram and prints the confirmed webhook URL

#### Scenario: Remove Bale webhook
- **WHEN** an operator runs the Bale webhook-remove command
- **THEN** the system deletes the Bale webhook and confirms removal

### Requirement: Artisan connection-test commands
The system SHALL provide artisan commands to test the bot connection for each platform (Telegram `getMe`, Bale equivalent), reporting the bot identity and any connection errors without side effects.

#### Scenario: Valid Telegram bot token
- **WHEN** an operator runs the Telegram connection-test command with a valid token
- **THEN** the system calls the platform and prints the bot's username/id

#### Scenario: Invalid Bale bot token
- **WHEN** an operator runs the Bale connection-test command with an invalid token
- **THEN** the system reports the connection failure with the platform error and exits non-zero
