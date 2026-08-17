## Why

The AI accounting bot must understand informal Persian text conversations about money, but Iranian currency has a unique colloquial ambiguity: users say "10 تومن" to mean 10,000 tomans (ریال 100,000), 100,000 tomans, or even 10 million tomans depending on context and the speaker's generation. Without a comprehensive test scenario file that captures these ambiguities along with edit/follow-up/conversational quirks, the bot will either misinterpret transactions or require costly trial-and-error tuning. This change delivers a single test-scenario document covering all realistic user interactions and a companion proposal for LLM prompt disambiguation using real-world price anchoring.

## What Changes

- New file `tests/scenarios/bot-conversation-scenarios.txt` with comprehensive test scenarios covering: greetings, expense/income entry, edits, follow-ups, multi-transaction sessions, informal Persian, accent variations, and currency ambiguity edge cases
- Proposal document for fixing the "تومن" ambiguity via prompt engineering — injecting real-world Iranian price examples into the LLM prompt so the model can guess the correct magnitude based on the transaction object (e.g., "taxi" ≈ thousands, "car" ≈ millions)
- **No code changes** — this is purely test documentation and a design proposal

## Capabilities

### New Capabilities

- `bot-test-scenarios`: A comprehensive test scenario document covering all realistic user interactions with the LLM-powered accounting bot, including currency ambiguity, informal Persian, accents, edit flows, and long follow-up conversations.

### Modified Capabilities

<!-- No existing specs change — this adds test documentation and a prompt-design proposal, not behavioral changes -->

## Impact

- Affected area: LLM prompt design (proposal only), QA/test documentation
- No code, API, or database changes
- The test scenario file lives in `tests/scenarios/` and serves as a manual/automated QA reference
