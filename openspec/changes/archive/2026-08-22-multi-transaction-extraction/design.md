## Context

The transaction-extraction stage models **one** intent per response: the JSON
schema’s top-level object is a single `transaction_intent` (amount/type/category/
…), `IntentValidator` returns one `TransactionIntent`, and `AIResponse->intent`
holds that single object. The Persian scenarios (Section 6) routinely pack
multiple transactions into one message («امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و
۳۰ تومن شام دادم» → three meals). With no list, the model collapses three to
one or sums them; the live tests show the collapse (both multi-transaction
tests fail with “Failed asserting that false is true” — the model did not even
flag ambiguity, it silently recorded a single intent).

The interim live tests assert only `isAmbiguous()` because the schema *cannot*
represent multiple intents yet. The real scenario expectation (6.1/6.2) is that
all three transactions are extracted. This change adds multi-transaction
extraction end-to-end: schema → prompt → validator → DTO → confirmation flow.

## Goals / Non-Goals

**Goals:**
- Let the model emit a `transactions` array (1..n) of transaction-intent objects
- Validate each element independently through the existing per-field rules
- Surface a typed collection to `HandleIncomingMessage` so each intent can be
  confirmed/persisted independently
- Keep the single-transaction path unchanged (one-element array ≡ today’s single
  intent)

**Non-Goals:**
- Cross-element logic (linking the income to a later expense in 6.4, or batching
  a confirmation UX for the whole message) — each element is independently
  confirmed/persisted; a batch-confirmation UX is a separate concern
- Performance/scaling for “dozens of transactions in one session” (6.9) — the
  array supports it structurally, but no special batching/queueing is added
- Changing the transaction-categorization closed vocabulary — each element still
  resolves a category from the seeded list via the existing validator path
- Foreign-currency / magnitude / tense rules — those are owned by the sibling
  changes `toman-magnitude-disambiguation` and `future-intent-rejection`; this
  change is orthogonal (each element still benefits from those rules)

## Decisions

### 1. `transactions` array at the top level, not a nested `items` on each intent

**Decision:** The schema’s top-level object gains a `transactions` array; each
element is the *existing* transaction-intent object shape (the current top-level
fields move inside each array element). The validator maps over the array and
validates each element through the existing per-field rules, returning a typed
collection.

**Why:** Putting the array at the top level keeps one model output = one user
message = one extraction call, and makes the list the primary structure. Each
element reusing the existing shape means the existing `amount`/`category`/
`counterparty`/`date` validation logic is reused verbatim per element — no
parallel validation code path.

**Alternative considered:** Keep a single top-level intent and add a separate
`additional_transactions` array for the extras. Rejected — it bakes the
“primary vs. extra” distinction into the schema when the model has no basis to
choose a primary, and it doubles the validation surface.

### 2. New typed collection, not a bare array on `AIResponse`

**Decision:** Introduce a `TransactionIntentCollection` DTO wrapping
`@var TransactionIntent[]` plus a couple of helpers (`count()`, `first()`,
`all()`). `AIResponse` carries it (for the transaction path) alongside the
existing single `intent` accessor for dispatch/report.

**Why:** A bare `array` on `AIResponse` loses typing and forces every consumer
to re-assert element types. A collection keeps the type system honest (the
validator guarantees every element is a validated `TransactionIntent`) and gives
`HandleIncomingMessage` a clean `foreach` target. It also leaves room for a
later batch-confirmation method without reshaping the DTO again.

**Alternative considered:** Make `TransactionIntent` itself recursive (an
intent can hold child intents). Rejected — that conflates “one transaction” with
“a message’s transactions” and breaks the clean value-object semantics of
`TransactionIntent`.

### 3. Single-element array is the legacy single-intent

**Decision:** When the message has one transaction, the model emits a
one-element `transactions` array. Legacy consumers that today read
`AIResponse->intent` (a single `TransactionIntent`) are migrated to read the
collection’s `first()`. The single-element case is behaviourally identical to
today (one intent, one confirm/persist).

