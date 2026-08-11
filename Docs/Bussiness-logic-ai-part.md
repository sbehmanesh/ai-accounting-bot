# Laravel MVP Implementation Task — AI-Powered Personal Finance Assistant

You are an expert Laravel/PHP software engineer.

Build a production-quality MVP for a personal finance assistant that works with **Telegram and Bale bots**.

The application must be designed around a **multimodal AI architecture using Google Gemini**.

Gemini will be used for:

1. Text understanding
2. Voice/audio understanding
3. Image understanding
4. Transaction extraction and reasoning from text, voice, and images

Do NOT introduce a separate STT pipeline for voice in the MVP.

The preferred flow is:

```text
Text message ──────────────┐
                           │
Voice message ─────────────┤
                           ▼
                      Gemini Multimodal
                           │
Image ────────────────────┤
                           ▼
                  Structured Intent
                           │
                           ▼
                  Laravel Business Logic
                           │
                           ▼
                       Database
```

The AI must understand the user's input and produce structured data. Laravel must remain the source of truth for validation, authorization, business rules, calculations, and persistence.

---

# 1. Important Scope

This task is primarily about building the **Laravel application foundation and bot/AI infrastructure**.

Implement the architecture so that the actual finance business logic can be extended cleanly.

The initial MVP should support the infrastructure required for:

* Telegram bot
* Bale bot
* Shared user identity between Telegram and Bale
* Text messages
* Voice messages
* Image messages
* Gemini multimodal processing
* Structured AI responses
* Transaction intent extraction
* Conversation/context handling
* Persistent users and messaging identities

Do not build a Mini App.

Use normal Telegram/Bale bot interactions with:

* Reply Keyboard
* Inline Keyboard

Do not implement the complete financial feature set yet unless required to demonstrate the architecture.

---

# 2. Technology Stack

Use:

* PHP 8.3+
* Laravel 11+
* MySQL
* Redis where useful
* Laravel Queue
* Laravel HTTP Client
* PHPUnit/Pest for tests
* Laravel native features whenever practical

Avoid unnecessary third-party packages.

Prefer Laravel's built-in HTTP client:

```php
Illuminate\Support\Facades\Http
```

for external API communication.

Do NOT add an unnecessary Gemini SDK if the API can be implemented cleanly through Laravel's HTTP client.

The code must be clean, typed, testable, and maintainable.

---

# 3. Architecture

Use a modular architecture.

Suggested structure:

```text
app/
├── Domain/
│   ├── User/
│   ├── Messaging/
│   ├── AI/
│   └── Finance/
│
├── Services/
│
├── Actions/
│
├── DTOs/
│
├── Jobs/
│
├── Models/
│
├── Http/
│
└── Providers/
```

Do not blindly follow this exact structure if Laravel's conventions provide a better solution.

The important requirement is separation of concerns.

---

# 4. AI Abstraction

Do NOT couple the entire application directly to Gemini.

Create an AI abstraction.

For example:

```php
interface MultimodalAI
{
    public function analyze(
        AIRequest $request
    ): AIResponse;
}
```

Then implement:

```php
GeminiMultimodalAI
```

The business logic should depend on the interface rather than directly on Gemini.

Example conceptual flow:

```text
TransactionInput
       ↓
MultimodalAI
       ↓
AIResponse
       ↓
TransactionIntent
       ↓
Business Logic
```

This allows another provider/model to be introduced later without rewriting the application.

---

# 5. Gemini Integration

Implement Gemini integration using Laravel HTTP Client.

The Gemini integration must support:

### Text

```text
text → Gemini → structured response
```

### Voice

```text
audio → Gemini → structured response
```

### Image

```text
image → Gemini → structured response
```

### Multimodal

The implementation must also support combinations such as:

```text
image + text
```

and:

```text
audio + text
```

Design the request DTO so additional media types can be added later.

Do not hard-code the system around only voice.

---

# 6. Structured Output

The AI must return structured JSON rather than free-form prose whenever it is performing transaction analysis.

For example:

```json
{
    "intent": "create_transaction",
    "transaction_type": "loan_given",
    "amount": 500000,
    "currency": "IRR",
    "counterparty": {
        "name": "علی",
        "confidence": 0.95
    },
    "transaction_date": "2026-08-10",
    "due_date": "2026-08-31",
    "description": null,
    "confidence": 0.94,
    "requires_confirmation": false
}
```

The exact schema should be implemented as DTOs/value objects rather than passing arbitrary arrays throughout the application.

Validate every AI response before business logic uses it.

Never trust AI output.

---

# 7. Transaction Intent

