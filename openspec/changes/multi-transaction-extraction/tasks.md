## 1. Schema

- [x] 1.1 In `TransactionAnalysisPrompt::jsonSchema()`, move the transaction-intent fields inside a `transactions` array (`type: array`, `items: <the current per-transaction object>`). Keep `additionalProperties` consistent. Keep `required` covering the per-element fields.
- [x] 1.2 Do the same in `geminiJsonSchema()`: a `transactions` array whose `items` is the single-type, `additionalProperties:false` per-element object (Gemini rejects vague object types — the element shape must declare full `properties`).
- [x] 1.3 Ensure the per-element object still carries `transaction_type` enum, `amount` (nullable for OpenAI / `integer` for Gemini), `currency`, `counterparty`, `transaction_date`, `due_date`, `description`, `category`, `confidence`, `requires_confirmation`, `missing_information`, `evidence`.

## 2. Prompt

- [x] 2.1 Add a split rule to `systemPrompt()`: one `transactions` element per distinct amount+object pair; «،» and «و» between two amount+object pairs split; «با» attaching a modifier to a single object does NOT split.
- [x] 2.2 Add a worked-example block: «۲۰ تومن ناهار و ۱۰ تومن نوشابه» → 2 elements (20,000 / 10,000); «۲۰ تومن ناهار با نوشابه» → 1 element (20,000); «امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم» → 3 elements (20,000 / 50,000 / 30,000).
- [x] 2.3 Instruct per-element `requires_confirmation`/`missing_information`: a clear element is recorded normally even if a sibling element in the same message is ambiguous.
- [x] 2.4 Confirm `geminiSystemPrompt()` receives the rule automatically (it delegates to `systemPrompt()`).

## 3. Validator + DTO

- [x] 3.1 Refactor `IntentValidator::validate()` to map over `transactions`, validating each element via the existing per-field helpers (`transactionType`, `amount`, `counterparty`, `date`, `category`, `confidence`, `bool`, `stringList`, `evidence`) and returning a `TransactionIntentCollection`.
- [x] 3.2 Introduce `app/DTOs/TransactionIntentCollection.php` wrapping `TransactionIntent[]` with `count()`, `first()`, `all()`; guarantee at least one element (throw `IntentExtractionException(KIND_SCHEMA)` on an empty array).
- [x] 3.3 Update `TransactionIntent::toArray()`/`fromValidatedArray()` semantics for the per-element shape; add a `TransactionIntentCollection::toArray()` for `pending_interactions.partial_intent` storage of the whole batch.

## 4. AIResponse + consumer

- [x] 4.1 Update `AIResponse` to carry the collection for the transaction path (typed union with `DispatchResult`/`ReportRequest`).
- [x] 4.2 Migrate `HandleIncomingMessage` (lines ~394, ~436, ~540) to read the collection and confirm/persist each `TransactionIntent` element in a loop.
- [x] 4.3 Keep the single-element path behaviourally identical (one-element array ⇒ one confirm/persist), so existing single-transaction feature tests and the EndToEndSmokeTest mocks still pass.

## 5. Tests

- [x] 5.1 Upgrade `test_multi_transaction_message_is_flagged_ambiguous` to `test_multi_transaction_message_extracts_three`: assert the collection has 3 elements with resolved amounts 20,000 / 50,000 / 30,000 and the food category on each (Scenario 6.1).
- [x] 5.2 Upgrade `test_multi_transaction_with_categories_is_flagged_ambiguous` to `test_multi_transaction_mixed_categories_extracts_three`: assert 3 elements 20,000 / 50,000 / 10,000 with transportation / food / utilities (Scenario 6.2).
- [x] 5.3 Add a no-split assertion for «با» (Scenario 6.7): one element only.
- [x] 5.4 Confirm the single-transaction live tests (`test_ten_toman_*`, `test_explicit_five_hundred_thousand`, etc.) still pass against the real endpoint — the one-element array path must not regress.

## 6. Verification (live, real LLM)

- [x] 6.1 Re-run `php artisan test --filter=LiveScenarioIntentTest` and confirm the upgraded multi-transaction tests pass against the real endpoint and no single-transaction test regresses.

## 7. Batch confirmation UX (multiple active rows)

