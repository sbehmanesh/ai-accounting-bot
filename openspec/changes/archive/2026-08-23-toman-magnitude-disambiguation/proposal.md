## Why

Colloquial Persian amounts like «۱۰ تومن» are magnitude-ambiguous: «10 تومن» can
mean 10,000 (bread), 10,000,000 (rent/salary), or 10,000,000,000 (a car) depending
only on *what was bought*. The current transaction-extraction system prompt has no
price-anchoring reference and no magnitude rule, so the model resolves the bare
number literally. The live scenario tests (`tests/Feature/Ai/LiveScenarioIntentTest`,
real LLM calls, no mock) confirm this concretely:

- `test_ten_toman_car_sold_is_ten_milliard` → model returned `amount = 10`
  (expected 10,000,000,000). *“Failed asserting that 10 is identical to 10000000000.”*
- `test_ten_toman_rent_is_ten_million` → model returned `amount = 10`
  (expected 10,000,000). *“Failed asserting that 10 is identical to 10000000.”*
- `test_ten_toman_salary_is_ten_million` → model returned `amount = 10`
  (expected 10,000,000). *“Failed asserting that 10 is identical to 10000000.”*

The model returned the literal digit `10` for a car sale, rent, and salary — i.e.
it recorded a clean, confirmed transaction for “10 toman” with no ambiguity flag.
Nothing in Iran costs 10 toman, so these are silent data-corruption failures, not
edge cases. The scenario file already prescribes the fix in Section 9 (price
anchoring table + Disambiguation Rules 1–5); this change injects it into the
transaction prompt.

## What Changes

- Inject the curated Iranian price-anchoring table (Section 9, ~68 goods/services →
  toman price ranges) into `TransactionAnalysisPrompt` so the model can
  cross-reference the transaction object against a real-world range
- Add the magnitude disambiguation rules to the prompt:
  1. Explicit units (`هزار`/`میلیون`/`میلیارد`) take priority — no guessing
  2. Bare «X تومن» → look up the object in the table, place X as the most
     significant digits in the middle of the object’s range
  3. No sub-1000 toman amounts (already partially handled; codified in the prompt)
  4. When torn between two magnitudes, pick the lower one
  5. Object not in table → fall back to general price knowledge, same logic
- Add the worked-example block («۱۰ تومن نون» → 10,000, «۱۰ تومن ماشین» → 1
  milliard, «۱۰ تومن اجاره» → 10,000,000) so the model anchors on the table, not
  on the literal digit

## Capabilities

### Modified Capabilities
- `ai-intent-extraction`: the Persian transaction-analysis prompt now carries a
  price-anchoring table and magnitude rules; the “Persian prompt architecture” and
  “Ambiguity and missing information” requirements gain magnitude-disambiguation
  scenarios

## Impact

- `app/AI/Prompts/TransactionAnalysisPrompt.php` — `systemPrompt()` and
  `geminiSystemPrompt()` gain the price-anchoring table + rules block (both
  variants share the same body; the gemini variant only appends its null-default
  note)
- `tests/Feature/Ai/LiveScenarioIntentTest.php` — `test_ten_toman_car_sold_*` car
  expectation (10,000,000,000) must be reconciled against the table’s car range
  (500M–2B → «10» resolves to 1,000,000,000); see design Decision 3
- `tests/scenarios/bot-conversation-scenarios.txt` — Section 3.4 car expectation
  (10B) conflicts with Section 9 Rule 2 example (1B) and the table; this change
  treats Section 9 + the table as authoritative
