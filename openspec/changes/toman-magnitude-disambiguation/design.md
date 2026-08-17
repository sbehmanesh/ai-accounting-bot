## Context

The transaction-extraction system prompt (`TransactionAnalysisPrompt::systemPrompt`)
already instructs the model to return amounts in toman as integers and to avoid
inventing values, and it lists the seeded category vocabulary. What it lacks is
any reference for the Iranian «تومن» magnitude ambiguity: the model sees «۱۰ تومن»
and, with no anchoring reference, returns the literal digit `10`. The live scenario
tests (`tests/Feature/Ai/LiveScenarioIntentTest`, real LLM, no PSR-18 mock) prove
this is not a rounding edge case — for a car sale, rent, and salary the model
returned `amount = 10` and recorded it as a clean confirmed transaction.

The scenario file already prescribes the fix in Section 9: a curated price
anchoring table (≈68 goods/services → toman ranges) plus Disambiguation Rules 1–5.
None of that text is currently in the prompt. This change injects it.

The prompt is rendered in two variants — `systemPrompt()` (OpenAI) and
`geminiSystemPrompt()` (Gemini, appends a null-default note). The Gemini variant
calls `systemPrompt()` and concatenates, so a single addition to `systemPrompt()`
reaches both variants automatically.

## Goals / Non-Goals

**Goals:**
- Make the model apply magnitude logic to bare «X تومن» amounts so a car sale no
  longer records as 10 toman
- Inject the Section 9 price-anchoring table + Rules 1–5 + worked examples into
  the transaction prompt (both variants)
- Keep the change entirely in the prompt layer — no schema, DTO, or validator
  change is needed (the schema already accepts any non-negative integer; the
  validator already gates the shape)

**Non-Goals:**
- A formal “confidence per magnitude” field or multi-candidate amounts — the
  model picks one magnitude per Rule 2/4 and flags ambiguity only when it cannot
  place the amount
- Sub-1000 enforcement in the validator (already the spec’s Rule 3 intent; this
  change only restates it in the prompt — validator hardening is a separate
  concern)
- Re-training or fine-tuning the model — pure prompt engineering
- Foreign-currency rejection (covered by `future-intent-rejection` and existing
  behaviour) and multi-transaction extraction (separate change)

## Decisions

### 1. Inject the table via a placeholder, mirroring the category-list pattern

**Decision:** Add a `PRICE_TABLE` placeholder to the `systemPrompt()` heredoc
and a `priceAnchoringTable()` method that returns the Section 9 table as a
bullet list. Replace it in the existing `str_replace` call alongside
`TODAY_GREGORIAN` / `CATEGORIES`.

**Why:** The category list is already injected exactly this way (`categoryList()`
+ `CATEGORIES` placeholder). A second placeholder keeps the prompt body readable
and lets the table be edited/maintained in one method without touching the prose.
Because `geminiSystemPrompt()` calls `systemPrompt()`, both variants receive the
table for free.

**Alternative considered:** Hard-code the table inline inside the heredoc.
Rejected — the table is ~68 rows; inlining it would make the prompt prose
unreadable and the table impossible to maintain.

### 2. The table is the authoritative magnitude source; Section 3.4’s 10B car value is reconciled

**Decision:** The curated price-anchoring table (Section 9) is the source of truth
for magnitude resolution. Per Rule 2, «۱۰ تومن ماشین» → car range 500,000,000–
2,000,000,000 → «10» placed as 1,000,000,000 (1 milliard). The live test
`test_ten_toman_car_sold_is_ten_milliard` currently asserts 10,000,000,000 (from
scenario Section 3.4). The Section 3.4 expectation and the Section 9 Rule 2 example
(1,000,000,000) plus the table itself are mutually inconsistent; this change
treats the table + Rule 2 as authoritative and reconciles the test to
1,000,000,000.

**Why:** The table is the engineered, defensible rule; Section 3.4’s «500M–20B /
10 fits as 10B» predates the curated table and contradicts both Rule 2’s worked
example and row 52 (cars cap at 2B). Aligning to the table makes the car, rent,
and salary cases all deterministically resolvable. Rent (10M) and salary (10M)
test expectations already match the table, so only the car test moves.

**Alternative considered:** Keep the test at 10B and widen the car range in the
table to 500M–20B so «10» resolves to 10B. Rejected — a 20B-toman car is far above
2026 Iranian mid-range car prices and would mis-anchor every other car input. The
lower, table-consistent 1B is the honest magnitude.

### 3. Flag-not-record for unplaceable magnitudes

**Decision:** When the model cannot confidently place a bare «X تومن» in the
object’s range, it sets `requires_confirmation=true` and lists `amount` (or a
`magnitude` note) in `missing_information` — it does NOT emit a clean integer.
This reuses the existing ambiguity machinery (`isAmbiguous()` /
`requires_confirmation`), so no new field or validator path is needed.

**Why:** The spec already mandates “no invented values” and an ambiguity path. The
failure mode observed (literal `10` recorded as clean) is exactly what this rule
prevents. Routing unplaceable magnitudes through the existing ambiguity flag is
the smallest change that closes the data-corruption gap.

## Risks / Trade-offs

- **Prompt length / cost:** the table (~68 rows) adds tokens to every
  transaction-extraction call. Mitigation: it is static and prompt-cacheable; the
  latency/accuracy trade-off favours correctness for amounts (the core domain
  invariant).
- **Internal scenario-file inconsistency (car 10B vs 1B):** surfaced and resolved
  in Decision 2 — the test expectation is reconciled to the table, not weakened
  to “pass anyway”. The user’s standing constraint (do not engineer tests to pass
  the current code) is respected: the assertion still demands a milliard-magnitude
  amount, never the literal `10` the model currently returns.
- **Model drift on table lookup:** the model may mis-key an object to the wrong
  row. Mitigation: the worked-example block anchors the most common cases
  (bread/taxi/fuel/rent/car/salary), and Rule 4 (lower magnitude when torn) plus
  the ambiguity fallback bound the worst case to a confirmation prompt rather
  than a silent wrong record.
- **Gemini adherence:** the Gemini variant already proves able to follow
  prompt-instructed defaults; the same prose reaches it, so no schema change is
  required.
