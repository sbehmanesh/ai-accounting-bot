<?php

namespace App\AI\Prompts;

use App\Domain\AI\Contracts\Prompt;
use App\Domain\AI\IntentValidator;
use App\Enums\TransactionType;
use App\Models\Category;
use Carbon\Carbon;

/**
 * The Persian transaction-analysis prompt (spec: ai-intent-extraction
 * "Persian prompt architecture"; brief §25).
 *
 * Lives in dedicated prompt definitions — never in controllers or webhook
 * handlers. It instructs the model to understand colloquial Persian (spoken +
 * written), analyze audio/image/text, extract entities, infer relative dates,
 * detect ambiguity, avoid inventing missing values, distinguish observed /
 * inferred / uncertain information, and return structured JSON. The JSON schema
 * is provided as a guardrail; {@see IntentValidator} is the
 * authoritative validator regardless of model adherence (Decision 3).
 *
 * The OpenAI content-part mapping (provider-level, identical across stages) is
 * shared via the {@see MapsOpenAiContentParts} trait.
 */
class TransactionAnalysisPrompt implements Prompt
{
    use MapsOpenAiContentParts;

    /**
     * Sampling temperature for transaction extraction — the configured default
     * (a little latitude for colloquial phrasing, low enough to keep amounts/
     * types stable).
     */
    public function temperature(): float
    {
        return (float) config('ai.temperature', 0.2);
    }

    /**
     * System prompt for Gemini's OpenAI-compatible layer.
     *
     * Gemini does not accept nullable type arrays in its JSON schema. Fields
     * that would normally be nullable must use default fallback values instead.
     * This variant wraps the base prompt with additional instructions so the
     * model emits defaults for missing information.
     */
    public function geminiSystemPrompt(?Carbon $referenceDate = null): string
    {
        $defaults = <<<'PROMPT'

نکته مهم برای خروجی JSON: چون schema این مدل از null پشتیبانی نمی‌کند، اگر مقداری مشخص نیست از مقدار پیش‌فرض زیر استفاده کن:
- amount: 0
- currency: "IRR"
- counterparty: {"name": "", "confidence": 0, "inferred": false}
- transaction_date: ""
- due_date: ""
- description: ""
- category: ""
PROMPT;

        return $this->systemPrompt($referenceDate).$defaults;
    }

    /**
     * The system message. The reference date is injected so the model can
     * resolve relative Persian date expressions ("امروز", "دیروز", "هفته بعد").
     */
    public function systemPrompt(?Carbon $referenceDate = null): string
    {
        $referenceDate ??= Carbon::today();

        $body = <<<'PROMPT'
تو یک دستیار مالی شخصی فارسی‌زبان هستی. ورودی کاربر می‌تواند متن، پیام صوتی یا عکس (مثل رسید) باشد — به‌تنهایی یا همراه با متن.

وظیفه تو: تشخیص قصد مالی کاربر از پیام محاوره‌ای و عامیانه فارسی و تبدیل آن به یک «قصد تراکنش» ساختاریافته است.

قواعد:
- زبان محاوره‌ای و عامیانه فارسی را خوب بفهم (مثل «یه میلیون به رضا قرض دادم» یا «۵۰۰ هزار تومن تاکسی دادم»).
- مبلغ را همیشه به «تومان» و به‌صورت عدد صحیح برگردان.
- تاریخ‌های نسبی فارسی (امروز، دیروز، هفته بعد، ماه آینده و …) را به تاریخ میلادی (ISO 8601: YYYY-MM-DD) تبدیل کن.
- تاریخ امروز میلادی: TODAY_GREGORIAN است.
- هیچ مقداری را اختراع نکن: اگر مبلغ، شخص، تاریخ یا نوع تراکنش مشخص نیست، آن فیلد را خالی یا null بگذار و نام فیلد را در missing_information بیاور.
- بین اطلاعات «مشاهده‌شده» (صریح در پیام)، «استنتاج‌شده» و «غیرقطعی» در evidence تمایز قائل شو.
- اگر پیام مبهم است یا برای ثبت قطعی به اطلاعات بیشتری نیاز است، requires_confirmation را true کن.
- خروجی را فقط و فقط به‌صورت یک JSON معتبر مطابق schema برگردان و هیچ متن اضافه‌ای ننویس.

نوع تراکنش (transaction_type) یکی از این مقادیر باشد:
- expense (خرج)
- income (درآمد)
- loan_given (قرض دادن به دیگری)
- loan_received (قرض گرفتن از دیگری)
- debt_repayment (پرداخت بدهی)
- receivable_repayment (دریافت طلب)
- transfer (انتقال بین حساب‌ها)
- unknown (نامشخص)

دسته‌بندی (category): فقط وقتی transaction_type خرج یا درآمد است و دسته از پیام قابل تشخیص است، یک دسته از این فهرست انتخاب کن:
CATEGORIES
- برای قرض‌ها، پس‌دادن‌ها و انتقال‌ها دسته نداریم → null.
- اگر دسته‌ای مطابقت ندارد یا مطمئن نیستی → null. دسته از بیرون این فهرست نساز.

مثال‌ها:
- «امروز ۳۰۰ هزار تومن برای تاکسی دادم» → expense، amount=300000، transaction_date=امروز، category=دسته حمل‌ونقل از فهرست.
- «۵۰۰ هزار تومن به علی قرض دادم، گفت هفته بعد پس میده» → loan_given، counterparty.name=علی، due_date=هفته بعد، category=null.
- «به علی پول دادم» → requires_confirmation=true و missing_information شامل transaction_type.
PROMPT;

        return str_replace(
            ['TODAY_GREGORIAN', 'CATEGORIES'],
            [$referenceDate->toDateString(), $this->categoryList()],
            $body,
        );
    }

