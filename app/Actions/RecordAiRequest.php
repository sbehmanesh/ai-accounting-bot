<?php

namespace App\Actions;

use App\DTOs\AIResponse;
use App\Models\AiRequest;
use App\Models\User;
use App\Services\AiCostCalculator;
use Illuminate\Support\Facades\Log;

/**
 * Persist an `ai_requests` row after each MultimodalAI call (Decision 11;
 * spec: observability task 12.2).
 *
 * Uses the token usage and latency already carried on the AIResponse DTO.
 * Raw audio bytes are never logged or stored — only the token counts from
 * the SDK response are recorded.
 */
class RecordAiRequest
{
    public function __construct(
        private readonly AiCostCalculator $costCalculator,
    ) {}

    /**
     * Record an AI request telemetry row.
     *
     * @param  AIResponse  $response  The parsed AI response with token usage.
     * @param  string  $requestType  'text', 'image', or 'audio'.
     * @param  bool  $success  Whether the call succeeded.
     * @param  string|null  $error  Error message on failure, null on success.
     * @param  User|null  $user  The user who initiated the request (may be null for anonymous).
     */
    public function record(
        AIResponse $response,
        string $requestType,
        bool $success = true,
        ?string $error = null,
        ?User $user = null,
    ): AiRequest {
        $estimatedCost = $this->costCalculator->calculate(
            model: $response->model,
            requestType: $requestType,
            promptTokens: $response->promptTokens,
            completionTokens: $response->completionTokens,
        );

        $record = AiRequest::create([
            'user_id' => $user?->id,
            'provider' => 'openai-compatible',
            'model' => $response->model,
            'request_type' => $requestType,
            'latency_ms' => (int) round($response->latencyMs),
            'success' => $success,
            'prompt_tokens' => $response->promptTokens,
            'completion_tokens' => $response->completionTokens,
            'total_tokens' => $response->totalTokens,
            'estimated_cost' => $estimatedCost,
            'error' => $error,
            'raw_response' => $response->rawProviderPayload,
        ]);

        Log::channel('ai')->info('AI request recorded', [
            'ai_request_id' => $record->id,
            'user_id' => $user?->id,
            'model' => $response->model,
            'total_tokens' => $response->totalTokens,
            'estimated_cost' => $estimatedCost,
            'latency_ms' => (int) round($response->latencyMs),
        ]);

        return $record;
    }
}
