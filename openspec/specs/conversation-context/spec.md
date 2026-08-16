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
 
 ### Requirement: Persistent conversation state
 The system SHALL persist, per user, a simple conversation state including the conversation and its messages. The state SHALL be scoped to the internal user.
 
 #### Scenario: State survives between messages
 - **WHEN** a user sends a message and later sends a follow-up
 - **THEN** the follow-up can be evaluated against the previously stored conversation state
 
 ### Requirement: Pending interaction association
 When the system asks the user a clarifying or confirmation question, it SHALL record a pending interaction (the question asked and what it is resolving) so the next user message can be matched to it.
 
 #### Scenario: Answering a due-date question
 - **WHEN** the user sends "۵۰۰ هزار تومن به علی قرض دادم" and the bot asks "چه زمانی قرار است پس بدهد؟"
 - **THEN** the system stores the pending interaction, and when the user replies "هفته بعد" it associates the reply with that pending interaction and supplies the due date
 
 ### Requirement: Follow-up resolves to pending context
 The system SHALL, on receiving a new message from a user, check for an active pending interaction and route the message as a response to it before treating it as a new standalone transaction.
 
 #### Scenario: Follow-up resolves
 - **WHEN** the user's next message arrives while a pending interaction is active
 - **THEN** the system resolves the message against that pending interaction rather than starting a fresh extraction from scratch
 
 ### Requirement: Pending state clearing
 The system SHALL clear or advance the pending interaction once it is resolved, cancelled, superseded, or expired, so a stale pending state does not capture unrelated future messages.
 
 #### Scenario: Pending state cleared on resolution
 - **WHEN** a pending interaction is resolved by the user's answer
 - **THEN** the system clears it so subsequent messages are treated as new inputs
 
 #### Scenario: Pending state expired
 - **WHEN** a pending interaction remains unanswered past a configured timeout
 - **THEN** the system expires it and treats the next message as a new conversation turn
 
 ### Requirement: Edit interaction captures the answer
 When the user selects a field to edit on a proposed transaction, the system SHALL record an edit pending interaction (carrying the reference intent and the selected field) so the next user message is routed as the answer to that edit rather than a new transaction. Exactly one pending interaction is active per user; starting the edit supersedes the prior confirmation, and resolving the edit (a valid answer) presents a fresh confirmation. The edit interaction carries the selected field so the system knows which single field to patch from the reply.
 
 #### Scenario: Reply is treated as the edit answer, not a new transaction
 - **WHEN** the user has tapped the "مبلغ" field button and the bot asked for the new amount
 - **THEN** the user's next text or voice message is associated with the edit interaction, the amount is extracted and merged onto the reference intent, and the message is NOT processed as a fresh transaction extraction
 
 ### Requirement: Conversation message history
 The system SHALL store enough of each conversation's messages (role, platform, text summary, timestamps, media reference) to support follow-up resolution and debugging, without retaining raw audio content.
 
 #### Scenario: History retained without raw audio
 - **WHEN** a voice message is processed in a conversation
 - **THEN** the conversation history records that a voice message occurred and references the Media record, but does not store raw audio bytes in the conversation log
 ## Purpose
 
 Keeps just enough persistent conversation state so a follow-up message (for example "هفته بعد" answering "کی پس میده؟") is associated with the pending interaction, without building a complicated agent framework.
 
