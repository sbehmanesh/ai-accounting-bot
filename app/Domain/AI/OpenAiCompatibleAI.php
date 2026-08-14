<?php

namespace App\Domain\AI;

use App\AI\Prompts\TransactionAnalysisPrompt;
use App\Domain\AI\Contracts\MultimodalAI;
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
        $payload = $this->payload($request);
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

            return $this->toResponse($created, $latencyMs);
        }
    }

    /**
     * Build the chat-completions payload from a provider-neutral request.
     *
     * @return array<string, mixed>
     */
    protected function payload(AIRequest $request): array
    {
        $content = array_map(
            fn (ContentPart $part): array => $this->prompt->toOpenAiContentPart($part),
            array_values($request->parts),
        );

        $messages = [
            ['role' => 'system', 'content' => config('ai.intent_schema_provider') === 'gemini'
                ? $this->prompt->geminiSystemPrompt()
                : $this->prompt->systemPrompt()],
        ];

        if ($request->context !== null && $request->context !== '') {
            $messages[] = ['role' => 'system', 'content' => 'ساختار گفت‌وگو تا اینجا: '.$request->context];
        }

        $messages[] = ['role' => 'user', 'content' => $content];

        $payload = [
            'model' => (string) config('ai.model', 'gpt-4o-mini'),
            'messages' => $messages,
            'temperature' => (float) config('ai.temperature', 0.2),
        ];

        if (config('ai.intent_schema_provider') === 'gemini') {
            $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => $this->prompt->geminiJsonSchema()];
        } else {
            $payload['response_format'] = (bool) config('ai.intent_schema_strict', true)
                ? ['type' => 'json_schema', 'json_schema' => $this->prompt->jsonSchema()]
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
    protected function toResponse(object $created, float $latencyMs): AIResponse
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
        $intent = $this->validator->validate($data); // throws schema errors

        $usage = $created->usage ?? null;

        return new AIResponse(
            intent: $intent,
            rawContent: $content,
            model: (string) ($created->model ?? config('ai.model', 'gpt-4o-mini')),
            promptTokens: $usage?->promptTokens ?? 0,
            completionTokens: $usage?->completionTokens ?? 0,
            totalTokens: $usage?->totalTokens ?? 0,
            latencyMs: $latencyMs,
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