Create an extensible transaction intent system.

Initially support concepts such as:

```text
expense
income
loan_given
loan_received
debt_repayment
receivable_repayment
transfer
unknown
```

The system must be designed so additional transaction types can be added later.

The AI should be able to understand natural Persian language.

Examples:

### Expense

> امروز ۳۰۰ هزار تومن برای تاکسی دادم

Expected semantic interpretation:

```text
type = expense
amount = 300000
category = transportation
date = today
```

### Loan given

> امروز ۵۰۰ هزار تومن به علی قرض دادم

Expected:

```text
type = loan_given
amount = 500000
person = علی
```

### Loan received

> رضا ۲ میلیون بهم قرض داد

Expected:

```text
type = loan_received
amount = 2000000
person = رضا
```

### Due date

> ۵۰۰ هزار تومن به علی قرض دادم، گفت هفته بعد پس میده

The AI should extract:

```text
loan_given
amount = 500000
person = علی
due_date = appropriate date
```

---

# 8. Important AI Rule

The AI is NOT the source of truth.

AI performs:

* speech understanding
* image understanding
* intent detection
* entity extraction
* semantic reasoning
* date interpretation
* transaction classification

Laravel performs:

* validation
* authorization
* business rules
* calculations
* database writes
* balance calculations
* debt/receivable calculations
* duplicate detection
* transaction consistency

Never allow the AI to directly execute database operations.

---

# 9. Ambiguity Handling

The system must recognize ambiguity.

For example:

> «به علی پول دادم»

The AI should NOT confidently assume that this is a loan.

Possible interpretation:

```text
loan_given
expense
transfer
gift
unknown
```

Therefore the AI should be able to return:

```json
{
    "requires_confirmation": true,
    "confidence": 0.58,
    "missing_information": [
        "transaction_type"
    ]
}
```

Laravel/Bot layer should then ask the user for clarification.

For example:

```text
این مبلغ را به علی قرض دادی یا بابت خرید/هزینه‌ای پرداخت کردی؟
```

Design this mechanism generically.

---

# 10. Conversation Context

Implement a basic conversation/context system.

The system should be able to handle follow-up messages.

Example:

User:

> ۵۰۰ هزار تومن به علی قرض دادم

Bot:

> چه زمانی قرار است پس بدهد؟

User:

> هفته بعد

The second message must be associated with the pending interaction.

Store enough context to support this.

Do not implement an unnecessarily complicated agent framework.

Use a simple persistent conversation state.

---

# 11. Telegram Integration

Implement Telegram Bot API integration.

Requirements:

* Webhook support
* Update parsing
* Text messages
* Voice messages
* Photo messages
* Reply keyboard
* Inline keyboard
* Sending text responses
* Downloading media
* Error handling
* Signature/security considerations where applicable
* Idempotent update processing

Create a clean abstraction:

```php
MessagingPlatform
```

or equivalent.

Do not spread Telegram-specific logic throughout the domain.

---

# 12. Bale Integration

Implement Bale bot integration with the same architectural principles.

Bale-specific API logic must remain isolated.

The application should be able to receive:

* text
* voice
* images

and send:

* text
* reply keyboards
* inline keyboards where supported

Use a common internal message representation.

For example:

```php
IncomingMessage
```

containing concepts such as:

```text
platform
external_user_id
chat_id
message_id
text
media
reply_to_message
```

The domain layer must not care whether the message came from Telegram or Bale.

---

# 13. Unified User Identity

A user may interact through:

```text
Telegram
Bale
```

The same real person must be able to connect both identities to one internal user account.

Suggested conceptual model:

```text
users
    │
    ├── messaging_accounts
    │       ├── telegram
    │       └── bale
    │
    └── transactions
```

Do not identify users solely by Telegram/Bale IDs.

Create a platform-independent internal user ID.

The messaging identity should contain:

```text
platform
external_user_id
username
display_name
metadata
```

Ensure uniqueness per platform.

---

# 14. Media Handling

Create a generic media abstraction.

Support:

```text
audio
image
```

Store media metadata, not necessarily permanent media files.

For example:

```text
media
- id
- user_id
- platform
- type
- mime_type
- size
- duration
- external_file_id
- storage_path
- metadata
```

Design it so Telegram/Bale media can be normalized.

Do not permanently store large media files unless necessary.

Use temporary storage where appropriate.

---

# 15. AI Request Pipeline

Implement something conceptually similar to:

```text
IncomingMessage
      ↓
MessageNormalizer
      ↓
MediaResolver
      ↓
AIRequestBuilder
      ↓
GeminiMultimodalAI
      ↓
AIResponseParser
      ↓
IntentValidator
      ↓
Conversation/Business Logic
```

