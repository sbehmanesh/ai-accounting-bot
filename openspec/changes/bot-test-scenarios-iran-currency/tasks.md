## 1. Create test scenario file

- [x] 1.1 Create `tests/scenarios/` directory if it doesn't exist
- [x] 1.2 Write `tests/scenarios/bot-conversation-scenarios.txt` with all scenario categories:
  - Greeting and chit-chat scenarios
  - Simple expense/income entry scenarios
  - Currency ambiguity scenarios (تومن magnitude disambiguation)
  - Informal Persian and accent variation scenarios
  - Edit and correction scenarios (amount, category, cancel)
  - Multi-transaction session scenarios
  - Long follow-up and report-request scenarios
  - Edge case and boundary scenarios
- [x] 1.3 Include the price anchoring table as a reference section within the test file

## 2. Write currency disambiguation proposal

- [x] 2.1 Add a section in `tests/scenarios/bot-conversation-scenarios.txt` (or a companion `CURRENCY_PROPOSAL.md`) that documents the prompt-engineering approach for تومن disambiguation
- [x] 2.2 Include the real-world price anchoring table with common Iranian goods/services and their approximate price ranges
- [x] 2.3 Document the disambiguation rule: LLM shall use transaction object to infer magnitude from the price table

## 3. Validation

- [x] 3.1 Verify the test scenario file covers all requirements listed in the spec
- [x] 3.2 Verify the price anchoring proposal is actionable (can be copy-pasted into a system prompt)
- [x] 3.3 Run `openspec validate` to ensure all artifacts are consistent
