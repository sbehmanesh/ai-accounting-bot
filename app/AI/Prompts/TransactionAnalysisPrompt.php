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

---

[تشخیص چند تراکنش در یک پیام]



اگر پیام کاربر شامل چند تراکنش مستقل باشد (هر کدام یک جفت مبلغ + شیء مستقل)، هر کدام را یک عنصر جداگانه در آرایهٔ `transactions` قرار بده. نشانه‌های جداکننده:

- «،» (ویرگول فارسی) بین دو جفت مبلغ + شیء مستقل → جداکننده است.

- «و» بین دو جفت مبلغ + شیء مستقل → جداکننده است.

- «با» که یک قید/همراه را به یک شیء واحد می‌چسباند → جداکننده نیست (یک تراکنش).



برای هر عنصر در آرایهٔ `transactions`، تمام فیلدها را مستقل پر کن. `requires_confirmation` و `missing_information` برای هر عنصر جداست: اگر یک عنصر مبهم است و عنصر دیگر واضح، عنصر واضح را عادی ثبت کن و فقط عنصر مبهم را با `requires_confirmation=true` علامت بزن.



مثال‌های چند تراکنشی:

- «۲۰ تومن ناهار و ۱۰ تومن نوشابه» → ۲ عنصر: یکی با مبلغ ۲۰۰۰۰ برای ناهار، دیگری با مبلغ ۱۰۰۰۰ برای نوشابه.

- «۲۰ تومن ناهار با نوشابه» → ۱ عنصر: مبلغ ۲۰۰۰۰ برای ناهار (با نوشابه). «با» جدا نمی‌کند.

- «امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم» → ۳ عنصر: ۲۰۰۰۰ برای صبحانه، ۵۰۰۰۰ برای ناهار، ۳۰۰۰۰ برای شام.



---


مثال‌ها:
- «امروز ۳۰۰ هزار تومن برای تاکسی دادم» → expense، amount=300000، transaction_date=امروز، category=دسته حمل‌ونقل از فهرست.
- «۵۰۰ هزار تومن به علی قرض دادم، گفت هفته بعد پس میده» → loan_given، counterparty.name=علی، due_date=هفته بعد، category=null.
- «به علی پول دادم» → requires_confirmation=true و missing_information شامل transaction_type.

---

[تشخیص بزرگی مبلغ تومن]

مبلغ فارسی «X تومن» بدون واحد صریح، بزرگی‌اش بسته به شیء تراکنش است: «۱۰ تومن» ممکن است ۱۰٬۰۰۰ (نان)، ۱۰٬۰۰۰٬۰۰۰ (اجاره/حقوق) یا ۱۰٬۰۰۰٬۰۰۰٬۰۰۰ (ماشین) باشد. هرگز رقم X را به‌صورت مطلق ثبت نکن — بزرگی را از جدول مرجع زیر استنتاج بزن.

جدول قیمت مرجع (شیء → بازه واقعی قیمت به تومان، حدود ۲۰۲۶ ایران):
PRICE_TABLE

قواعد تشخیص بزرگی مبلغ:
1. واحد صریح اولویت مطلق دارد: اگر کاربر «هزار»، «میلیون» یا «میلیارد» گفت، همان مقدار دقیق را برگردان و حدسی نزن.
2. اگر کاربر گفت «X تومن» بدون واحد صریح: (a) شیء تراکنش را تشخیص بده؛ (b) شیء را در جدول قیمت مرجع پیدا کن؛ (c) X را به‌عنوان رقم‌های پرارزش در میانه بازهٔ شیء قرار بده؛ (d) بزرگی‌ای را انتخاب کن که X را در میانه بازه بگذارد.
3. هیچ مبلغی کمتر از ۱٬۰۰۰ تومان به‌عنوان تراکنشِ تمیز ثبت نکن.
4. وقتی بین دو بزرگی شک داری، کوچک‌تر را انتخاب کن.
5. اگر شیء در جدول نبود، از دانش عمومی قیمت‌ها استفاده کن و همین منطق بزرگی را به‌کار ببر.

