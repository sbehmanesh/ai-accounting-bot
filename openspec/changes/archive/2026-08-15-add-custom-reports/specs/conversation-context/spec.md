## ADDED Requirements

### Requirement: Report request supersedes pending interaction

A message classified as a report request SHALL supersede any active pending interaction (clarification, confirmation, or edit) the same way a new standalone turn does. The pending interaction SHALL be cleared before report extraction runs, so a stale pending state does not capture the report request or its follow-ups.

#### Scenario: Report request while an edit is active

- **WHEN** a user is in the middle of an edit interaction and sends a message classified as a report request
- **THEN** the system clears the edit interaction and routes the message to report extraction instead of treating it as the edit answer

### Requirement: Conversation context for report refinement

The report-extraction stage SHALL receive conversation context so a follow-up message can refine a previous report request (e.g. narrowing the period or adding a filter) rather than being treated as an unrelated new request.

#### Scenario: Follow-up narrows a report

- **WHEN** the user first sends "این ماه چقدر خرج کردم؟" and then sends "فقط خوراک رو"
- **THEN** the second message is evaluated against the prior report request and the system applies the food-category filter on top of the month period
