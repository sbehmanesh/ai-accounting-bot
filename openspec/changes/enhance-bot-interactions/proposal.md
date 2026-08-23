## Why

The bot currently lacks a proactive onboarding experience when users first interact via `/start`, doesn't remind users to log their daily transactions, and the edit flow loses critical fields (like category) when the AI re-extracts after an edit. These gaps reduce user engagement and cause data loss during transaction editing.

## What Changes

- **/start command enhancement**: When a user sends `/start`, the bot greets them and proactively asks them to send a text, voice, or image of their expenses, incomes, or debts — making the next action obvious.
- **Nightly reminder**: A scheduled job runs every night at 10 PM (Asia/Tehran) and sends a reminder to users who haven't interacted with the bot that day, prompting them to share their transactions.
- **Edit field preservation**: When a user edits a single field (e.g., price), the edit-answer flow now preserves all other fields from the reference transaction — including category and date — by explicitly instructing the AI to copy them verbatim rather than re-extracting from scratch.

## Capabilities

### New Capabilities
- `bot-onboarding`: The `/start` command proactively guides the user to send their first transaction, with a clear call-to-action for text, voice, or image input.
- `nightly-reminder`: A scheduled nightly job that identifies users with no activity that day and sends them a Persian reminder to log their transactions.

### Modified Capabilities
- `transaction-confirmation`: The edit-answer flow now preserves all non-edited fields (especially category and date) from the reference transaction by strengthening the AI prompt context to explicitly list every field that must be copied verbatim.

## Impact

- **Affected code**: `app/Actions/HandleIncomingMessage.php` (edit context, merge logic), `routes/console.php` (new schedule entry), `app/Console/Commands/` (new reminder command), `lang/fa/messages.php` (new strings), `app/Models/User.php` or new migration (last-interaction tracking)
- **Affected specs**: `transaction-confirmation` (edit flow), `messaging-platforms` (/start command description)
- **New dependency**: Laravel scheduler (already configured) — no new packages
- **Database**: New column `last_interaction_at` on `users` table to track daily activity
