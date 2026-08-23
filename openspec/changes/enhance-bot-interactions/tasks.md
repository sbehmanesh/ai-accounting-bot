## 1. Database: last_interaction_at tracking

- [ ] 1.1 Create migration to add `last_interaction_at` (nullable timestamp) to `users` table
- [ ] 1.2 Run the migration

## 2. Track last interaction on every incoming message

- [ ] 2.1 Add `$user->update(['last_interaction_at' => now()])` at the top of `HandleIncomingMessage::__invoke()` before the routing logic, so every message path (text, voice, callback, command) updates the timestamp

## 3. Enhance /start command

- [ ] 3.1 Update `messages.start.welcome` in `lang/fa/messages.php` to include a clear call-to-action asking the user to send a text, voice, or image of their expenses, incomes, or debts
- [ ] 3.2 Verify the `/start` response still includes the primary reply keyboard (no code change needed, just confirm the existing `onStart()` method already sends the keyboard)

## 4. Nightly reminder command

- [ ] 4.1 Create `app/Console/Commands/SendNightlyReminder.php` artisan command that queries users with `last_interaction_at` before the start of the current Tehran day, resolves their primary messaging platform, and sends a Persian reminder
- [ ] 4.2 Add cache-based deduplication in the command using key `nightly_reminder:{user_id}:{date}` with 24h TTL to prevent duplicate sends
- [ ] 4.3 Handle platform exceptions per-user so one blocked/unreachable user doesn't fail the entire batch
- [ ] 4.4 Add Persian reminder message string(s) to `lang/fa/messages.php`
- [ ] 4.5 Register the command in `routes/console.php`: `Schedule::command('reminder:nightly')->dailyAt('22:00')->timezone('Asia/Tehran')`

## 5. Strengthen edit context for field preservation

- [ ] 5.1 Modify `editContext()` in `HandleIncomingMessage.php` to explicitly list every field of the reference transaction with its current value (amount, date, counterparty, type, description, category) instead of relying on the summary alone
- [ ] 5.2 Update the Persian prompt text to instruct the AI to copy all non-target fields verbatim from the explicit list, using field labels the AI already understands (مبلغ, تاریخ تراکنش, طرف حساب, نوع تراکنش, توضیحات, دسته‌بندی)
- [ ] 5.3 Verify `mergeField()` still correctly patches only the target field onto the reference (no code change expected — confirm the existing logic is sufficient)

## 6. Validation

- [ ] 6.1 Run `php artisan schedule:list` to confirm the nightly reminder is registered
- [ ] 6.2 Manually test `/start` to verify the enhanced greeting appears with the call-to-action
- [ ] 6.3 Test the edit flow: create a transaction with a category, edit the amount, and verify the re-presented confirmation retains the original category, date, and other fields
- [ ] 6.4 Test the nightly reminder: manually run `php artisan reminder:nightly` and verify it sends reminders to users with no activity today and skips active users