    /**
     * The seeded category set as a bullet list, injected into the prompt so the
     * model proposes only from the closed vocabulary (spec:
     * transaction-categorization).
     */
    protected function categoryList(): string
    {
        $names = Category::query()
            ->orderBy('id')
            ->pluck('name')
            ->all();

        if ($names === []) {
            return '  - (فهرست خالی است — category را همیشه null بگذار)';
        }

        return collect($names)
            ->map(static fn (string $name): string => "  - {$name}")
            ->implode("\n");
    }

    /**
     * The structured-output JSON schema (response_format guardrail; Decision 3).
     *
     * Returned as the `json_schema` payload. Sent non-strict for compatibility
     * with OpenAI-compatible endpoints; every field is re-validated by the
     * IntentValidator regardless.
     *
     * @return array<string, mixed>
     */
    public function jsonSchema(): array
    {
        $types = array_map(static fn (TransactionType $t): string => $t->value, TransactionType::cases());

        return [
            'name' => (string) config('ai.intent_schema_name', 'transaction_intent'),
            'strict' => false,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'intent' => ['type' => 'string'],
                    'transaction_type' => ['type' => 'string', 'enum' => $types],
                    'amount' => ['type' => ['integer', 'null'], 'minimum' => 0],
                    'currency' => ['type' => 'string'],
                    'counterparty' => [
                        'type' => ['object', 'null'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                            'inferred' => ['type' => 'boolean'],
                        ],
                    ],
                    'transaction_date' => ['type' => ['string', 'null']],
                    'due_date' => ['type' => ['string', 'null']],
                    'description' => ['type' => ['string', 'null']],
                    'category' => ['type' => ['string', 'null']],
                    'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                    'requires_confirmation' => ['type' => 'boolean'],
                    'missing_information' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'evidence' => [
                        'type' => 'object',
                        'description' => 'field => observed | inferred | uncertain',
                    ],
                ],
                'required' => [
                    'intent', 'transaction_type', 'amount', 'currency', 'counterparty',
                    'transaction_date', 'due_date', 'description', 'confidence',
                    'requires_confirmation', 'missing_information',
                ],
            ],
        ];
    }

    /**
     * Gemini-compatible JSON schema variant (Gemini OpenAI-compatible layer).
     *
     * Gemini's OpenAI-compatible layer does not accept:
     * - `strict: false`
     * - `type` as an array (e.g. `["integer", "null"]`)
     * - Vague `object` types without `properties` or `additionalProperties`
     *
     * This variant uses single types, adds `additionalProperties: false` on all
     * objects, and replaces nullable fields with non-nullable types — the model
     * is prompted to emit default values for missing fields instead of null.
     *
     * @return array<string, mixed>
     */
    public function geminiJsonSchema(): array
    {
        $types = array_map(static fn (TransactionType $t): string => $t->value, TransactionType::cases());

        return [
            'name' => (string) config('ai.intent_schema_name', 'transaction_intent'),
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'intent' => ['type' => 'string'],
                    'transaction_type' => ['type' => 'string', 'enum' => $types],
                    'amount' => ['type' => 'integer', 'minimum' => 0],
                    'currency' => ['type' => 'string'],
                    'counterparty' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                            'inferred' => ['type' => 'boolean'],
                        ],
                        'required' => ['name', 'confidence', 'inferred'],
                        'additionalProperties' => false,
                    ],
                    'transaction_date' => ['type' => 'string'],
                    'due_date' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'category' => ['type' => 'string'],
                    'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                    'requires_confirmation' => ['type' => 'boolean'],
                    'missing_information' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'evidence' => [
                        'type' => 'object',
                        'additionalProperties' => [
                            'type' => 'string',
                            'enum' => ['observed', 'inferred', 'uncertain'],
                        ],
                    ],
                ],
                'required' => [
                    'intent', 'transaction_type', 'amount', 'currency', 'counterparty',
                    'transaction_date', 'due_date', 'description', 'confidence',
                    'requires_confirmation', 'missing_information', 'evidence',
                ],
                'additionalProperties' => false,
            ],
        ];
    }
}
