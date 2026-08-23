## Context

See proposal.md for motivation. The existing codebase already has:

- A `HandleIncomingMessage` action that routes `/start` to `onStart()` which currently sends a welcome message via `__('messages.start.welcome')` plus a reply keyboard.
- A Laravel scheduler in `routes/console.php` with existing scheduled jobs (media cleanup, queue pruning).
- An edit flow (`handleEditAnswer`) that builds an AI prompt context via `editContext()` and merges the result via `mergeField()`. The current `editContext()` provides a Persian summary of the reference transaction and instructs the model to copy other fields, but the summary format may omit certain fields or the model may drift.
- No `last_interaction_at` column on users — no mechanism to track when a user last spoke to the bot.

## Goals / Non-Goals

**Goals:**
- Make `/start` proactive: greet and immediately ask user to send a transaction.
- Add a nightly scheduled job that reminds inactive users.
- Strengthen the edit AI prompt so non-target fields (especially category) are explicitly preserved.

**Non-Goals:**
- Changing the `/start` behavior for other commands (help, balance, etc.) — they remain as-is.
- Adding user-configurable reminder times or opt-out — the reminder is fixed at 10 PM for all users.
- Changing the merge logic itself (`mergeField()`) — the fix is in the AI prompt context, not the merge algorithm.

## Decisions

### 1. /start message: enhance the existing `onStart()` method

**Decision**: Update the `messages.start.welcome` translation string in `lang/fa/messages.php` to include a clear call-to-action asking the user to send a text, voice, or image of their transactions. No code changes needed in `HandleIncomingMessage::onStart()`.

**Alternatives considered**:
- Adding a separate method or action — unnecessary; the existing `onStart()` already does exactly what's needed, just with a less proactive message.
- Sending two messages (greeting + call-to-action) — adds complexity and an extra API call for no benefit; a single message is cleaner.

### 2. Nightly reminder: new artisan command + scheduler entry

**Decision**: Create a new `app/Console/Commands/SendNightlyReminder.php` artisan command that:
1. Queries users whose `last_interaction_at` is before the start of the current Tehran calendar day.
2. For each user, resolves their primary messaging account (Telegram or Bale) and sends a Persian reminder.
3. Uses a dedicated `nightly_reminders` cache key (per user, per date) to prevent duplicate sends within the same night.

Register it in `routes/console.php` as `Schedule::command('reminder:nightly')->dailyAt('22:00')->timezone('Asia/Tehran')`.

**Why a command over a queued job directly**: An artisan command is the Laravel convention for scheduled tasks, it's testable via `artisan reminder:nightly`, and it follows the existing pattern in the project (e.g., `AiUsage`, `CleanupTempMedia`).

**Why cache-based deduplication over a DB column**: A `last_reminded_at` column would work but requires a migration and adds a column that is only relevant to one feature. A cache key `nightly_reminder:{user_id}:{date}` with a 24-hour TTL is simpler, self-cleaning, and avoids a migration.

### 3. Last interaction tracking: update timestamp on every incoming message

**Decision**: Add a `last_interaction_at` timestamp column to the `users` table via migration. Update it in `HandleIncomingMessage::__invoke()` at the very beginning, before any routing logic, so every message (text, voice, callback, command) updates it.

**Why a DB column over cache**: The reminder job needs to query "users with no interaction today" which requires a database query. A cache-only approach would require maintaining a set of "active users" in Redis, which is more complex and less durable.

**Why at the start of `__invoke()`**: Every message path goes through this method, so a single `$user->touch('last_interaction_at')` (or `$user->update([...])`) at the top covers all cases without needing to sprinkle updates across callbacks, commands, and the message processing path.

### 4. Edit field preservation: strengthen the AI prompt context

**Decision**: Modify `editContext()` in `HandleIncomingMessage.php` to explicitly list every field of the reference transaction with its current value, rather than relying on the summary alone. The prompt will say "these are the current values — copy them all verbatim except for [target field]". No changes to `mergeField()` — the merge logic already correctly patches only the target field onto the reference.

**Why prompt-only fix**: The root cause is the AI model sometimes drifting on non-target fields when the context only provides a summary. The `mergeField()` method already correctly takes the reference intent and patches only the target field — the issue is that the AI-extracted intent arrives with wrong values for other fields, and while `mergeField` discards them, the re-validation (`fromValidatedArray`) can fail if the category is null/missing entirely. By explicitly listing all fields in the prompt, the model has a clear reference to copy from.

**Alternatives considered**:
- Skip AI entirely for edits and just take the user's raw text as the new value — this loses the AI's ability to parse natural language (e.g., "make it double" for amount, or "غذاخوری" for category).
- Change the merge to use the reference intent directly and only extract the target field from the AI response — this is already what `mergeField()` does, but the issue is upstream: the AI response may not include the category at all, causing `fromValidatedArray` to fail. The prompt fix addresses the root cause.

## Risks / Trade-offs

- **[Risk] Reminder job sends to users who have blocked the bot** → The platform API will return an error; the command should catch platform exceptions per-user and log + skip, so one blocked user doesn't fail the entire batch.
- **[Risk] Reminder job performance with many users** → The initial implementation queries all inactive users and sends sequentially. For a small user base this is fine. If the user base grows, the command can be refactored to chunk and dispatch queued jobs per user.
- **[Risk] Edit prompt too long** → Adding explicit field-by-field values increases token usage slightly. The trade-off is acceptable because edit interactions are infrequent and short, and correctness is more important than a few extra tokens.
- **[Risk] `last_interaction_at` migration on existing users** → Existing users will have `NULL` for this column, which means they will receive a reminder on the first night after deployment. This is acceptable — it's a one-time occurrence and the reminder is friendly.

## Migration Plan

1. Deploy the migration to add `last_interaction_at` to `users` — no data migration needed, existing rows get NULL.
2. Deploy code changes (translation strings, edit context, reminder command, scheduler entry).
3. After deploy, run `php artisan schedule:list` to verify the new scheduled job is registered.
4. Monitor logs for the first nightly reminder run to confirm it works correctly.
5. Rollback: revert the commit and run `php artisan migrate:rollback` for the migration. The cache-based deduplication keys expire naturally.
