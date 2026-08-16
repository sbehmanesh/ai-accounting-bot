## Context

The project already has an LLM-powered bot that extracts transactions from Persian text. Existing specs cover intent extraction (`ai-intent-extraction`), transaction confirmation (`transaction-confirmation`), and categorization (`transaction-categorization`). No test scenario file exists yet for manual QA. The bot currently receives a system prompt that instructs it to parse amounts but has no real-world price anchoring to disambiguate colloquial "تومن" magnitudes.

## Goals / Non-Goals

**Goals:**
- Produce a single `tests/scenarios/bot-conversation-scenarios.txt` file with structured, executable-looking test scenarios
- Design a prompt-engineering approach for currency disambiguation using real-world Iranian price anchoring
- Cover all interaction categories: greetings, transaction entry, edits, follow-ups, multi-session, edge cases

**Non-Goals:**
- Automated test execution (the file is for manual QA and future automation reference)
- Code changes to the bot, prompt injection logic, or database schema
- Voice simulation or speech-to-text concerns
- Foreign currency handling beyond rejection/flagging

## Decisions

### Decision 1: Scenario file format — structured plain text with Persian + English annotations

**Choice**: Plain text with `## Scenario:` headers, `User:` / `Bot:` / `Expected:` blocks, and inline English annotations for non-Persian-speaking QA engineers.

**Alternatives considered**:
- Gherkin/Cucumber `.feature` files: Too rigid for conversational flows; Persian text in Gherkin is awkward.
- JSON/CSV test cases: Loses readability for multi-turn conversations.
- Markdown: Chosen implicitly — readable, supports hierarchy, and already used in the repo.

**Rationale**: The file is read by humans first. Plain text with clear delimiters is universally accessible and easy to copy-paste into actual bot conversations.

### Decision 2: Currency disambiguation — prompt-level price anchoring table

**Choice**: Augment the LLM system prompt with a table of common Iranian goods/services and their approximate real-world price ranges in tomans. The LLM uses this as a lookup to infer magnitude when the user says "X تومن" without explicit units.

**Price anchoring table structure** (injected into the system prompt):

```
| Object / Service        | Approximate price range (tomans) | Category hint     |
|-------------------------|----------------------------------|-------------------|
| نون (bread)             | 5,000 – 50,000                  | food              |
| تاکسی / اسنپ (taxi)     | 20,000 – 200,000                | transportation    |
| بنزین (fuel)            | 30,000 – 500,000 (full tank)    | transportation    |
| ناهار / رستوران (lunch) | 50,000 – 500,000                | food              |
| شارژ موبایل (top-up)    | 10,000 – 100,000                | utilities         |
| قبوض (bills)            | 50,000 – 5,000,000              | utilities         |
| لباس (clothing)         | 100,000 – 2,000,000             | shopping          |
| اجاره (rent)            | 5,000,000 – 50,000,000          | housing           |
| ماشین (car)             | 500,000,000 – 2,000,000,000     | vehicle           |
| خونه (house)            | 2,000,000,000 – 20,000,000,000  | housing           |
| حقوق (salary)           | 5,000,000 – 50,000,000          | income            |
```

**Disambiguation rule**: When the user says "X تومن" and the transaction object matches a row in the table, the LLM SHALL interpret "X" as the most significant digits of a price in that range. For example, "10 تومن نون" → 10,000 tomans (matches bread range), "10 تومن بنزین" → 100,000 tomans, "10 تومن ماشین" → 100,000,000 or 1,000,000,000 tomans.

**Alternatives considered**:
- Hard-coded magnitude mapping per category: Too rigid; prices change over time.
- Asking the user to clarify: Degrades UX; the bot should be smart enough to guess.
- Always defaulting to one magnitude: Would be wrong too often.

**Rationale**: The LLM already has world knowledge about prices. Providing explicit anchors gives it a reference grid to make informed guesses. The table is easy to update as prices change.

### Decision 3: No sub-1000 toman amounts

**Choice**: The prompt and validation logic SHALL enforce that no transaction amount is below 1000 tomans. If the LLM extracts a sub-1000 amount, it SHALL be treated as a parsing error.

**Rationale**: In Iran, there is nothing you can buy for under 1000 tomans (≈ 1 cent). This constraint eliminates a class of parsing errors.

### Decision 4: The scenario file itself is the deliverable

**Choice**: The test scenario file is a standalone artifact, not embedded in the spec or design. The spec describes what it must contain; the file is the implementation.

**Rationale**: Keeps the spec readable and the test file usable independently.

## Risks / Trade-offs

- **[Risk] Price anchoring table becomes outdated** → The table is in the prompt, which is a configuration string, not hard-coded. It can be updated without code changes.
- **[Risk] LLM may still hallucinate amounts despite anchoring** → The anchoring reduces but doesn't eliminate errors. The confirmation step (existing spec) acts as a safety net — the user sees the interpreted amount before the transaction is persisted.
- **[Risk] Accent variations may be too diverse to cover exhaustively** → The scenario file covers representative patterns. The LLM's general Persian understanding handles most variations; the scenarios validate that the most common ones work.
- **[Trade-off] Manual testing only** → The file is designed for manual QA. Automated execution would require a test harness that simulates LLM calls, which is out of scope for this change.