- [x] 7.1 Add `createBatch` method to `PendingInteractionManager` that inserts N confirmation rows in a single DB transaction without calling `supersedeActive`. Each row gets its own token.
- [x] 7.2 Add `supersedeOne(string $token)` to `PendingInteractionManager` that marks a single row `Superseded` by token (used by edit-conflict resolution).
- [x] 7.3 Update `routeCollection` in `HandleIncomingMessage` to call `createBatch` instead of looping `presentConfirmation` (which calls `create` → `supersedeActive`). For the single-element case, `createBatch([$intent])` is equivalent to `create`.
- [x] 7.4 Add `findActiveEdit(User $user): ?PendingInteraction` to `PendingInteractionManager` that returns the currently active edit row (type=Edit, status=Active), if any.
- [x] 7.5 Add conflict detection in `onEdit`: when the user taps "edit" on confirmation X, check if an active edit exists for a *different* token. If so, present the conflict-resolution keyboard. If the same token, ack the callback (already editing). If no conflict, proceed normally.
- [x] 7.6 Add conflict resolution handler: when the user taps "continue old edit", ack the callback. When they tap "abandon old, start new", supersede the old edit and start the new one.
- [x] 7.7 Ensure `onConfirm` and `onCancel` resolve only the target row — they must NOT call `supersedeActive` or affect sibling batch rows.
- [x] 7.8 Add Persian translation keys for the conflict resolution message and buttons: `messages.edit.conflict_body`, `messages.edit.conflict_continue`, `messages.edit.conflict_abandon`.

## 8. Tests (batch confirmation UX)

- [x] 8.1 Add `test_batch_confirmations_all_stay_active`: seed 2 pending confirmation rows via `createBatch`, confirm the first, assert the second is still active.
- [x] 8.2 Add `test_edit_conflict_detected`: seed 2 confirmations, start edit on A, tap edit on B, assert conflict keyboard is shown.
- [x] 8.3 Add `test_edit_conflict_abandon_resolves`: seed 2 confirmations, start edit on A, tap edit on B, choose "abandon", assert A's edit is superseded and B's edit starts.
- [x] 8.4 Add `test_edit_conflict_continue_keeps_old`: seed 2 confirmations, start edit on A, tap edit on B, choose "continue", assert A's edit stays active.

## 9. Scenarios

- [x] 9.1 Update `tests/scenarios/bot-conversation-scenarios.txt` with Section 6.10–6.12: batch confirm, edit conflict, edit conflict resolution.

## 10. Verification

- [x] 10.1 Run `php artisan test --filter=IntentExtractionTest` and confirm all 13 tests pass.
- [x] 10.2 Run `php artisan test --filter=EndToEndSmokeTest` and confirm all 2 tests pass.
- [x] 10.3 Run `php artisan test --filter=LiveScenarioIntentTest` (real LLM) and confirm the multi-transaction tests pass and no single-transaction test regresses.
- [x] 10.4 If any test fails, fix the code and re-run until all pass.

## 11. Fix batch confirmation expiry during edit

- [x] 11.1 Add `supersedeActiveEdits(User $user)` to `PendingInteractionManager` that only supersedes rows of type Edit (not Confirmation), preserving batch rows.
- [x] 11.2 Add `createEditForBatch(User $user, TransactionIntent $intent, string $question, string $field)` that uses `supersedeActiveEdits` instead of `supersedeActive`.
- [x] 11.3 Add `createConfirmationForBatch(User $user, TransactionIntent $intent)` that uses `supersedeActiveEdits` instead of `supersedeActive`.
- [x] 11.4 Update `presentConfirmation` in `HandleIncomingMessage` to accept a `bool $isBatchEdit = false` flag and use `createConfirmationForBatch` when true.
- [x] 11.5 Update `handleEditAnswer` to pass `$isBatchEdit = true` to `presentConfirmation` so the new confirmation row doesn't wipe siblings.
- [x] 11.6 Update `onEditField` to use `createEditForBatch` so starting an edit doesn't wipe sibling batch rows.

## 12. Edit confirmation messages on confirm/cancel

- [x] 12.1 Add `message_id` column to `pending_interactions` table to store the original message ID for later editing.
- [x] 12.2 Store `message_id` on `PendingInteraction` rows when creating confirmations (in `createBatch`, `createConfirmation`, `createConfirmationForBatch`).
- [x] 12.3 Add `editMessageText(string $chatId, int $messageId, string $text)` to `MessagingPlatform` contract.
- [x] 12.4 Implement `editMessageText` in `HttpBotPlatform` (calls `editMessageText` API).
- [x] 12.5 Update `onConfirm` to edit the original message: append status icon + text, remove keyboard.
- [x] 12.6 Update `onCancel` to edit the original message: append status icon + text, remove keyboard.
- [x] 12.7 Add Persian translation keys: `messages.confirmation.confirmed_status` → "✅ تأیید شد", `messages.confirmation.cancelled_status` → "❌ لغو شد".

## 13. Tests

- [x] 13.1 Add `test_batch_edit_does_not_expire_siblings`: seed 3 batch confirmations, start edit on A, assert B and C are still active.
- [x] 13.2 Add `test_edit_answer_does_not_expire_siblings`: seed 3 batch confirmations, complete edit on A, assert B and C are still active.
- [x] 13.3 Add `test_confirm_edits_original_message`: confirm a transaction, assert the platform received an `editMessageText` call with status text.
- [ ] 13.4 Run `php artisan test --filter=IntentExtractionTest` and confirm all tests pass.
- [ ] 13.5 Run `php artisan test --filter=EndToEndSmokeTest` and confirm all tests pass.