Keep each step independently testable.

---

# 16. Error Handling

Handle:

* Gemini timeout
* Gemini rate limit
* malformed AI response
* invalid JSON
* unsupported media
* Telegram API errors
* Bale API errors
* media download failure
* duplicate webhook updates
* queue failures

Use Laravel logging and queues where appropriate.

Do not expose internal errors to users.

User-facing messages should be friendly and concise.

---

# 17. Queue Architecture

Do not make expensive AI operations unnecessarily block webhook processing.

The webhook should acknowledge quickly.

Use queues for operations such as:

```text
ProcessIncomingMedia
ProcessAIRequest
```

However, design the UX so that the user receives an appropriate processing state.

For example:

```text
در حال بررسی پیام شما...
```

Do not introduce queues everywhere blindly. Use them where latency and reliability benefit.

---

# 18. Configuration

All secrets and model configuration must be environment-driven.

Example:

```env
GEMINI_API_KEY=
GEMINI_MODEL=
GEMINI_TIMEOUT=
GEMINI_MAX_RETRIES=

TELEGRAM_BOT_TOKEN=
TELEGRAM_WEBHOOK_SECRET=

BALE_BOT_TOKEN=
BALE_WEBHOOK_SECRET=
```

Never hard-code secrets.

Create configuration files such as:

```text
config/ai.php
config/messaging.php
```

---

# 19. Observability

Log important AI operations without logging sensitive user data unnecessarily.

Record things such as:

```text
provider
model
request type
latency
success/failure
token usage if available
estimated cost if available
```

Create a mechanism for measuring:

```text
AI request latency
AI failures
AI input/output usage
```

This will be important for comparing multimodal Gemini against a future STT + LLM architecture.

Do NOT log raw voice/audio contents.

---

# 20. Security

Implement:

* webhook authentication/security where supported
* rate limiting
* input validation
* authorization
* secret management
* safe media handling
* file size limits
* MIME validation
* protection against malicious uploads
* protection against prompt injection through images/text where applicable

Treat all AI output as untrusted input.

---

# 21. Database

Create migrations for at least:

```text
users
messaging_accounts
conversations
conversation_messages
media
ai_requests
```

Create the necessary indexes and unique constraints.

Use foreign keys appropriately.

Avoid premature over-engineering.

---

# 22. Testing

Testing is mandatory.

Use automated tests for:

### Messaging

* Telegram update parsing
* Bale update parsing
* user identity resolution
* duplicate update handling

### AI

Mock Gemini API.

Test:

* successful response
* malformed response
* timeout
* rate limit
* invalid structured output
* ambiguous transaction

### Transaction extraction

Test Persian examples such as:

```text
امروز ۵۰۰ هزار تومن به علی قرض دادم

رضا ۲ میلیون بهم قرض داد

دیروز ۳۰۰ هزار تومن برای تاکسی دادم

به علی پول دادم

۵۰۰ تومن به علی دادم گفت هفته بعد پس میده
```

### Conversation

Test multi-message flows:

```text
User → ۵۰۰ هزار تومن به علی قرض دادم
Bot  → کی پس میده؟
User → هفته بعد
```

Ensure the pending context is correctly resolved.

---

# 23. API Design

Keep external platform integrations isolated.

Suggested endpoints:

```text
POST /webhooks/telegram
POST /webhooks/bale
```

Do not create unnecessary public APIs for the MVP.

---

# 24. Code Quality Rules

Follow:

* SOLID
* dependency inversion
* strict typing
* DTOs for structured data
* small services
* single responsibility
* meaningful names
* Laravel conventions
* PSR standards

Avoid:

* God classes
* massive controllers
* business logic inside controllers
* business logic inside webhook handlers
* direct Gemini calls from controllers
* platform-specific logic inside domain classes
* arbitrary arrays everywhere
* unnecessary packages

---

# 25. AI Prompt Architecture

Do not put the entire AI prompt inside controllers.

Create dedicated prompt definitions/classes.

For example:

```text
app/AI/Prompts/TransactionAnalysisPrompt.php
```

The prompt should explicitly instruct Gemini to:

* understand Persian conversational language
* analyze audio/image/text
* identify transaction intent
* extract entities
* infer relative dates
* identify ambiguity
* avoid inventing missing information
* return structured JSON
* provide confidence
* request clarification when necessary

The prompt must distinguish:

```text
observed information
inferred information
uncertain information
```

Never allow the model to silently invent amounts, people, dates, or transaction types.

