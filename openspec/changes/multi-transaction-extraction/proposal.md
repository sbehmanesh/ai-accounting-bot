## Why

Scenario 6.1 («امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم») and
6.2 («۲۰ تومن تاکسی، ۵۰ تومن ناهار و ۱۰ تومن شارژ») each carry **three**
distinct transactions. The transaction-extraction schema is single-intent: it
models exactly one amount/type/category per response. With no multi-transaction
support, the model has only bad options — collapse three to one (silently
dropping two), or hallucinate a combined total. The live scenario tests
(`tests/Feature/Ai/LiveScenarioIntentTest`, real LLM, no mock) confirm the
collapse:

- `test_multi_transaction_message_is_flagged_ambiguous` → the model collapsed
  three meals into a single confirmed intent (not flagged ambiguous).
  *“Failed asserting that false is true.”*
- `test_multi_transaction_with_categories_is_flagged_ambiguous` → same: three
  cross-category transactions collapsed to one. *“Failed asserting that false is
  true.”*

These two tests currently assert only the *interim honest expectation* — that the
bot at least flag ambiguity rather than silently collapse — because the schema
cannot yet represent multiple intents. The real scenario expectation (6.1/6.2)
is that **all three** transactions are extracted. This change adds
multi-transaction extraction so the model returns a list of intents, and the
tests move from “flag ambiguous” to “assert all three amounts present”.

## What Changes

- Extend the transaction-extraction JSON schema so the model can emit a list of
  transactions: the top-level object carries a `transactions` array whose
  elements are the existing transaction-intent shape (amount/type/category/date/…)
- Update the prompt to instruct the model to split connector-joined messages
  («،»/«و» between independent amount+object pairs) into one element per
  transaction, and to keep `requires_confirmation`/`missing_information` per
  element
- Extend `IntentValidator` to validate each element of `transactions` (reusing
  the existing per-field validation) and return a collection of validated
  `TransactionIntent`s
- Introduce a typed collection/wrapper (e.g. `TransactionIntentCollection`) and
  surface it on `AIResponse` so `HandleIncomingMessage` can persist/confirm each
  independently
- The single-transaction path stays supported: when the array has one element,
  behaviour is unchanged; legacy single-intent consumers see one item

## Capabilities

### Modified Capabilities
- `ai-intent-extraction`: the structured transaction output now models a *list*
  of intents, not one; the “Structured transaction intent output” and
  “Ambiguity and missing information” requirements gain multi-transaction
  scenarios
- `ai-transaction-recording` (the confirmation/persistence flow) is modified to
  accept and persist a batch of intents from one message

## Impact

- `app/AI/Prompts/TransactionAnalysisPrompt.php` — `jsonSchema()` /
  `geminiJsonSchema()` gain a `transactions` array; `systemPrompt()` gains the
  split rule + worked example
- `app/Domain/AI/IntentValidator.php` — validates each `transactions` element
  and returns a collection
- `app/DTOs/TransactionIntent.php` + new `TransactionIntentCollection` — typed
  wrapper carrying 1..n intents
- `app/DTOs/AIResponse.php` — `intent` becomes (or is accompanied by) a
  collection of transaction intents
- `app/Actions/HandleIncomingMessage.php` — confirm/persist each intent in the
  batch (lines ~394, ~436, ~540)
- `tests/Feature/Ai/LiveScenarioIntentTest.php` — the two multi-transaction
  tests move from asserting `isAmbiguous()` to asserting all three resolved
  amounts (20,000 / 50,000 / 30,000 for 6.1; 20,000 / 50,000 / 10,000 for 6.2)
  and the relevant categories

## Why (batch confirmation UX)

When `routeCollection` sends N confirmations sequentially, each call to
`createConfirmation` supersedes the previous active pending interaction.
Only the last confirmation's token is valid — clicking confirm/cancel/edit on
any earlier one returns "expired". The user who sent a single multi-transaction
message (or several rapid-fire single-transaction messages that the LLM
processes together) must be able to act on each confirmation independently.

Additionally, when multiple confirmations are pending and the user taps "edit"
on one, the system must prevent starting a second edit while one is in
progress. The user must either finish the current edit or explicitly abandon it
before editing a different transaction.

## What Changes (batch confirmation UX)

- `PendingInteractionManager` gains a `createBatch` method that creates N
  confirmation rows without superseding siblings, and a selective `supersedeOne`
  for cancelling a single row in a batch
- `routeCollection` uses the batch creation path so all N confirmations stay
  active simultaneously
- `handleCallback` / `onEdit` / `onEditField` detect an active edit on a
  *different* transaction and present the conflict-resolution inline keyboard
  («شما داشتی تراکنش دیگه ای رو ویرایش می کردی ، می خوای چی کار کنی ؟»)
  with two buttons: continue the old edit, or abandon it and start editing the
  new one
- `onConfirm` / `onCancel` / confirm-edit-resolution do NOT supersede sibling
  batch rows — they only resolve the target row

## Why (batch confirmation expiry fix)

When multiple transactions are extracted from a single message, all N
confirmation rows are created via `createBatch` (no supersede). But when the
user taps "edit" on one transaction, `onEditField` calls `createEdit` which
internally calls the old `create()` → `supersedeActive()`, instantly marking
every sibling batch row as Superseded. The same happens when an edit is
completed: `handleEditAnswer` → `presentConfirmation` → `createConfirmation`
→ `create()` → `supersedeActive()` wipes all remaining batch rows. The user
then taps confirm/cancel on another transaction and gets "expired" because
its token row was superseded — even though the user never interacted with it.

The fix ensures that confirm/cancel buttons on batch rows never expire due to
actions on a sibling row. An edit operation on one transaction must not affect
the other pending confirmations. Additionally, when a confirmation or cancel
action is processed, the bot should edit the original message to show a status
icon + short text (✅ confirmed / ❌ cancelled) instead of leaving the old
keyboard visible.

## What Changes (batch confirmation expiry fix)

- `PendingInteractionManager::createEdit()` and `createConfirmation()` used
  during batch-confirmation edits must NOT call `supersedeActive` — they only
  supersede the specific edit row (if any) and leave sibling batch rows alone
- `onConfirm` / `onCancel` edit the original message to replace the inline
  keyboard with a status icon + short text showing the result
- Add `editMessageText` and `editMessageReplyMarkup` support to the platform
  layer (Bale Bot API supports `editMessageText` and `editMessageReplyMarkup`
  with the same shape as Telegram's)

## Impact (batch confirmation UX)

- `app/Services/Conversation/PendingInteractionManager.php` — new `createBatch`
  and `supersedeOne`; `create` is kept for the single-element path
- `app/Actions/HandleIncomingMessage.php` — `routeCollection` uses batch
  creation; `handleCallback` / `onEdit` / `onEditField` add conflict detection
- `tests/Feature/Ai/LiveScenarioIntentTest.php` — new scenarios for batch
  confirm + edit conflict
- `tests/scenarios/bot-conversation-scenarios.txt` — new Section 6.10–6.12
- `app/Domain/Messaging/Contracts/MessagingPlatform.php` — new `editMessageText` / `editMessageReplyMarkup` methods
