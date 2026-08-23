## Context

The existing confirmation flow uses a callback-driven field picker to let users
edit individual fields of a proposed transaction before confirming. The editable
fields are: amount, transaction_date, counterparty, transaction_type, and
description. Category is notably absent.

The report pipeline has a `ReportRequest` DTO with period, category, counterparty,
and amount filters, but no concept of a row-count limit. The `ReportQuery` always
returns up to 20 rows. The `ReportAnalysisPrompt` has no instruction for
extracting a count, and the period token set has no "recent N" concept.

See proposal.md for motivation.

## Goals / Non-Goals

**Goals:**
- Add `category` as a first-class editable field in the confirmation flow on par
  with amount, date, counterparty, type, and description
- Add a `limit` parameter to the report pipeline end-to-end: prompt → validator
  → DTO → query
- Teach the report prompt to extract "recent N" phrases (e.g. "آخرین ۵ تراکنش")

**Non-Goals:**
- Pagination (next/prev page) for reports — still single-message only
- Bulk category editing on existing transactions
- Category rename or custom category creation
- Changing the `toArray()` key for category in `TransactionIntent` (it already
  stores as `category` and re-validates correctly)

## Decisions

### 1. Category edit uses the same field-picker mechanism

**Decision:** Add `category` to const `EDITABLE_FIELDS`, add a callback button
labelled `messages.edit.field_category`, and handle it in `onEditField` the same
way other fields are handled. No new edit type or special flow.

**Why:** The field-picker pattern is already proven and tested for five fields.
Adding a sixth is a single-line change to `EDITABLE_FIELDS`, a button addition,
and translation keys. The edit-answer handler (`handleEditAnswer`) already
extracts any field from the model reply and merges it — it doesn't need to know
which field was selected, only that the model should produce a value for that
field's key.

**Alternative considered:** A separate category-picker inline keyboard showing
all seeded categories. Rejected because the seeded set can be large (10+), and
the user experience is that they type/say the category name, same as they do
for counterparty or description. The AI resolves the name to the seeded vocabulary.

### 2. Category name resolution on edit

**Decision:** The edit-answer extraction prompt tells the model to extract a
`category` field from the user's reply. The model proposes a category name;
the `IntentValidator::category()` method already resolves it to an ID. The
merged intent is re-validated, so an out-of-vocabulary name → null categoryId,
which is acceptable (uncategorized). The edit is not rejected.

**Why:** Reuses the existing `IntentValidator::category()` resolution. No new
code path needed. An "unknown" category is not an error — it's just uncategorized.

### 3. Limit as an optional integer in ReportRequest

**Decision:** Add `public readonly ?int $limit = null` to `ReportRequest`. The
validator caps it at 20 (the existing `LIST_LIMIT`). The prompt instructs the
model to extract a count only when explicitly stated. The `ReportQuery` uses
`$request->limit ?? self::LIST_LIMIT`.

**Why:** Minimal change. The DTO is a pure value object — adding a field is
trivial. The query already uses `take()`, so swapping the hardcoded constant
for `$request->limit` is a one-line change. The validator capping at 20
prevents the model from requesting unbounded results.

**Alternative considered:** A separate `recent_n` period token that combines
limit + no-date-filter. Rejected because it conflates two concerns. A limit is
orthogonal to period — a user might want "10 expenses this month" (limit 10 +
month period) or "last 5 transactions" (limit 5 + no period). Separating them
lets the two compose naturally.

### 4. Prompt changes for limit extraction

**Decision:** Add to the `ReportAnalysisPrompt` system prompt:
- A `limit` field description: integer, only when user explicitly states a count
- Instruction that "آخرین N تراکنش" means `kind: transaction_list`, `limit: N`,
  `period_token: none`

**Why:** The model already understands Persian numbers. The new instruction is
a few lines. The JSON schema gets a new optional `limit` property. The Gemini
schema variant uses a default of 0 to mean "no limit".

### 5. Translation keys

**Decision:** Add `messages.edit.field_category` and `messages.edit.ask_category`
to `lang/fa/messages.php`.

**Why:** Consistent with existing pattern. All edit fields have a `field_*` button
label and an `ask_*` prompt.

## Risks / Trade-offs

- **Model drift on category name**: The model might propose a category name that
  doesn't match the seeded set. Mitigation: `IntentValidator::category()` drops
  unknown names to null — the transaction is persisted uncategorized, not
  rejected. The user sees the confirmation and can try again.
- **Limit extraction fragility**: The model might extract a limit when none was
  intended (e.g. "۲۰" in a description). Mitigation: The prompt instructs the
  model to extract a limit only when it's clearly a result count. The validator
  caps at 20, so even a false positive is bounded.
- **Gemini nullable incompatibility**: The Gemini JSON schema can't use
  `["integer", "null"]`. Mitigation: Use 0 as the "no limit" sentinel in the
  Gemini schema, and convert 0 → null in the validator.
