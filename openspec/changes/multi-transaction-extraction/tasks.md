## 1. Schema

- [ ] 1.1 In `TransactionAnalysisPrompt::jsonSchema()`, move the transaction-intent fields inside a `transactions` array (`type: array`, `items: <the current per-transaction object>`). Keep `additionalProperties` consistent. Keep `required` covering the per-element fields.
- [ ] 1.2 Do the same in `geminiJsonSchema()`: a `transactions` array whose `items` is the single-type, `additionalProperties:false` per-element object (Gemini rejects vague object types — the element shape must declare full `properties`).
- [ ] 1.3 Ensure the per-element object still carries `transaction_type` enum, `amount` (nullable for OpenAI / `integer` for Gemini), `currency`, `counterparty`, `transaction_date`, `due_date`, `description`, `category`, `confidence`, `requires_confirmation`, `missing_information`, `evidence`.

## 2. Prompt

- [ ] 2.1 Add a split rule to `systemPrompt()`: one `transactions` element per distinct amount+object pair; «،» and «و» between two amount+object pairs split; «با» attaching a modifier to a single object does NOT split.
- [ ] 2.2 Add a worked-example block: «۲۰ تومن ناهار و ۱۰ تومن نوشابه» → 2 elements (20,000 / 10,000); «۲۰ تومن ناهار با نوشابه» → 1 element (20,000); «امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم» → 3 elements (20,000 / 50,000 / 30,000).
- [ ] 2.3 Instruct per-element `requires_confirmation`/`missing_information`: a clear element is recorded normally even if a sibling element in the same message is ambiguous.
- [ ] 2.4 Confirm `geminiSystemPrompt()` receives the rule automatically (it delegates to `systemPrompt()`).

## 3. Validator + DTO

- [ ] 3.1 Refactor `IntentValidator::validate()` to map over `transactions`, validating each element via the existing per-field helpers (`transactionType`, `amount`, `counterparty`, `date`, `category`, `confidence`, `bool`, `stringList`, `evidence`) and returning a `TransactionIntentCollection`.
- [ ] 3.2 Introduce `app/DTOs/TransactionIntentCollection.php` wrapping `TransactionIntent[]` with `count()`, `first()`, `all()`; guarantee at least one element (throw `IntentExtractionException(KIND_SCHEMA)` on an empty array).
- [ ] 3.3 Update `TransactionIntent::toArray()`/`fromValidatedArray()` semantics for the per-element shape; add a `TransactionIntentCollection::toArray()` for `pending_interactions.partial_intent` storage of the whole batch.

## 4. AIResponse + consumer

- [ ] 4.1 Update `AIResponse` to carry the collection for the transaction path (typed union with `DispatchResult`/`ReportRequest`).
- [ ] 4.2 Migrate `HandleIncomingMessage` (lines ~394, ~436, ~540) to read the collection and confirm/persist each `TransactionIntent` element in a loop.
- [ ] 4.3 Keep the single-element path behaviourally identical (one-element array ⇒ one confirm/persist), so existing single-transaction feature tests and the EndToEndSmokeTest mocks still pass.

## 5. Tests

- [ ] 5.1 Upgrade `test_multi_transaction_message_is_flagged_ambiguous` to `test_multi_transaction_message_extracts_three`: assert the collection has 3 elements with resolved amounts 20,000 / 50,000 / 30,000 and the food category on each (Scenario 6.1).
- [ ] 5.2 Upgrade `test_multi_transaction_with_categories_is_flagged_ambiguous` to `test_multi_transaction_mixed_categories_extracts_three`: assert 3 elements 20,000 / 50,000 / 10,000 with transportation / food / utilities (Scenario 6.2).
- [ ] 5.3 Add a no-split assertion for «با» (Scenario 6.7): one element only.
- [ ] 5.4 Confirm the single-transaction live tests (`test_ten_toman_*`, `test_explicit_five_hundred_thousand`, etc.) still pass against the real endpoint — the one-element array path must not regress.

## 6. Verification (live, real LLM)

- [ ] 6.1 Re-run `php artisan test --filter=LiveScenarioIntentTest` and confirm the upgraded multi-transaction tests pass against the real endpoint and no single-transaction test regresses.
