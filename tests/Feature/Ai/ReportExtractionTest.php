<?php

namespace Tests\Feature\Ai;

use App\AI\Prompts\TransactionAnalysisPrompt;
use App\Domain\AI\IntentExtractionException;
use App\Domain\AI\IntentValidator;
use App\Domain\AI\OpenAiCompatibleAI;
use App\Domain\AI\ReportRequestValidator;
use App\DTOs\AIRequest;
use App\DTOs\ContentPart;
use App\Enums\ReportKind;
use App\Models\Category;
use App\Services\JalaliDate;
use Carbon\Carbon;
use Database\Seeders\CategorySeeder;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

/**
 * Report extraction over the OpenAI-compatible provider (spec:
 * report-request-extraction).
 *
 * The model's decoded JSON is re-validated by {@see ReportRequestValidator}
 * before it becomes a {@see ReportRequest}: the period token is resolved to
 * concrete Jalali-aware boundaries, category names resolve against the seeded
 * set, and absent filters stay null — the model never fabricates them and the
 * validator never invents them.
 */
class ReportExtractionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.api_key' => 'test-key',
            'ai.base_uri' => 'https://api.openai.com/v1',
            'ai.model' => 'gpt-4o-mini',
            'ai.max_retries' => 1,
            'ai.backoff_ms' => 0,
        ]);

        $this->seed(CategorySeeder::class);
    }

    /**
     * "این ماه چقدر خرج کردم؟" — summary kind with the current Jalali month
     * resolved to concrete boundaries (expected values derived from morilog
     * directly, not via PeriodResolver).
     */
    public function test_summary_request_resolves_this_month_boundaries(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion([
            'kind' => 'transaction_summary',
            'period_token' => 'this_month',
            'from' => null,
            'to' => null,
            'category' => null,
            'counterparty' => null,
            'amount' => null,
        ]));

        $request = $provider->extractReport($this->textRequest('این ماه چقدر خرج کردم؟'))->intent;

        $jalali = $this->app->make(JalaliDate::class)->toJalali(Carbon::today());

        $this->assertSame(ReportKind::TransactionSummary, $request->kind);
        $this->assertSame('this_month', $request->periodToken);
        $this->assertTrue($request->hasPeriod());
        $this->assertSame($jalali->getFirstDayOfMonth()->toCarbon()->toDateString(), $request->from?->toDateString());
        $this->assertSame($jalali->getEndDayOfMonth()->toCarbon()->toDateString(), $request->to?->toDateString());
        $this->assertNull($request->categoryId);
        $this->assertNull($request->counterpartyName);
        $this->assertNull($request->amount);
    }

    /**
     * A filtered list request: category from the seeded set (Persian name),
     * amount as a range in base-currency Toman.
     */
    public function test_list_request_carries_category_and_amount_filters(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion([
            'kind' => 'transaction_list',
            'period_token' => 'this_month',
            'from' => null,
            'to' => null,
            'category' => 'خوراک',
            'counterparty' => null,
            'amount' => ['op' => 'over', 'min' => 100000, 'max' => null],
        ]));

        $request = $provider->extractReport($this->textRequest('خرج‌های خوراک این ماه بیش از ۱۰۰ هزار تومن'))->intent;

        $food = Category::query()->where('slug', 'food')->firstOrFail();

        $this->assertSame(ReportKind::TransactionList, $request->kind);
        $this->assertSame($food->id, $request->categoryId);
        $this->assertSame('خوراک', $request->categoryName);
        $this->assertFalse($request->hasUnresolvedCategory());
        $this->assertTrue($request->amount?->isOver());
        $this->assertSame(100000, $request->amount->toArray()['min']);
        $this->assertFalse($request->hasCounterparty());
    }

    /**
     * "چقدر به علی بدهکارم؟" — debt kind with an explicit counterparty.
     */
    public function test_debt_request_carries_counterparty(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion([
            'kind' => 'debt_details',
            'period_token' => 'none',
            'from' => null,
            'to' => null,
            'category' => null,
            'counterparty' => 'علی',
            'amount' => null,
        ]));

        $request = $provider->extractReport($this->textRequest('چقدر به علی بدهکارم؟'))->intent;

        $this->assertSame(ReportKind::DebtDetails, $request->kind);
        $this->assertTrue($request->hasCounterparty());
        $this->assertSame('علی', $request->counterpartyName);
        $this->assertFalse($request->hasPeriod());
    }

    /**
     * No period mentioned → `none` → no boundaries; the report covers all of
     * the user's data.
     */
    public function test_missing_period_defaults_to_no_boundaries(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion([
            'kind' => 'transaction_summary',
            'period_token' => 'none',
        ]));

        $request = $provider->extractReport($this->textRequest('جمع کل خرج‌هام چنده؟'))->intent;

        $this->assertFalse($request->hasPeriod());
        $this->assertNull($request->from);
        $this->assertNull($request->to);
    }

    /**
     * An ambiguous counterparty (the model cannot be sure who is meant) is left
     * absent — never guessed.
     */
    public function test_ambiguous_counterparty_is_left_absent(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion([
            'kind' => 'debt_details',
            'period_token' => 'none',
            'counterparty' => null,
        ]));

        $request = $provider->extractReport($this->textRequest('چقدر طلبکارم؟'))->intent;

        $this->assertFalse($request->hasCounterparty());
    }

    /**
     * A category outside the seeded set stays null — the request is still valid
     * (spec: the closed vocabulary rejects unknown proposals silently).
     */
    public function test_unknown_category_is_left_null(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion([
            'kind' => 'transaction_summary',
            'period_token' => 'this_year',
            'category' => 'زراعت',
        ]));

        $request = $provider->extractReport($this->textRequest('امسال چقدر برای زراعت خرج کردم؟'))->intent;

        $this->assertNull($request->categoryId);
        // The raw proposal survives so the query layer can answer
        // "no such category" instead of running an unfiltered report.
        $this->assertSame('زراعت', $request->categoryName);
        $this->assertTrue($request->hasUnresolvedCategory());
        $this->assertTrue($request->hasPeriod());
    }

    public function test_malformed_model_output_is_rejected(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->rawCompletion('not json'));

        try {
            $provider->extractReport($this->textRequest('گزارش بده'));
            $this->fail('Expected IntentExtractionException');
        } catch (IntentExtractionException $e) {
            $this->assertSame(IntentExtractionException::KIND_MALFORMED, $e->kind);
        }
    }

    public function test_invalid_report_kind_is_rejected_as_schema_violation(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion([
            'kind' => 'tax_audit',
            'period_token' => 'none',
        ]));

        try {
            $provider->extractReport($this->textRequest('گزارش مالیاتی'));
            $this->fail('Expected IntentExtractionException');
        } catch (IntentExtractionException $e) {
            $this->assertSame(IntentExtractionException::KIND_SCHEMA, $e->kind);
        }
    }

    /**
     * The extraction payload carries the report_request schema and the seeded
     * category vocabulary in the Persian system prompt.
     */
    public function test_report_payload_uses_report_schema_and_seeded_categories(): void
    {
        $captured = null;
        $provider = $this->provider(function (RequestInterface $request) use (&$captured): ResponseInterface {
            $captured = json_decode((string) $request->getBody(), true);

            return $this->completion(['kind' => 'transaction_summary', 'period_token' => 'none']);
        });

        $provider->extractReport($this->textRequest('گزارش'));

        $this->assertSame('report_request', $captured['response_format']['json_schema']['name'] ?? null);
        $this->assertStringContainsString('خوراک', $captured['messages'][0]['content']);
    }

    // ---- helpers ----------------------------------------------------------------

    private function provider(callable $responder): OpenAiCompatibleAI
    {
        return new OpenAiCompatibleAI(
            $this->app->make(TransactionAnalysisPrompt::class),
            $this->app->make(IntentValidator::class),
            new class($responder) implements ClientInterface
            {
                public function __construct(private readonly \Closure $responder) {}

                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    return ($this->responder)($request);
                }
            },
        );
    }

    private function textRequest(string $text): AIRequest
    {
        return new AIRequest([ContentPart::text($text)]);
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function completion(array $content): ResponseInterface
    {
        return $this->rawCompletion((string) json_encode($content));
    }

    private function rawCompletion(string $content): ResponseInterface
    {
        $body = [
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'created' => 1,
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ];

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