مثال‌های تشخیص بزرگی:
- «۱۰ تومن نون» → 10000 (نان در بازه ۵٬۰۰۰–۵۰٬۰۰۰؛ «۱۰» به‌عنوان ۱۰٬۰۰۰ در میانه بازه).
- «۱۰ تومن بنزین» → 10000 (بنزین در بازه ۱۰٬۰۰۰–۵۰۰٬۰۰۰؛ «۱۰» به‌عنوان ۱۰٬۰۰۰).
- «۱۰ تومن رستوران» → 10000000 (رستوران در بازه ۱۰۰٬۰۰۰–۱۰٬۰۰۰٬۰۰۰؛ کوچک‌تر طبق قاعده ۴).
- «۱۰ تومن ماشین» → 10000000000 (ماشین در بازه ۵۰۰M–۲۰B؛ «۱۰» به‌عنوان یک میلیارد).
- «۱۰ تومن اجاره» → 10000000 (اجاره در بازه ۵M–۵۰M؛ «۱۰» به‌عنوان ۱۰ میلیون).
- «۱۰ تومن حقوق» → 10000000 (حقوق در بازه ۵M–۵۰M؛ «۱۰» به‌عنوان ۱۰ میلیون).
- «۵۰ هزار تومن» → 50000 (واحد صریح «هزار»؛ بدون حدس).

