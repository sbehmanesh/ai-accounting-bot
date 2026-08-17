## Why

A message like «فردا میخوام ۲۰۰ تومن خرید کنم» (Scenario 8.13) is a *future*
plan, not a spent amount. The bot must never register a confirmed expense for a
future date. The current transaction-extraction prompt says nothing about tense —
it only says “don’t invent missing values” and “return toman integers”. With no
tense rule, the live LLM sees «۲۰۰ تومن خرید کنم» and records a clean confirmed
200,000-toman expense, because nothing in the prompt tells it that a future-tense
verb («میخوام … کنم») is a refusal-to-record condition.

The live scenario tests (`tests/Feature/Ai/LiveScenarioIntentTest`, real LLM, no
mock) confirm this:

- `test_future_intent_is_not_recorded` → «فردا میخوام ۲۰۰ تومن خرید کنم» recorded
  as a clean confirmed expense. *“Failed asserting that false is true.”* (The
  intent was not flagged ambiguous, not Unknown, and `amount` was non-null — i.e.
  it was silently recorded as a real future-dated transaction.)
- `test_hypothetical_is_not_recorded` (Scenario 8.14 «اگه ۲۰۰ تومن میدادم چی
  میشد؟») currently passes, but only by luck of phrasing — the prompt gives the
  model no principled reason to reject it, so it is a latent failure.

Recording a future plan as a real expense is silent data corruption: the user’s
balance is debited today for money they have not spent. This change adds an
explicit tense/modality rule to the transaction prompt so future and hypothetical
intents are refused at extraction time.

## What Changes

- Add a tense/modality rule block to `TransactionAnalysisPrompt::systemPrompt()`:
  1. Past/completed tense («دادم», «گرفتم», «فروختم») → record normally.
  2. Future tense («فردا/هفته بعد/ماه آینده میخوام … کنم/بخرم/بدم») → do NOT
     record; set `transaction_type=unknown`, `amount=null`,
     `requires_confirmation=true`, and list `future_intent` in
     `missing_information`. Ask the user to send it again once it has happened.
  3. Hypothetical/conditional («اگه/اگر … می‌دادم/بود، چی میشد؟») → same refusal:
     `unknown`, `amount=null`, `requires_confirmation=true`,
     `missing_information` includes `hypothetical`.
  4. Informational statements about price («قیمت دلار شده ۵۰ تومن»,
     Scenario 8.12) → do NOT extract a transaction (already routed by dispatch as
     `other`; restated here so a mis-dispatched one is still refused).
- Add a worked-example block so the model anchors tense over the presence of an
  amount: «فردا ۲۰۰ تومن خرید می‌کنم» → refused; «دیروز ۲۰۰ تومن خریدم» →
  recorded.

## Capabilities

### Modified Capabilities
- `ai-intent-extraction`: the Persian transaction-analysis prompt gains an
  explicit tense/modality rule; the “Ambiguity and missing information” and
  “No invented values” requirements gain future/hypothetical refusal scenarios

## Impact

- `app/AI/Prompts/TransactionAnalysisPrompt.php` — `systemPrompt()` gains the
  tense rule block + worked examples; `geminiSystemPrompt()` receives it
  automatically (it delegates to `systemPrompt()`). No schema or validator
  change is needed — the schema already accepts `transaction_type=unknown` and
  `amount=null`, and `IntentValidator` already gates the shape.
- `tests/Feature/Ai/LiveScenarioIntentTest.php` — `test_future_intent_is_not_recorded`
  is the assertion the proposal is built to satisfy; it stays as-is (the proposal
  must make it pass, not weaken it).
