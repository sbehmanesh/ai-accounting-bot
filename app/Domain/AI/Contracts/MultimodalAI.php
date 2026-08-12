<?php

namespace App\Domain\AI\Contracts;

use App\Domain\AI\IntentExtractionException;
use App\Domain\AI\OpenAiCompatibleAI;
use App\DTOs\AIRequest;
use App\DTOs\AIResponse;

/**
 * Multimodal AI abstraction (Decision 1; spec: ai-intent-extraction
 * "Swappable multimodal AI abstraction").
 *
 * Business logic depends only on this interface. The concrete
 * {@see OpenAiCompatibleAI} implementation talks to an
 * OpenAI-compatible endpoint; another provider implementation can be introduced
 * (and bound in the container) without changing any caller. The AI layer never
 * writes to the database — it only returns validated DTOs (Decision 13).
 */
interface MultimodalAI
{
    /**
     * Analyze the user's multimodal input and return a validated transaction
     * intent.
     *
     * @throws IntentExtractionException when the response is malformed, schema-
     *                                   invalid, or the provider fails after retries.
     */
    public function analyzeTransaction(AIRequest $request): AIResponse;
}
