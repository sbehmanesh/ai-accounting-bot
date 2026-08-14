<?php

namespace Tests\Feature\Ai;

use App\AI\Prompts\TransactionAnalysisPrompt;
use App\Domain\AI\IntentExtractionException;
use App\Domain\AI\IntentValidator;
use App\Domain\AI\OpenAiCompatibleAI;
use App\DTOs\AIRequest;
use App\DTOs\ContentPart;
use App\DTOs\DispatchResult;
use App\Enums\DispatchType;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

/**
 * Dispatch classification over the OpenAI-compatible provider (spec:
 * report-request-extraction "Message dispatch classification").
 *
 * Voice messages classify on their audio content exactly like text — the
 * {@see DispatchResult} carries no notion of media, and the fake provider
 * cannot see the payload difference, so an audio-part request exercises the
 * same code path end to end. Only `transaction` results may proceed to
 * transaction extraction; that routing decision is made by the caller on the
 * validated DispatchType.
 */
class DispatchClassificationTest extends TestCase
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

    public function test_text_report_request_classifies_as_report(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion('report', 0.97));

        $result = $provider->classifyDispatch($this->textRequest('این ماه چقدر خرج کردم؟'))->intent;

        $this->assertInstanceOf(DispatchResult::class, $result);
        $this->assertSame(DispatchType::Report, $result->type);
        $this->assertTrue($result->isReport());
        $this->assertFalse($result->isTransaction());
        $this->assertSame(0.97, $result->confidence);
    }

    public function test_voice_report_request_classifies_as_report(): void
    {
        // Spec: "Voice classified the same as text" — an audio part must not
        // bypass classification nor skew it away from `report`.
        $provider = $this->provider(fn (): ResponseInterface => $this->completion('report', 0.9));

        $result = $provider->classifyDispatch(new AIRequest([
            ContentPart::text(''),
            ContentPart::audio('base64-audio-bytes', 'audio/ogg'),
        ]))->intent;

        $this->assertSame(DispatchType::Report, $result->type);
    }

    public function test_transaction_message_classifies_as_transaction(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion('transaction', 0.95));

        $result = $provider->classifyDispatch($this->textRequest('امروز ۳۰۰ هزار تومن برای تاکسی دادم'))->intent;

        $this->assertSame(DispatchType::Transaction, $result->type);
        $this->assertTrue($result->isTransaction());
    }

    public function test_greeting_classifies_as_other(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->completion('other', 0.8));

        $result = $provider->classifyDispatch($this->textRequest('سلام'))->intent;

        $this->assertSame(DispatchType::Other, $result->type);
        $this->assertTrue($result->isOther());
    }

    public function test_malformed_model_output_is_rejected(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->rawCompletion('not json at all'));

        try {
            $provider->classifyDispatch($this->textRequest('سلام'));
            $this->fail('Expected IntentExtractionException');
        } catch (IntentExtractionException $e) {
            $this->assertSame('errors.ai_malformed', $e->messageKey);
            $this->assertSame(IntentExtractionException::KIND_MALFORMED, $e->kind);
        }
    }

    public function test_invalid_dispatch_type_is_rejected_as_schema_violation(): void
    {
        $provider = $this->provider(fn (): ResponseInterface => $this->rawCompletion(
            (string) json_encode(['type' => 'refund', 'confidence' => 0.5]),
        ));

        try {
            $provider->classifyDispatch($this->textRequest('خرج'));
            $this->fail('Expected IntentExtractionException');
        } catch (IntentExtractionException $e) {
            $this->assertSame('errors.ai_malformed', $e->messageKey);
            $this->assertSame(IntentExtractionException::KIND_SCHEMA, $e->kind);
        }
    }

    public function test_dispatch_payload_uses_the_dispatch_schema_and_temperature_zero(): void
    {
        $captured = null;
        $provider = $this->provider(function (RequestInterface $request) use (&$captured): ResponseInterface {
            $captured = json_decode((string) $request->getBody(), true);

            return $this->completion('other', 0.9);
        });

        $provider->classifyDispatch($this->textRequest('سلام'));

        $this->assertSame('json_schema', $captured['response_format']['type'] ?? null);
        $this->assertSame('dispatch_classification', $captured['response_format']['json_schema']['name'] ?? null);
        // json_encode serializes both 0 and 0.0 as the literal 0.
        $this->assertSame(0, $captured['temperature']);
        $this->assertSame('system', $captured['messages'][0]['role']);
        $this->assertStringContainsString('طبقه‌بند', $captured['messages'][0]['content']);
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
     * Build an OpenAI chat-completion response carrying a dispatch result.
     */
    private function completion(string $type, float $confidence): ResponseInterface
    {
        return $this->rawCompletion((string) json_encode(['type' => $type, 'confidence' => $confidence]));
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
