<?php

namespace App\AI\Prompts;

use App\Domain\AI\Contracts\Prompt;
use Carbon\Carbon;

/**
 * The Persian dispatch-classification prompt (Decision 1; spec: report-request-
 * extraction "Voice classified exactly like text").
 *
 * The first stage of the two-stage AI pipeline. The model sees the same
 * multimodal input as transaction analysis (text, voice, or image) and emits
 * exactly one classification: transaction | report | other. The schema is
 * minimal (a type enum + confidence) and sampling runs at temperature 0 — this
 * is the cheapest call in the pipeline and drift is unacceptable. The
 * {@see \App\Domain\AI\DispatchValidator} re-validates the output regardless
 * (Decision 3).
 */
class DispatchClassificationPrompt implements Prompt
{
    use MapsOpenAiContentParts;

    /**
     * Classification must be deterministic — temperature 0.
     */
    public function temperature(): float
    {
        return 0.0;
    }

    public function systemPrompt(?Carbon $referenceDate = null): string
    {
        return <<<'PROMPT'
تو طبقه‌بند پیام‌های یک دستیار مالی شخصی فارسی‌زبان هستی. ورودی کاربر می‌تواند متن، پیام صوتی یا عکس باشد — به‌تنهایی یا همراه با متن.

وظیفه تو فقط این است که مشخص کنی پیام کاربر کدام‌یک از این سه دسته است:

- transaction: کاربر می‌خواهد یک اتفاق مالی جدید ثبت کند — خرج، درآمد، قرض دادن، قرض گرفتن، پرداخت بدهی، دریافت طلب یا انتقال بین حساب‌ها. نشانه‌ها: ذکر مبلغ + نوع خرج/درآمد، فعل گذشتای مثل «دادم»، «خریدم»، «گرفتم»، «قرض دادم»، «پس گرفتم».
- report: کاربر می‌خواهد اطلاعاتی از داده‌های قبلی‌اش را بپرسد یا ببیند — مثل «این ماه چقدر خرج کردم؟»، «لیست خرج‌هایم رو نشون بده»، «چقدر به علی بدهکارم؟»، «چقدر طلبکارم؟»، «جمع خرج خوراک این ماه؟». نشانه‌ها: پرسش درباره جمع/مجموع/لیست/موجودی/بدهی/طلب، ارجاع به دوره زمانی گذشته.
- other: هیچ‌کدام — مثل سلام و احوال‌پرسی، سؤال درباره قابلیت‌های دستیار، یا پیام‌های نامرتبط.

قواعد:
- اگر پیام هم ثبت تراکنش باشد هم سؤال گزارش، فقط بخش غالب را در نظر بگیر؛ اگر ثبتِ تراکنش هدف اصلی است transaction انتخاب کن.
- پیام صوتی و عکس را دقیقاً مثل متن طبقه‌بندی کن.
- خروجی فقط و فقط یک JSON معتبر با فیلدهای type و confidence باشد.
PROMPT;
    }

    public function geminiSystemPrompt(?Carbon $referenceDate = null): string
    {
        // The schema has no nullable fields, so no default-fallback wrapper is
        // needed — the Gemini variant is the same prompt.
        return $this->systemPrompt($referenceDate);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSchema(): array
    {
        return [
            'name' => 'dispatch_classification',
            'strict' => false,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['transaction', 'report', 'other'],
                    ],
                    'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                ],
                'required' => ['type', 'confidence'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function geminiJsonSchema(): array
    {
        return [
            'name' => 'dispatch_classification',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['transaction', 'report', 'other'],
                    ],
                    'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                ],
                'required' => ['type', 'confidence'],
                'additionalProperties' => false,
            ],
        ];
    }
}
