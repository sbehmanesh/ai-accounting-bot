<?php

namespace Tests\Feature\Ai;

use App\AI\Prompts\TransactionAnalysisPrompt;
use App\Domain\AI\IntentExtractionException;
use App\Domain\AI\IntentValidator;
use App\Domain\AI\OpenAiCompatibleAI;
use App\DTOs\AIRequest;
use App\DTOs\ContentPart;
use App\Enums\TransactionType;
use App\Models\Category;
use Database\Seeders\CategorySeeder;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

/**
 * Intent extraction over the OpenAI-compatible provider (spec: ai-intent-extraction).
 *
 * The SDK client is exercised at the HTTP seam via a PSR-18 fake, so these tests
 * cover the real request building, response parsing, validation, ambiguity, and
 * provider-error handling paths without network calls.
 */
class IntentExtractionTest extends TestCase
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
    }

    public function test_extracts_persian_expense(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion($this->intentJson([
            'transaction_type' => 'expense',
            'amount' => 300000,
            'transaction_date' => '2026-08-11',
            'description' => 'تاکسی',
            'confidence' => 0.95,
        ])));

        $response = $provider->analyzeTransaction($this->request('امروز ۳۰۰ هزار تومن برای تاکسی دادم'));

        $this->assertSame(TransactionType::Expense, $response->intent->first()->type);
        $this->assertSame(300000, $response->intent->first()->amount);
        $this->assertSame('2026-08-11', $response->intent->first()->transactionDate->toDateString());
        $this->assertFalse($response->intent->first()->requiresConfirmation);
        $this->assertSame(15, $response->totalTokens);
        $this->assertNotEmpty($response->rawContent);
    }

    public function test_extracts_loan_with_counterparty_and_due_date(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion($this->intentJson([
            'transaction_type' => 'loan_given',
            'amount' => 500000,
            'counterparty' => ['name' => 'علی', 'confidence' => 0.9, 'inferred' => false],
            'due_date' => '2026-08-18',
        ])));

        $response = $provider->analyzeTransaction($this->request('۵۰۰ هزار تومن به علی قرض دادم، گفت هفته بعد پس میده'));

        $this->assertSame(TransactionType::LoanGiven, $response->intent->first()->type);
        $this->assertSame('علی', $response->intent->first()->counterparty->name);
        $this->assertSame('2026-08-18', $response->intent->first()->dueDate->toDateString());
        $this->assertTrue($response->intent->first()->type->affectsCounterpartyBalance());
    }

    public function test_extracts_expense_without_counterparty_as_null(): void
    {
        // Gemini's OpenAI-compatible layer rejects nullable JSON-Schema types,
        // so for a counterparty-less transaction the model is prompted to emit
        // the default object {"name": "", "confidence": 0, "inferred": false}
        // rather than null. The validator must treat that as "no counterparty"
        // and NOT reject it (spec scenario "Persian expense extracted";
        // confirmation spec: counterparty shown only "if any").
        $provider = $this->provider(fn (): ResponseInterface => $this->completion($this->intentJson([
            'transaction_type' => 'expense',
            'amount' => 10000,
            'transaction_date' => '2026-08-12',
            'description' => 'خرید گوشت',
            'confidence' => 1.0,
            'counterparty' => ['name' => '', 'confidence' => 0, 'inferred' => false],
        ])));

        $response = $provider->analyzeTransaction($this->request('خرید گوشت'));

        $this->assertSame(TransactionType::Expense, $response->intent->first()->type);
        $this->assertSame(10000, $response->intent->first()->amount);
        $this->assertNull($response->intent->first()->counterparty);
        $this->assertFalse($response->intent->first()->requiresConfirmation);
    }

    public function test_understands_colloquial_persian(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion($this->intentJson([
            'transaction_type' => 'loan_given',
            'amount' => 1000000,
            'counterparty' => ['name' => 'رضا', 'confidence' => 0.95, 'inferred' => false],
        ])));

        $response = $provider->analyzeTransaction($this->request('یه میلیون به رضا قرض دادم'));

        $this->assertSame(1000000, $response->intent->first()->amount);
        $this->assertSame('رضا', $response->intent->first()->counterparty->name);
    }

    public function test_malformed_content_is_rejected_not_persisted(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion('I cannot help with that.'));

        try {
            $provider->analyzeTransaction($this->request('سلام'));
            $this->fail('Expected IntentExtractionException');
        } catch (IntentExtractionException $e) {
            $this->assertSame('errors.ai_malformed', $e->messageKey);
            $this->assertSame(IntentExtractionException::KIND_MALFORMED, $e->kind);
        }

        // The AI layer never writes to the DB (Decision 13).
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('ai_requests', 0);
    }

    public function test_schema_violation_is_rejected(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion($this->intentJson([
            'transaction_type' => 'not-a-real-type',
        ])));

        try {
            $provider->analyzeTransaction($this->request('خرج'));
            $this->fail('Expected IntentExtractionException');
        } catch (IntentExtractionException $e) {
            $this->assertSame('errors.ai_malformed', $e->messageKey);
            $this->assertSame(IntentExtractionException::KIND_SCHEMA, $e->kind);
        }
    }

    public function test_ambiguous_input_requests_clarification(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion($this->intentJson([
            'transaction_type' => 'unknown',
            'amount' => null,
            'requires_confirmation' => true,
            'missing_information' => ['transaction_type'],
            'confidence' => 0.2,
        ])));

        $response = $provider->analyzeTransaction($this->request('به علی پول دادم'));

        $this->assertTrue($response->intent->first()->isAmbiguous());
        $this->assertTrue($response->intent->first()->requiresConfirmation);
        $this->assertContains('transaction_type', $response->intent->first()->missingInformation);
    }

    public function test_rate_limit_exhausts_retries_then_surfaces_friendly_error(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => new Response(
            429,
            ['Content-Type' => 'application/json'],
            (string) json_encode(['error' => ['message' => 'rate limited', 'type' => 'rate_limit_exceeded', 'code' => '429']]),
        ));

        try {
            $provider->analyzeTransaction($this->request('خرج'));
            $this->fail('Expected IntentExtractionException');
        } catch (IntentExtractionException $e) {
            $this->assertSame('errors.ai_unavailable', $e->messageKey);
            $this->assertSame(IntentExtractionException::KIND_PROVIDER, $e->kind);
        }
    }

    public function test_transport_failure_is_retried_then_reported(): void
    {
        $calls = 0;
        $provider = $this->provider(function () use (&$calls): ResponseInterface {
            $calls++;
            throw new TestTransportException('connection timed out');
        });

        try {
            $provider->analyzeTransaction($this->request('خرج'));
            $this->fail('Expected IntentExtractionException');
        } catch (IntentExtractionException $e) {
            $this->assertSame(IntentExtractionException::KIND_PROVIDER, $e->kind);
        }

        // max_retries=1 → 2 attempts total.
        $this->assertSame(2, $calls);
    }

    public function test_transient_error_recovers_within_retry_budget(): void
    {
        $calls = 0;
        $provider = $this->provider(function () use (&$calls): ResponseInterface {
            $calls++;
            if ($calls === 1) {
                return new Response(429, ['Content-Type' => 'application/json'], (string) json_encode(['error' => ['message' => 'slow down', 'type' => 'rate_limit_exceeded']]));
            }

            return $this->completion($this->intentJson(['transaction_type' => 'expense', 'amount' => 1000]));
        });

        $response = $provider->analyzeTransaction($this->request('خرج'));

        $this->assertSame(TransactionType::Expense, $response->intent->first()->type);
        $this->assertSame(2, $calls);
    }

    public function test_payload_requests_structured_json_schema(): void
    {
        $captured = null;
        $provider = $this->provider(function (RequestInterface $request) use (&$captured): ResponseInterface {
            $captured = json_decode((string) $request->getBody(), true);

            return $this->completion($this->intentJson(['transaction_type' => 'expense']));
        });

        $provider->analyzeTransaction($this->request('خرج'));

        $this->assertSame('json_schema', $captured['response_format']['type'] ?? null);
        $this->assertSame('system', $captured['messages'][0]['role']);
        $this->assertStringContainsString('تومان', $captured['messages'][0]['content']);
    }

    /**
     * A proposed category name that matches the seeded vocabulary resolves to
     * that category's id (spec: transaction-categorization "Closed-vocabulary
     * category resolution"; the prompt hands the model the seeded *names*).
     */
    public function test_proposed_category_name_resolves_to_seeded_id(): void
    {
        $this->seed(CategorySeeder::class);
        $transport = Category::query()->where('slug', 'transport')->firstOrFail();

        $provider = $this->provider(fn (): ResponseInterface => $this->completion($this->intentJson([
            'transaction_type' => 'expense',
            'amount' => 50000,
            'transaction_date' => '2026-08-14',
            'description' => 'تاکسی',
            'category' => $transport->name, // the seeded Persian name
            'confidence' => 0.9,
        ])));

        $response = $provider->analyzeTransaction($this->request('۵۰ هزار تومن برای تاکسی دادم'));

        $this->assertSame(TransactionType::Expense, $response->intent->first()->type);
        $this->assertSame(50000, $response->intent->first()->amount);
        $this->assertSame($transport->id, $response->intent->first()->categoryId);
    }

    /**
     * An out-of-vocabulary proposal is dropped to null rather than rejecting the
     * transaction — the transaction stays valid and is simply uncategorized.
     */
    public function test_unknown_category_proposal_resolves_to_null(): void
    {
        $this->seed(CategorySeeder::class);

        $provider = $this->provider(fn (): ResponseInterface => $this->completion($this->intentJson([
            'transaction_type' => 'expense',
            'amount' => 120000,
            'transaction_date' => '2026-08-14',
            'description' => 'خرید لپ‌تاپ',
            'category' => 'کالای دیجیتال', // not in the seeded set
            'confidence' => 0.7,
        ])));

        $response = $provider->analyzeTransaction($this->request('۱۲۰ هزار تومن لپ‌تاپ خریدم'));

        $this->assertSame(TransactionType::Expense, $response->intent->first()->type);
        $this->assertNull($response->intent->first()->categoryId);
        $this->assertFalse($response->intent->first()->requiresConfirmation);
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

    private function request(string $text): AIRequest
    {
        return new AIRequest([ContentPart::text($text)]);
    }

    /**
     * Build an OpenAI chat-completion response whose assistant message content
     * is `$content` (a raw string).
     */
    private function completion(string $content): ResponseInterface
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

    /**
     * A valid intent JSON payload, overridable per scenario.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function intentJson(array $overrides = []): string
    {
        $base = [
            'intent' => 'record_transaction',
            'transaction_type' => 'expense',
            'amount' => null,
            'currency' => 'IRR',
            'counterparty' => null,
            'transaction_date' => null,
            'due_date' => null,
            'description' => null,
            'confidence' => 0.8,
            'requires_confirmation' => false,
            'missing_information' => [],
            'evidence' => ['amount' => 'observed'],
        ];

        return (string) json_encode([
            'transactions' => [array_merge($base, $overrides)],
        ]);
    }
}

/**
 * A transport-level failure (PSR-18) → wrapped by the SDK as TransporterException.
 */
class TestTransportException extends \RuntimeException implements ClientExceptionInterface {}