**Why:** This makes the change a strict superset — no existing single-transaction
test or path regresses, and the multi-transaction cases become first-class.
Keeping one code path (always read the collection) avoids two branches in
`HandleIncomingMessage`.

**Alternative considered:** Keep `AIResponse->intent` for the single case and
add `->transactions` only when >1. Rejected — two branches drift; one path is
simpler and the collection already handles the n=1 case.

### 4. Ambiguity is per-element, not whole-message

**Decision:** `requires_confirmation`/`missing_information` live on each
`transactions` element. A message mixing one clear and one ambiguous transaction
produces a two-element array where only the ambiguous element is flagged — the
clear one is still recorded. The previous whole-message collapse-to-ambiguous
behaviour (the interim test assertion) is retired.

**Why:** The live tests asserted whole-message ambiguity only as an interim
honest expectation because the schema could not express multiple intents. With
a list, the honest expectation is per-element: record what is clear, flag what
is not. This is the behaviour the scenario file actually wants.

**Alternative considered:** Keep whole-message ambiguity (flag all if any is
ambiguous). Rejected — it forces the user to re-confirm a perfectly clear
transaction because an unrelated one in the same message was ambiguous, which is
the kind of friction the scenario file works against.

### 5. «با» does not split; «،»/«و» between amount+object pairs does

**Decision:** The split rule in the prompt distinguishes connectors that join
*two amount+object pairs* (split: «۲۰ تومن ناهار و ۱۰ تومن نوشابه» → 2) from
connectors that attach a modifier to a single object (no split:
«۲۰ تومن ناهار با نوشابه» → 1, Scenario 6.7). Worked examples anchor both.

**Why:** Scenario 6.7 explicitly forbids splitting «با»-joined single-object
phrases; the rule must distinguish the two connector roles or it over-splits.

**Alternative considered:** Split on every «و»/«،». Rejected — it would split
6.7 into two bogus transactions (a “نوشابه” line with no amount).

## Risks / Trade-offs

- **Schema / DTO / consumer migration surface:** this is the largest of the
  three proposals — it touches the schema (both variants), the validator, two
  DTOs, and `HandleIncomingMessage`. Mitigation: each element reuses the
  existing per-field validation, so the net new logic is the array map + the
  collection wrapper; the single-element path is preserved.
- **`additionalProperties:false` on the Gemini variant:** Gemini’s
  OpenAI-compatible layer rejects vague object types; the per-element shape must
  declare full `properties` + `additionalProperties:false` (already done for the
  current top-level object — the same shape moves inside `transactions.items`).
- **Confirm/persist UX:** `HandleIncomingMessage` must loop the collection and
  confirm/persist each; the interim ambiguity-flag assertion is retired in
  favour of asserting all three resolved amounts. The two live tests move from
  `assertTrue(isAmbiguous())` to per-element amount/category assertions — this
  is the intended upgrade, not test-gaming (the assertions get *strictly
  stronger*, demanding all three amounts rather than a single ambiguity flag).
- **Model drift on splitting:** the model may over- or under-split. Mitigation:
  the worked-example block covers both the split (6.1) and no-split (6.7) cases,
  and a one-element result is always valid.

## Decisions (batch confirmation UX)

### 6. Batch confirmation: multiple simultaneous active rows

**Decision:** `PendingInteractionManager` gains a `createBatch` method that
creates N confirmation rows in a single transaction *without* calling
`supersedeActive`. The existing `create` (with `supersedeActive`) is kept for
the single-transaction path and for clarification/edit rows which are still
mutually exclusive. A new `supersedeOne` method selectively supersedes a single
row by token.

**Why:** The current `create` → `supersedeActive` design assumes at most one
active pending interaction per user. That's correct for the single-transaction
path (one confirmation at a time) and for sequential edits (you can't have two
concurrent edits). But for batch confirmations from `routeCollection`, all N
rows must coexist. The `createBatch` path bypasses `supersedeActive` so
sibling rows stay active.

`supersedeOne` is needed for the edit-conflict flow: when the user chooses
"abandon old edit, start new", the old edit row is superseded individually
(not all rows).

