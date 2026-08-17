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
