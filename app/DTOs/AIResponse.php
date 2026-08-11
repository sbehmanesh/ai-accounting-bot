<?php

namespace App\DTOs;

/**
 * The multimodal AI layer's result (spec: ai-intent-extraction).
 *
 * Carries the validated intent (null only when the response was unparseable,
 * in which case the provider throws instead), the raw model content for
 * observability, and token usage + latency for cost/usage accounting (Decision
 * 11). The AI layer never persists anything — observability recording happens
 * outside, in Laravel code.
 */
final class AIResponse
{
    public function __construct(
        public readonly ?TransactionIntent $intent,
        public readonly string $rawContent,
        public readonly string $model,
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
        public readonly int $totalTokens = 0,
        public readonly float $latencyMs = 0.0,
    ) {
    }
}
