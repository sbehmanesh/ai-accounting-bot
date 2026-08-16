<?php

namespace App\AI\Prompts;

use App\Domain\AI\Contracts\Prompt;
use Carbon\Carbon;

/**
 * The Persian report-extraction prompt (Decision 1; spec: report-request-
 * extraction).
 *
 * The second stage of the two-stage AI pipeline, run only after the dispatch
 * stage classified the message as `report`. The model sees the same multimodal
 * input and emits a structured {@see \App\DTOs\ReportRequest} shape: a report
 * kind, a period token, and whatever filters were actually present in the
 * message — never fabricated ones. The seeded category set is injected into the
 * prompt so `category` is drawn from a closed vocabulary, and
 * {@see \App\Domain\AI\ReportRequestValidator} re-validates everything
 * regardless (Decision 3) before any query runs.
 */
class ReportAnalysisPrompt implements Prompt
{
    use MapsOpenAiContentParts;

    /**
     * Extraction should stay stable — a low temperature, though not the pure
     * determinism of dispatch (filters can be phrased loosely).
     */
    public function temperature(): float
    {
        return (float) config('ai.temperature', 0.2);
    }

    public function systemPrompt(?Carbon $referenceDate = null): string
    {
        $referenceDate ??= Carbon::today();

        $body = <<<'PROMPT'
تو یک دستیار مالی شخصی فارسی‌زبان هستی. پیام کاربر (متن، صوتی یا عکس) یک درخواست «گزارش» است — کاربر می‌خواهد داده‌های مالی قبلی‌اش را ببیند.

وظیفه تو: تبدیل درخواست گزارش کاربر به یک ساختار JSON با فیلدهای زیر است:

- kind: نوع گزارش، یکی از:
  - transaction_list (لیست تراکنش‌ها — «لیست خرج‌هام رو نشون بده»)
  - transaction_summary (جمع و خلاصه — «این ماه چقدر خرج کردم؟»)
  - debt_details (بدهی و طلب — «چقدر به علی بدهکارم؟»، «چقدر طلبکارم؟»)
- period_token: دوره زمانی، یکی از:
  - today (امروز)، this_week (این هفته)، this_month (این ماه)، last_month (ماه گذشته)، this_year (امسال)
  - custom (بازه مشخص — از/تا را در from/to میلادی YYYY-MM-DD بیاور)
  - none (دوره‌ای ذکر نشده)
- from / to: فقط وقتی period_token=custom است، تاریخ میلادی ISO 8601. تاریخ امروز میلادی: TODAY_GREGORIAN.
- category: دسته‌بندی، فقط اگر کاربر صریحاً ذکر کرد — فقط از این فهرست انتخاب کن:
CATEGORIES
  - اگر دسته‌ای ذکر نشد null بگذار.
- counterparty: نام شخص، فقط اگر کاربر صریحاً شخصی را نام برد (مثل «علی»). ذکر نشد → null. اگر نام مبهم یا غیرقطعی است null بگذار.
- amount: فیلتر مبلغ، فقط اگر کاربر ذکر کرد: {"op": "over"|"under"|"range", "min": عدد, "max": عدد} — مبلغ به تومان و عدد صحیح. over فقط min دارد، under فقط max، range هر دو. ذکر نشد → null.
 - limit: تعداد نتایج، فقط وقتی کاربر صریحاً یک عدد گفته (مثل «۵ تا»، «۱۰ تراکنش»). عدد صحیح مثبت. ذکر نشد → null.

قواعد مهم:
- هیچ فیلتری را که در پیام نیست اختراع نکن — مقدارش null بماند.
- اگر دوره زمانی ذکر نشد period_token=none.
 - عبارت «آخرین N تراکنش» یا «N خرج اخیر» یعنی kind: transaction_list, limit: N, period_token: none.
- اگر هم دوره ذکر شده هم تاریخ دقیق، از period_token استفاده کن.
- در ادامه گفت‌وگو، اگر پیام جدید فقط بخشی از درخواست قبلی را دقیق‌تر می‌کند (مثل «فقط خوراک رو»)، همان فیلتر جدید را استخراج کن و بقیه را null بگذار — ادغام در خارج انجام می‌شود.
- خروجی فقط و فقط یک JSON معتبر مطابق schema باشد.
PROMPT;

        return str_replace(
            ['TODAY_GREGORIAN', 'CATEGORIES'],
            [$referenceDate->toDateString(), $this->categoryList()],
            $body,
        );
    }

