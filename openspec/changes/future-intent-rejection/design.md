## Context

The transaction-extraction prompt (`TransactionAnalysisPrompt::systemPrompt`)
instructs the model to return toman integers, resolve relative Persian dates,
avoid inventing missing values, and flag ambiguity. It says nothing about the
**tense or modality** of the user’s message. Persian colloquial future and
hypothetical forms are easy to misread as completed actions because they still
contain a number and an object («۲۰۰ تومن خرید»). The live scenario tests prove
the model records «فردا میخوام ۲۰۰ تومن خرید کنم» as a clean confirmed expense
(Scenario 8.13; `test_future_intent_is_not_recorded` fails with “Failed
asserting that false is true”).

The scenario file already prescribes the behaviour in Section 8.13 (“recognize
this as future intent … refuse to register any expense or income for future”) and
8.14 (hypothetical → do not extract). Neither rule is in the prompt. This change
injects a tense/modality rule block plus worked examples.

Both prompt variants share the same body (`geminiSystemPrompt()` calls
`systemPrompt()` and appends only its null-default note), so a single addition to
`systemPrompt()` reaches both.

## Goals / Non-Goals

**Goals:**
- Make the model refuse future-tense and hypothetical intents at extraction time
  rather than recording them as clean transactions
- Inject an explicit tense/modality rule + worked examples into the transaction
  prompt (both variants)
- Keep the change entirely in the prompt layer — the schema already permits
  `transaction_type=unknown` and `amount=null`, and `IntentValidator` already
  gates the shape, so no schema/DTO/validator change is needed

**Non-Goals:**
- A formal `tense` enum field on the intent DTO — the refusal is expressed
  through the existing `unknown` type + `null` amount + `missing_information`
  reason string
- Scheduling/planning support (storing a future intent for later confirmation)
  — the spec only requires refusal + clarification, not a planner
- Date-based refusal (a transaction dated tomorrow is also wrong, but the tense
  rule is the primary guard; validator-level hardening of `transaction_date`
  against the reference date is a separate concern)

## Decisions

### 1. Refuse via the existing `unknown`/`null`/`requires_confirmation` machinery

**Decision:** When the message is future or hypothetical, the model sets
`transaction_type=unknown`, `amount=null`, `requires_confirmation=true`, and
lists a reason (`future_intent` or `hypothetical`) in `missing_information`.
No new schema field, no new DTO property, no new validator path.

**Why:** The existing intent shape already supports refusal cleanly: `unknown`
is a valid `transaction_type` enum member, `amount` is nullable, and
`isAmbiguous()` already honours `requires_confirmation`. The live test
`test_future_intent_is_not_recorded` asserts exactly this union
(`isAmbiguous() || type===unknown || amount===null`), so the refusal satisfies
the test without any test change. Routing through existing fields is the smallest
change that closes the gap.

**Alternative considered:** Add a dedicated `tense: "past"|"future"|"hypothetical"`
field to the schema and DTO. Rejected — it would require schema, DTO, validator,
and Gemini-variant changes for information that is only ever used to refuse
recording, which `unknown`+reason already expresses.

### 2. Rule placed in `systemPrompt()` prose, not the schema

**Decision:** The tense/modality rule is added as prose + worked examples in the
`systemPrompt()` heredoc. The schema is unchanged. Because
`geminiSystemPrompt()` delegates to `systemPrompt()`, both variants receive the
rule for free.

**Why:** The schema is a shape guardrail, not a semantics teacher; tense detection
is a language-understanding task that belongs in the prompt. The category-list
pattern already shows prose rules + examples working in this prompt.

**Alternative considered:** Encode tense detection as a JSON-schema constraint
(e.g. forbid `amount>0` when a `tense` field equals `future`). Rejected — JSON
Schema cannot express natural-language tense; this is fundamentally a prompt
responsibility.

### 3. Tense takes priority over the presence of an amount

**Decision:** The rule explicitly states that the presence of a number and an
object does not by itself justify a record — a future-tense verb overrides it.
The worked examples anchor this («فردا … می‌کنم» → refused; «دیروز … خریدم» →
recorded) so the model does not pattern-match on «۲۰۰ تومن خرید».

**Why:** The observed failure is exactly amount-led recording: the model saw the
amount and recorded it, ignoring «فردا میخوام … کنم». Making tense override amount
is the precise fix.

**Alternative considered:** Refuse only when *both* a future marker and an amount
are present. Rejected — future intent without an amount is already null-amount
ambiguous; the rule must cover the amount-bearing case, which is the dangerous
one.

## Risks / Trade-offs

- **Over-refusal:** the model may become conservative and refuse past-tense
  phrasings that read ambiguously (e.g. «۲۰۰ تومن می‌خوام خرج کنم» as a present
  habit). Mitigation: the worked-example block includes a clear past-tense
  example, and Rule 1 explicitly names the completed-tense verbs that record
  normally.
- **Hypothetical false positive (8.14) already passes:** it currently passes by
  luck; the rule makes it pass by principle. No regression risk, but the rule
  must not weaken it.
- **Informational statements (8.12 «قیمت دلار شده ۵۰ تومن»):** dispatch should
  route these to `other`, not transaction extraction. The tense rule restates
  the refusal so a mis-dispatched one is still refused — defense in depth, no
  schema change.
- **Model drift on tense detection:** Persian colloquial future markers are
  varied («قراره», «شاید», «حتماً فردا»). Mitigation: the rule lists the common
  markers and falls back to `requires_confirmation` when the model is unsure of
  tense — refusing on uncertainty is the safe direction.
