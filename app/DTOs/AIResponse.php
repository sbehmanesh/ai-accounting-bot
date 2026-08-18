<?php

namespace App\DTOs;

/**
 * The multimodal AI layer's result (spec: ai-intent-extraction).
 *
 * Carries the validated stage result (null only when the response was
 * unparseable, in which case the provider throws instead), the raw model
 * content for observability, and token usage + latency for cost/usage
 * accounting (Decision 11). The AI layer never persists anything —
 * observability recording happens outside, in Laravel code.
 *
 * Every pipeline stage flows through this envelope: `intent` holds the stage's
 * typed DTO — {@see TransactionIntentCollection} for analyzeTransaction,
 * {@see DispatchResult} for classifyDispatch, {@see ReportRequest} for
 * extractReport. The caller knows which stage it invoked, so narrowing is
 * static, not dynamic.
 */
final class AIResponse
{
    /**
     * @param  array<string, mixed>|null  $rawProviderPayload  The full provider response as an array, only populated when
     *                                                         config('ai.store_raw_response') is true. Null otherwise.
     */
    public function __construct(
        public readonly TransactionIntentCollection|DispatchResult|ReportRequest|null $intent,
        public readonly string $rawContent,
        public readonly string $model,
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
        public readonly int $totalTokens = 0,
        public readonly float $latencyMs = 0.0,
        public readonly ?array $rawProviderPayload = null,
    ) {}
}
