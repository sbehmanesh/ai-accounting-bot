<?php

namespace App\Domain\AI;

use App\AI\Prompts\DispatchClassificationPrompt;
use App\AI\Prompts\ReportAnalysisPrompt;
use App\AI\Prompts\TransactionAnalysisPrompt;
use App\Domain\AI\Contracts\MultimodalAI;
use App\Domain\AI\Contracts\Prompt;
use App\Domain\AI\Contracts\Validator;
use App\DTOs\AIRequest;
use App\DTOs\AIResponse;
use App\DTOs\ContentPart;
use Illuminate\Support\Facades\Log;
use OpenAI;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Exceptions\ServerException;
use OpenAI\Exceptions\TransporterException;
use OpenAI\Exceptions\UnserializableResponse;
use Psr\Http\Client\ClientInterface;

/**
 * The OpenAI-compatible {@see MultimodalAI} implementation (Decisions 1, 2; spec:
 * ai-intent-extraction).
 *
 * Builds its own SDK client from {@see config('ai.php')} so swapping provider or
 * model is a pure config change. Multimodal content (text + image-base64 +
 * audio-base64) is sent in one request; voice goes straight to the model (no
 * STT). Retries transport / rate-limit / 5xx errors with backoff; surfaces only
 * a friendly Persian message when retries are exhausted.
 *
 * Every pipeline stage (transaction analysis, dispatch classification, report
 * extraction) runs through the same {@see complete()} helper: build the payload
 * from the stage's {@see Prompt}, call the provider with retry/backoff, decode,
 * and gate the result through the stage's {@see Validator}.
 *
 * This layer never writes to the database (Decision 13): it returns validated
 * DTOs. Token usage + latency are carried on {@see AIResponse} for observability
 * recording done elsewhere (Section 12).
 */
class OpenAiCompatibleAI implements MultimodalAI
{
    public function __construct(
        private readonly TransactionAnalysisPrompt $prompt,
        private readonly IntentValidator $validator,
        private readonly ?ClientInterface $httpClient = null,
    ) {}

    /**
     * @throws IntentExtractionException
     */
    public function analyzeTransaction(AIRequest $request): AIResponse
    {
        return $this->complete($request, $this->prompt, $this->validator);
    }

    /**
     * @throws IntentExtractionException
     */
    public function classifyDispatch(AIRequest $request): AIResponse
    {
        return $this->complete(
            $request,
            app(DispatchClassificationPrompt::class),
            app(DispatchValidator::class),
        );
    }

    /**
     * @throws IntentExtractionException
     */
    public function extractReport(AIRequest $request): AIResponse
    {
        return $this->complete(
            $request,
            app(ReportAnalysisPrompt::class),
            app(ReportRequestValidator::class),
        );
    }

    /**
     * Run one structured-output stage end-to-end: payload → retry/backoff SDK
     * call → JSON decode → validator gate → AIResponse.
     *
     * @template T of object
     *
     * @param  Validator<T>  $validator
     *
     * @throws IntentExtractionException
     */
    private function complete(AIRequest $request, Prompt $prompt, Validator $validator): AIResponse
    {
        $payload = $this->payload($request, $prompt);
        $maxAttempts = 1 + max(0, (int) config('ai.max_retries', 2));

        $attempt = 0;
        while (true) {
            $attempt++;
            $start = hrtime(true);

            try {
                $created = $this->client()->chat()->create($payload);
            } catch (RateLimitException|ServerException|TransporterException $e) {
                if ($attempt >= $maxAttempts) {
                    throw $this->providerError($e);
                }
                $this->backoff($attempt);

                continue;
            } catch (ErrorException $e) {
                // Non-retriable API error (4xx) — don't waste attempts.
                throw $this->providerError($e);
            } catch (UnserializableResponse $e) {
                throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_MALFORMED, 'unserializable provider response', $e);
            }

            $latencyMs = (hrtime(true) - $start) / 1e6;

            return $this->toResponse($created, $latencyMs, $validator);
        }
    }

    /**
     * Build the chat-completions payload from a provider-neutral request and a
     * stage prompt.
     *
     * @param  array<string, mixed>  $return
     */
    protected function payload(AIRequest $request, Prompt $prompt): array
    {
        $content = array_map(
            fn (ContentPart $part): array => $prompt->toOpenAiContentPart($part),
            array_values($request->parts),
        );

        $messages = [
            ['role' => 'system', 'content' => config('ai.intent_schema_provider') === 'gemini'
                ? $prompt->geminiSystemPrompt()
                : $prompt->systemPrompt()],
        ];

        if ($request->context !== null && $request->context !== '') {
            $messages[] = ['role' => 'system', 'content' => 'ساختار گفت‌وگو تا اینجا: '.$request->context];
        }

        $messages[] = ['role' => 'user', 'content' => $content];

        $payload = [
            'model' => (string) config('ai.model', 'gpt-4o-mini'),
            'messages' => $messages,
            'temperature' => $prompt->temperature(),
        ];

        if (config('ai.intent_schema_provider') === 'gemini') {
            $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => $prompt->geminiJsonSchema()];
        } else {
            $payload['response_format'] = (bool) config('ai.intent_schema_strict', true)
                ? ['type' => 'json_schema', 'json_schema' => $prompt->jsonSchema()]
                : ['type' => 'json_object'];
        }

        return $payload;
    }

    /**
     * Validate the raw response into an {@see AIResponse}.
     *
     * @param  object  $created  CreateResponse from the SDK.
     *
     * @throws IntentExtractionException
     */
    protected function toResponse(object $created, float $latencyMs, Validator $validator): AIResponse
    {
        $choice = $created->choices[0] ?? null;
        $content = $choice->message->content ?? null;

        if (! is_string($content) || $content === '') {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_MALFORMED, 'empty model content');
        }

        $data = json_decode($content, true);
        if (! is_array($data)) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_MALFORMED, 'model content is not a JSON object');
        }

        \Log::channel('ai')->debug($data);
        $result = $validator->validate($data); // throws schema errors

        $usage = $created->usage ?? null;

        $rawPayload = null;
        if (config('ai.store_raw_response', false)) {
            $rawPayload = $created->toArray();
        }

        return new AIResponse(
            intent: $result,
            rawContent: $content,
            model: (string) ($created->model ?? config('ai.model', 'gpt-4o-mini')),
            promptTokens: $usage?->promptTokens ?? 0,
            completionTokens: $usage?->completionTokens ?? 0,
            totalTokens: $usage?->totalTokens ?? 0,
            latencyMs: $latencyMs,
            rawProviderPayload: $rawPayload,
        );
    }

    protected function client(): ClientContract
    {
        $factory = OpenAI::factory()
            ->withApiKey((string) config('ai.api_key'))
            ->withBaseUri($this->baseUri());

        if ($this->httpClient !== null) {
            $factory = $factory->withHttpClient($this->httpClient);
        }

        return $factory->make();
    }

    protected function baseUri(): string
    {
        $uri = (string) config('ai.base_uri', 'https://api.openai.com/v1');

        return rtrim($uri, '/');
    }

    /**
     * Sleep before a retry (linear backoff by attempt number).
     */
    protected function backoff(int $attempt): void
    {
        $ms = (int) config('ai.backoff_ms', 500) * $attempt;
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    protected function providerError(\Throwable $e): IntentExtractionException
    {
        Log::channel('ai')->warning('AI provider error', [
            'error' => $e->getMessage(),
            'exception' => $e::class,
        ]);

        return new IntentExtractionException('errors.ai_unavailable', IntentExtractionException::KIND_PROVIDER, $e->getMessage(), $e);
    }
}