    public function geminiSystemPrompt(?Carbon $referenceDate = null): string
    {
        // Gemini's schema rejects nullable types, so the model is told to emit
        // explicit defaults instead of null for absent filters.
        $defaults = <<<'PROMPT'

نکته مهم برای خروجی JSON: چون schema این مدل از null پشتیبانی نمی‌کند، اگر مقداری مشخص نیست از مقدار پیش‌فرض زیر استفاده کن:
- period_token: "none"
- from: ""
- to: ""
- category: ""
- counterparty: ""
- amount: {"op": "over", "min": 0, "max": 0}
PROMPT;
 - limit: 0

        return $this->systemPrompt($referenceDate).$defaults;
    }

    /**
     * The seeded category set as a bullet list, injected into the prompt so the
     * model proposes only from the closed vocabulary.
     */
    protected function categoryList(): string
    {
        $names = \App\Models\Category::query()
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
     * @return array<string, mixed>
     */
    public function jsonSchema(): array
    {
        return [
            'name' => 'report_request',
            'strict' => false,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['transaction_list', 'transaction_summary', 'debt_details']],
                    'period_token' => ['type' => 'string', 'enum' => ['today', 'this_week', 'this_month', 'last_month', 'this_year', 'custom', 'none']],
                    'from' => ['type' => ['string', 'null']],
                    'to' => ['type' => ['string', 'null']],
                    'category' => ['type' => ['string', 'null']],
                    'counterparty' => ['type' => ['string', 'null']],
                    'amount' => [
                        'type' => ['object', 'null'],
                        'properties' => [
                            'op' => ['type' => 'string', 'enum' => ['over', 'under', 'range']],
                            'min' => ['type' => ['integer', 'null'], 'minimum' => 0],
                            'max' => ['type' => ['integer', 'null'], 'minimum' => 0],
                        ],
                        'required' => ['op'],
                    ],
                    'limit' => ['type' => ['integer', 'null'], 'minimum' => 1],
                ],
                'required' => ['kind', 'period_token'],
            ],
        ];
    }

    /**
     * Gemini-compatible variant: single types (no nullable arrays), strict
     * object shapes with additionalProperties: false. The model is prompted to
     * emit default values instead of nulls.
     *
     * @return array<string, mixed>
     */
    public function geminiJsonSchema(): array
    {
        return [
            'name' => 'report_request',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['transaction_list', 'transaction_summary', 'debt_details']],
                    'period_token' => ['type' => 'string', 'enum' => ['today', 'this_week', 'this_month', 'last_month', 'this_year', 'custom', 'none']],
                    'from' => ['type' => 'string'],
                    'to' => ['type' => 'string'],
                    'category' => ['type' => 'string'],
                    'counterparty' => ['type' => 'string'],
                    'amount' => [
                        'type' => 'object',
                        'properties' => [
                            'op' => ['type' => 'string', 'enum' => ['over', 'under', 'range']],
                            'min' => ['type' => 'integer', 'minimum' => 0],
                            'max' => ['type' => 'integer', 'minimum' => 0],
                        ],
                        'required' => ['op', 'min', 'max'],
                        'additionalProperties' => false,
                    ],
                    'limit' => ['type' => 'integer', 'minimum' => 0],
                ],
                'required' => ['kind', 'period_token', 'from', 'to', 'category', 'counterparty', 'amount', 'limit'],
                'additionalProperties' => false,
            ],
        ];
    }
}
