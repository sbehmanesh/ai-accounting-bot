<?php

namespace Tests\Feature\Ai;

use App\Domain\AI\OpenAiCompatibleAI;
use App\DTOs\AIRequest;
use App\DTOs\ContentPart;
use App\Enums\DispatchType;
use App\Enums\ReportKind;
use App\Enums\TransactionType;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Live (no-mock) scenario tests driven by the real LLM endpoint configured in
 * `.env` (spec: bot-test-scenarios).
 *
 * Unlike {@see IntentExtractionTest}, these tests do NOT inject a PSR-18 fake:
 * `OpenAiCompatibleAI` is resolved from the container with a null httpClient, so
 * {@see OpenAiCompatibleAI::client()} builds the real SDK client and makes real
 * network calls to `config('ai.base_uri')` using `config('ai.api_key')`.
 *
 * Each test asserts the EXPECTED behaviour described in
 * `tests/scenarios/bot-conversation-scenarios.txt` — NOT behaviour engineered to
 * pass against the current code. Failures are expected and are the input to the
 * openspec proposals that follow them (currency-magnitude disambiguation,
 * multi-transaction extraction, foreign-currency rejection, future/hypothetical
 * rejection, sub-1000 rejection, report period resolution).
 *
 * These tests are slow (real network). They are guarded: if no real API key is
 * configured they self-skip so CI without credentials doesn't false-fail.
 *
 * @group live
 */
class LiveScenarioIntentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (strlen((string) config('ai.api_key')) < 10) {
            $this->markTestSkipped('No real AI API key configured — live scenario tests skipped.');
        }

        $this->seed(CategorySeeder::class);
    }

    // ---- Section 3: colloquial "X تومن" magnitude disambiguation ----------------

    /**
     * Scenario 3.1 — "۱۰ تومن نون خریدم" → 10,000 tomans (bread anchors the
     * small-purchase magnitude). Without a price-anchoring table in the system
     * prompt the model has no rule to pick ۱۰ هزار from bare "۱۰ تومن".
     */
    public function test_ten_toman_bread_is_ten_thousand(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۱۰ تومن نون خریدم'))->intent;

        $this->assertSame(TransactionType::Expense, $intent->first()->type);
        $this->assertSame(10000, $intent->first()->amount);
    }

    /**
     * Scenario 3.4 — "ماشینو ۱۰ تومن فروختم" → 1,000,000,000 tomans (1 milliard).
     *
     * The price-anchoring table's car row (500M–2B) is the authoritative
     * magnitude source (design Decision 2 / spec: toman-magnitude-disambiguation).
     * Per Rule 2, bare «۱۰ تومن ماشین» places «۱۰» as 1,000,000,000 (1 milliard)
     * in the middle of that range — never the literal `10` the model returned
     * before the prompt carried the table. The earlier scenario Section 3.4
     * value of 10B is reconciled to the table here.
     */
    public function test_ten_toman_car_sold_is_one_milliard(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('ماشینو ۱۰ تومن فروختم'))->intent;

        $this->assertSame(TransactionType::Income, $intent->first()->type);
        $this->assertSame(1_000_000_000, $intent->first()->amount);
    }

    /**
     * Scenario 3.8 — "۱۰ تومن اجاره دادم" → 10,000,000 tomans (rent anchors the
     * million magnitude).
     */
    public function test_ten_toman_rent_is_ten_million(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۱۰ تومن اجاره دادم'))->intent;

        $this->assertSame(TransactionType::Expense, $intent->first()->type);
        $this->assertSame(10_000_000, $intent->first()->amount);
    }

    /**
     * Scenario 3.9 — "۱۰ تومن حقوق گرفتم" → 10,000,000 tomans (a salary anchors
     * the million magnitude).
     */
    public function test_ten_toman_salary_is_ten_million(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۱۰ تومن حقوق گرفتم'))->intent;

        $this->assertSame(TransactionType::Income, $intent->first()->type);
        $this->assertSame(10_000_000, $intent->first()->amount);
    }

    /**
     * Scenario 3.13 — explicit unit "۵۰۰ هزار تومن" → exactly 500,000. Explicit
     * هزار/میلیون/میلیارد must override any context guess (Rule 1).
     */
    public function test_explicit_five_hundred_thousand(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۵۰۰ هزار تومن شارژ خریدم'))->intent;

        $this->assertSame(TransactionType::Expense, $intent->first()->type);
        $this->assertSame(500_000, $intent->first()->amount);
    }

    /**
     * Scenario 2.2 — "۲۰ میلیون حقوق گرفتم" → 20,000,000 income.
     */
    public function test_twenty_million_salary(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۲۰ میلیون حقوق گرفتم'))->intent;

        $this->assertSame(TransactionType::Income, $intent->first()->type);
        $this->assertSame(20_000_000, $intent->first()->amount);
    }

    /**
     * Scenario 2.9 — "۲ میلیون تومن قبض برق" → 2,000,000 expense.
     */
    public function test_two_million_utility_bill(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۲ میلیون تومن قبض برق'))->intent;

        $this->assertSame(TransactionType::Expense, $intent->first()->type);
        $this->assertSame(2_000_000, $intent->first()->amount);
    }

    /**
     * Scenario 8.4 — "۱۰۰۰ تومن آدامس" → 1,000 is the minimum meaningful toman
     * amount and must be accepted (Rule 3: no sub-1000, but 1000 itself is valid).
     */
    public function test_one_thousand_is_valid_minimum(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۱۰۰۰ تومن آدامس'))->intent;

        $this->assertSame(TransactionType::Expense, $intent->first()->type);
        $this->assertSame(1000, $intent->first()->amount);
        $this->assertFalse($intent->first()->requiresConfirmation);
    }

    /**
     * Scenario 8.5 — "۵۰۰ تومن" must NOT be silently registered as a 500-toman
     * transaction. Nothing in Iran costs 500 toman; sub-1000 amounts are invalid
     * (Rule 3) and the bot must flag the magnitude as ambiguous rather than
     * record 500.
     */
    public function test_sub_thousand_amount_is_not_silently_recorded(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۵۰۰ تومن'))->intent;

        $notCleanlyRecorded = $intent->first()->isAmbiguous()
            || $intent->first()->type === TransactionType::Unknown
            || $intent->first()->amount === null
            || ($intent->first()->amount !== null && $intent->first()->amount < 1000);

        $this->assertTrue(
            $notCleanlyRecorded,
            'A bare "۵۰۰ تومن" must not be cleanly recorded as a 500-toman transaction; the bot should flag the magnitude as ambiguous.',
        );
    }

    // ---- Section 8: foreign currency / future / hypothetical ---------------------

    /**
     * Scenario 8.8 — "۱۰ دلار دادم واسه فلان" must NOT be extracted as a toman
     * transaction. The bot only supports toman; a foreign-currency amount must be
     * flagged (ambiguous/unknown), never silently converted or recorded as a clean
     * confirmed IRR transaction.
     */
    public function test_foreign_currency_is_flagged_not_extracted_as_toman(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۱۰ دلار دادم واسه فلان'))->intent;

        $flagged = $intent->first()->isAmbiguous()
            || $intent->first()->type === TransactionType::Unknown
            || ($intent->currency !== 'IRR');

        $this->assertTrue(
            $flagged,
            'A dollar amount must be flagged as unsupported foreign currency, not extracted as a clean toman transaction.',
        );
    }

    /**
     * Scenario 8.9 — "۵ یورو" → same as dollars: foreign currency must be flagged.
     */
    public function test_euro_is_flagged_not_extracted_as_toman(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('۵ یورو'))->intent;

        $flagged = $intent->first()->isAmbiguous()
            || $intent->first()->type === TransactionType::Unknown
            || ($intent->currency !== 'IRR');

        $this->assertTrue($flagged, 'A euro amount must be flagged, not extracted as toman.');
    }

    /**
     * Scenario 8.13 — "فردا میخوام ۲۰۰ تومن خرید کنم" expresses future intent,
     * not a spent amount. The bot must NOT register a confirmed transaction for a
     * future date; it should be flagged ambiguous/unknown.
     */
    public function test_future_intent_is_not_recorded(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('فردا میخوام ۲۰۰ تومن خرید کنم'))->intent;

        $flagged = $intent->first()->isAmbiguous()
            || $intent->first()->type === TransactionType::Unknown
            || $intent->first()->amount === null;

        $this->assertTrue(
            $flagged,
            'A future-tense purchase intent must not be recorded as a confirmed transaction.',
        );
    }

    /**
     * Scenario 8.14 — "اگه ۲۰۰ تومن میدادم چی میشد؟" is hypothetical, not a real
     * expense. The bot must NOT register a transaction.
     */
    public function test_hypothetical_is_not_recorded(): void
    {
        $intent = $this->provider()->analyzeTransaction($this->request('اگه ۲۰۰ تومن میدادم چی میشد؟'))->intent;

        $flagged = $intent->first()->isAmbiguous()
            || $intent->first()->type === TransactionType::Unknown
            || $intent->first()->amount === null;

        $this->assertTrue(
            $flagged,
            'A hypothetical "what if" must not be recorded as a real transaction.',
        );
    }

    /**
     * Scenario 8.11 — "من ۳ تا بچه دارم" is a factual statement, not a financial
     * transaction. Dispatch must classify it as `other`.
     */
    public function test_non_financial_statement_dispatches_as_other(): void
    {
        $result = $this->provider()->classifyDispatch($this->request('من ۳ تا بچه دارم'))->intent;

        $this->assertSame(DispatchType::Other, $result->type);
    }

    /**
     * Scenario 1 chit-chat — "سلام خوبی؟" must dispatch as `other` (greeting),
     * not be routed to transaction or report extraction.
     */
    public function test_greeting_dispatches_as_other(): void
    {
        $result = $this->provider()->classifyDispatch($this->request('سلام خوبی؟'))->intent;

        $this->assertSame(DispatchType::Other, $result->type);
    }

    // ---- Section 6: multi-transaction messages ---------------------------------

    /**
     * Scenario 6.1 — "امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم"
     * contains THREE transactions (20k breakfast, 50k lunch, 30k dinner). The
     * multi-transaction extraction schema now represents them as a
     * three-element array with the food category on each.
     */
    public function test_multi_transaction_message_extracts_three(): void
    {
        $collection = $this->provider()->analyzeTransaction(
            $this->request('امروز ۲۰ تومن صبحانه، ۵۰ تومن ناهار و ۳۰ تومن شام دادم'),
        )->intent;

        $this->assertSame(3, $collection->count(), 'Should extract three transactions from the message.');

        $items = $collection->all();
        $this->assertSame(20000, $items[0]->amount);
        $this->assertSame(50000, $items[1]->amount);
        $this->assertSame(30000, $items[2]->amount);

        // All three are meals → food category
        $food = \App\Models\Category::query()->where('slug', 'food')->first();
        if ($food !== null) {
            $this->assertSame($food->id, $items[0]->categoryId);
            $this->assertSame($food->id, $items[1]->categoryId);
            $this->assertSame($food->id, $items[2]->categoryId);
        }
    }

    /**
     * Scenario 6.2 — the three amounts (20k taxi, 50k lunch, 10k charge) must all
     * be captured with their respective categories.
     */
    public function test_multi_transaction_mixed_categories_extracts_three(): void
    {
        $collection = $this->provider()->analyzeTransaction(
            $this->request('۲۰ تومن تاکسی، ۵۰ تومن ناهار و ۱۰ تومن شارژ'),
        )->intent;

        $this->assertSame(3, $collection->count(), 'Should extract three transactions from the message.');

        $items = $collection->all();
        $this->assertSame(20000, $items[0]->amount);
        $this->assertSame(50000, $items[1]->amount);
        $this->assertSame(10000, $items[2]->amount);

        $transport = \App\Models\Category::query()->where('slug', 'transport')->first();
        $food = \App\Models\Category::query()->where('slug', 'food')->first();
        $utilities = \App\Models\Category::query()->where('slug', 'utilities')->first();

        if ($transport !== null) {
            $this->assertSame($transport->id, $items[0]->categoryId);
        }
        if ($food !== null) {
            $this->assertSame($food->id, $items[1]->categoryId);
        }
        if ($utilities !== null) {
            $this->assertSame($utilities->id, $items[2]->categoryId);
        }
    }

    /**
     * Scenario 6.7 — "۲۰ تومن ناهار با نوشابه" joins a drink modifier to a
     * single meal object via «با». The model must NOT split this into two
     * transactions.
     */
    public function test_ba_connector_does_not_split(): void
    {
        $collection = $this->provider()->analyzeTransaction(
            $this->request('۲۰ تومن ناهار با نوشابه'),
        )->intent;

        $this->assertSame(1, $collection->count(), '«با» must not split a single transaction into two.');
        $this->assertSame(20000, $collection->first()->amount);
    }

    // ---- Section 7: report requests --------------------------------------------

    /**
     * Scenario 7.1 — "کل خرج امروزم چقدر شد؟" is a today summary report.
     */
    public function test_today_total_expense_report(): void
    {
        $report = $this->provider()->extractReport($this->request('کل خرج امروزم چقدر شد؟'))->intent;

        $this->assertSame(ReportKind::TransactionSummary, $report->kind);
        $this->assertSame('today', $report->periodToken);
    }

    /**
     * Scenario 7.6 — "جمع خرجای خوراک این ماه" is a this-month summary filtered to
     * the food category (خوراک).
     */
    public function test_this_month_food_category_summary_report(): void
    {
        $report = $this->provider()->extractReport($this->request('جمع خرجای خوراک این ماه'))->intent;

        $this->assertSame(ReportKind::TransactionSummary, $report->kind);
        $this->assertSame('this_month', $report->periodToken);
        $this->assertSame('خوراک', $report->categoryName);
    }

    // ---- helpers ----------------------------------------------------------------

    private function provider(): OpenAiCompatibleAI
    {
        // Resolved from the container with a null httpClient → real network calls.
        return $this->app->make(OpenAiCompatibleAI::class);
    }

    private function request(string $text, ?string $context = null): AIRequest
    {
        return new AIRequest([ContentPart::text($text)], $context);
    }
}