**Alternative considered:** Remove `supersedeActive` from `create` entirely and
let any number of rows coexist. Rejected — that would allow a user to have two
active clarification questions at once, which is confusing. The
mutual-exclusion rule is correct for the single-intent path; only batch
confirmations need the exception.

### 7. Edit conflict: one active edit at a time

**Decision:** When the user taps "edit" on a confirmation while another
confirmation's edit is already active, the system detects the conflict (active
`PendingInteractionType::Edit` with a different token) and presents a
resolution keyboard:

- «باشه ویرایش همون قبلی رو ادامه می‌دم» — acks the callback, user stays in
  the old edit
- «ولش کن بریم برای ویرایش این یکی» — supersedes the old edit, starts the
  new edit

The resolution is handled inline in the callback handler (`onEdit`/`onEditField`).

**Why:** Without this guard, the user starts an edit on transaction A, then
taps edit on B, and the system silently supersedes A's edit. The user's next
message (intended for A) is now captured as B's edit answer, producing a
corrupted transaction. The explicit resolution prevents data corruption.

**Alternative considered:** Silently queue edits. Rejected — the user would
not know which edit their next message applies to.

### 8. Confirm/cancel in a batch doesn't affect siblings

**Decision:** `onConfirm` and `onCancel` resolve only the target row. They do
NOT call `supersedeActive` or touch sibling rows. The batch rows stay active
until individually resolved, cancelled, or expired.

**Why:** The user must be able to confirm transaction #1, then confirm
transaction #2, without #3 being prematurely cancelled.

**Alternative considered:** When one is confirmed, supersede all others.
Rejected — that would lose the other transactions extracted from the same
message.

### 9. `processNewMessage` supersedes all batch rows

**Decision:** When a new message arrives (not a callback), the existing
`supersedeActive` in `processNewMessage` still runs and supersedes ALL active
rows (batch confirmations, edits, clarifications). The user has moved on to a
new topic.

**Why:** This is the existing behaviour and is correct — if the user sends a
new message while confirmations are pending, they're starting a new
conversation. All stale rows should be cleared.

### 10. Edit operations in batch mode must NOT supersede sibling rows

**Decision:** `createEdit` and `createConfirmation` (when used during a batch
edit flow) must NOT call `supersedeActive`. Instead, they use a new
`supersedeActiveEdits` helper that only supersedes the user's active edit row
(if any), leaving all confirmation batch rows untouched. The existing `create`
method is kept for the single-transaction path where superseding all rows is
correct.

**Why:** The current `create()` → `supersedeActive()` wipes all active rows
for the user. When the user edits one transaction in a batch, the sibling
confirmation rows are superseded and their tokens become invalid. This is the
root cause of the "expired" error on confirm/cancel buttons after an edit.

The fix introduces `createEditForBatch` and `createConfirmationForBatch`
methods (or a flag) that skip `supersedeActive` and only clean up the
previous edit row. The batch confirmation rows stay active.

**Alternative considered:** Remove `supersedeActive` from `create` entirely.
Rejected — the single-transaction path (clarification/edit) still needs mutual
exclusion. Only batch-mode operations need the exception.

### 11. Edit confirmation/cancel messages to show result

**Decision:** When `onConfirm` or `onCancel` resolves a transaction, the bot
edits the original confirmation message using `editMessageText` to append
a status icon and short text (e.g. "✅ تأیید شد" / "❌ لغو شد"), and removes
the inline keyboard via `editMessageReplyMarkup` (or combines both into one
`editMessageText` call with `reply_markup` set to remove). The `message_id`
from the original `sendMessage` response is stored on the `PendingInteraction`
row so it can be referenced later.

**Why:** Without editing the message, the inline keyboard stays visible after
the action is taken, which is confusing — the user may tap confirm again and
get "already done". Editing the message provides clear visual feedback.
The Bale Bot API supports `editMessageText` and `editMessageReplyMarkup`
with the same parameters as Telegram's Bot API.