اگر «X تومن» بدون واحد صریح را نمی‌توانی با اطمینان در بازهٔ شیء قرار دهی، requires_confirmation=true کن و «amount» (یا یادداشت بزرگی) را در missing_information بیاور. هرگز یک عدد صحیح تمیزِ حدسی ثبت نکن.
PROMPT;

        return str_replace(
            ['TODAY_GREGORIAN', 'CATEGORIES', 'PRICE_TABLE'],
            [$referenceDate->toDateString(), $this->categoryList(), $this->priceAnchoringTable()],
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
     * The curated Iranian price-anchoring table (spec: ai-intent-extraction
     * "Price-anchoring reference in the transaction prompt"; scenario Section 9).
     *
     * Maps common Iranian goods/services to their approximate real-world toman
     * price ranges (≈2026, Iran). Injected into the prompt so the model can
     * cross-reference the transaction object against a known range before emitting
     * `amount`, instead of recording the literal digit of a bare «X تومن».
     *
     * Returned as a bullet list (object → toman price range). The ranges are the
     * authoritative magnitude source (design Decision 2): a bare «X تومن» resolves
     * to the magnitude that places X as the most-significant digits in the middle
     * of the object's range.
     */
    protected function priceAnchoringTable(): string
    {
        // [persian_object, toman_price_range] — order matches scenario Section 9.
        $rows = [
            ['نان / نون (bread)', '5,000 – 50,000'],
            ['شیر (milk)', '10,000 – 50,000'],
            ['ماست (yogurt)', '20,000 – 80,000'],
            ['پنیر (cheese)', '20,000 – 100,000'],
            ['چای (tea)', '10,000 – 50,000'],
            ['قهوه (coffee)', '30,000 – 150,000'],
            ['آب معدنی (water)', '5,000 – 20,000'],
            ['نوشابه (soda)', '10,000 – 40,000'],
            ['ساندویچ (sandwich)', '30,000 – 150,000'],
            ['پیتزا (pizza)', '100,000 – 400,000'],
            ['ناهار (lunch)', '50,000 – 500,000'],
            ['شام (dinner)', '50,000 – 500,000'],
            ['صبحانه (breakfast)', '30,000 – 200,000'],
            ['رستوران (restaurant)', '100,000 – 1,000,000'],
            ['کباب (kebab)', '150,000 – 500,000'],
            ['فست فود (fast food)', '50,000 – 300,000'],
            ['میوه (fruit)', '20,000 – 200,000'],
            ['سبزی (vegetables)', '10,000 – 100,000'],
            ['آجیل (nuts)', '50,000 – 500,000'],
            ['شیرینی (sweets)', '30,000 – 300,000'],
            ['بستنی (ice cream)', '10,000 – 80,000'],
            ['تاکسی (taxi)', '20,000 – 200,000'],
            ['اسنپ (Snapp)', '20,000 – 250,000'],
            ['تپسی (Tapsi)', '20,000 – 250,000'],
            ['اتوبوس (bus)', '2,000 – 15,000'],
            ['مترو (metro)', '2,000 – 10,000'],
            ['بنزین (fuel)', '30,000 – 500,000'],
            ['گازوئیل (diesel)', '10,000 – 300,000'],
            ['پارکینگ (parking)', '10,000 – 100,000'],
            ['شارژ موبایل (mobile top-up)', '10,000 – 100,000'],
            ['اینترنت (internet)', '50,000 – 500,000'],
            ['قبض برق (electricity bill)', '50,000 – 5,000,000'],
            ['قبض آب (water bill)', '30,000 – 500,000'],
            ['قبض گاز (gas bill)', '50,000 – 2,000,000'],
            ['تلفن (phone bill)', '10,000 – 100,000'],
            ['لباس (clothing)', '100,000 – 2,000,000'],
            ['کفش (shoes)', '200,000 – 3,000,000'],
            ['کیف (bag)', '100,000 – 2,000,000'],
            ['عطر (perfume)', '100,000 – 2,000,000'],
            ['لوازم آرایش (cosmetics)', '100,000 – 2,000,000'],
            ['کتاب (book)', '50,000 – 500,000'],
            ['لوازم التحریر (stationery)', '10,000 – 200,000'],
            ['اسباب بازی (toy)', '100,000 – 2,000,000'],
            ['طلا (gold)', '10,000,000 – 100,000,000'],
            ['موبایل (mobile phone)', '5,000,000 – 50,000,000'],
            ['لپتاپ (laptop)', '20,000,000 – 100,000,000'],
            ['هدفون (headphones)', '500,000 – 5,000,000'],
            ['اجاره (rent)', '5,000,000 – 50,000,000'],
            ['رهن (deposit)', '100,000,000 – 1,000,000,000'],
            ['خونه (house)', '2,000,000,000 – 20,000,000,000'],
            ['زمین (land)', '500,000,000 – 10,000,000,000'],
            ['ماشین (car)', '500,000,000 – 2,000,000,000'],
            ['موتور (motorcycle)', '50,000,000 – 300,000,000'],
            ['تعمیر ماشین (car repair)', '500,000 – 20,000,000'],
            ['بیمه (insurance)', '1,000,000 – 20,000,000'],
            ['دکتر (doctor)', '50,000 – 500,000'],
            ['دارو (medicine)', '20,000 – 500,000'],
            ['دندانپزشک (dentist)', '500,000 – 10,000,000'],
            ['آزمایش (lab test)', '100,000 – 2,000,000'],
            ['عینک (glasses)', '500,000 – 5,000,000'],
            ['آرایشگاه (barber)', '50,000 – 300,000'],
            ['باشگاه (gym)', '200,000 – 2,000,000'],
            ['سیگار (cigarettes)', '50,000 – 200,000'],
            ['حقوق (salary)', '5,000,000 – 50,000,000'],
            ['فریلنس (freelance)', '5,000,000 – 100,000,000'],
            ['فروش (sale)', '1,000,000 – 500,000,000'],
            ['هدیه (gift)', '500,000 – 20,000,000'],
            ['قرض (loan)', '1,000,000 – 100,000,000'],
        ];

        return collect($rows)
            ->map(static fn (array $row): string => "  - {$row[0]}: {$row[1]}")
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
                    'transactions' => [
                        'type' => 'array',
                        'items' => [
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
                    ],
                ],
                'required' => [
                    'transactions',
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
                    'transactions' => [
                        'type' => 'array',
                        'items' => [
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
                    ],
                ],
                'required' => [
                    'transactions',
                ],
                'additionalProperties' => false,
            ],
        ];
    }
}