---

# 26. Image Understanding

The same Gemini multimodal infrastructure must support financial images.

Examples:

User sends a receipt image.

Gemini should be able to extract:

```text
merchant
date
total
currency
items if useful
```

Example:

```json
{
    "intent": "create_transaction",
    "transaction_type": "expense",
    "amount": 1250000,
    "currency": "IRR",
    "merchant": "فروشگاه X",
    "transaction_date": "2026-08-10",
    "confidence": 0.93
}
```

Do not build a separate OCR pipeline for the MVP.

Gemini should perform the multimodal understanding.

---

# 27. Voice Understanding

Voice must be sent directly to Gemini as multimodal input.

Do NOT implement:

```text
Voice → Whisper → Text → Gemini
```

for the MVP.

Implement:

```text
Voice → Gemini → Structured Intent
```

The AI should understand Persian conversational speech, including colloquial expressions.

Examples:

> «امروز یه میلیون به رضا قرض دادم.»

> «دیروز پانصد تومن از علی گرفتم.»

> «این فاکتورو حساب کن.»

> «به نظرت الان چقدر به رضا بدهکارم؟»

The last example demonstrates why the AI layer must be capable of reasoning over the user's existing financial context rather than merely transcribing speech.

---

# 28. Financial Context

Design the AI request pipeline so that later we can provide relevant user financial context to Gemini.

For example:

```text
User voice
+
Relevant existing debts
+
Relevant receivables
+
Recent transactions
+
Conversation context
```

However, do not dump the entire database into the prompt.

Create a context builder:

```php
FinancialContextBuilder
```

that selects only relevant information.

---

# 29. Future Query Examples

The architecture should make it possible to support requests such as:

> «من چقدر به علی بدهکارم؟»

> «رضا چقدر به من بدهکاره؟»

> «آخرین خرجام چی بوده؟»

> «این ماه چقدر خرج کردم؟»

> «بیشترین هزینه‌ام برای چی بوده؟»

The LLM should eventually translate these into readonly sql that only has access to that special user data

keep it simple for this mvp step

---

# 30. Development Process

Work incrementally.

Before writing large amounts of code:

1. Inspect the Laravel project.
2. Understand the existing structure.
3. Identify what already exists.
4. Do not overwrite existing functionality unnecessarily.
5. Propose the architecture internally.
6. Implement migrations/models.
7. Implement messaging abstractions.
8. Implement Telegram.
9. Implement Bale.
10. Implement Gemini abstraction.
11. Implement multimodal media processing.
12. Implement structured AI responses.
13. Implement conversation state.
14. Add tests.
15. Run tests.
16. Fix failures.
17. Run static analysis/linting where available.

Do not stop after creating skeleton files.

The implementation must actually work.

---

# 31. Definition of Done

The MVP foundation is complete when:

* Laravel application runs successfully.
* Database migrations run successfully.
* Telegram webhook works.
* Bale webhook works.
* Telegram and Bale users are normalized into the same internal user system.
* Text messages are processed.
* Voice messages are sent directly to Gemini multimodal.
* Images are sent directly to Gemini multimodal.
* Gemini returns structured transaction intents.
* AI responses are validated.
* Ambiguous transactions can trigger clarification.
* Conversation state works for follow-up messages.
* AI operations are logged with latency/usage metadata.
* Secrets are configuration-driven.
* Queue processing works where appropriate.
* Automated tests cover the critical paths.
* No business logic is implemented inside controllers/webhook handlers.
* Gemini is isolated behind an abstraction.
* The system is ready for implementation of the full finance domain in the next phase.

---

# 32. Important Final Instruction

Do not over-engineer this project.

The goal is a **clean, production-capable MVP foundation**, not an enterprise framework.

Prefer:

```text
simple
explicit
testable
modular
Laravel-native
```

over unnecessary abstractions.

At the end, provide:

1. Architecture summary
2. Files created/modified
3. Database schema summary
4. Environment variables required
5. How to configure Telegram webhook
6. How to configure Bale webhook
7. How to configure Gemini
8. How to run the application
9. How to run tests
10. Known limitations
11. Recommended next implementation step

Most importantly:

**Do not replace the multimodal Gemini architecture with a separate STT pipeline.**

The MVP decision is:

```text
TEXT  ────────┐
VOICE ────────┼──→ GEMINI MULTIMODAL ──→ STRUCTURED INTENT ──→ LARAVEL BUSINESS LOGIC
IMAGE ────────┘
```

Gemini handles multimodal understanding and reasoning.

Laravel remains responsible for deterministic business logic and persistence.
