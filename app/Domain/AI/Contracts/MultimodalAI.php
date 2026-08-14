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

    /**
     * First stage of the two-stage pipeline: classify every inbound message
     * (text OR voice) into transaction | report | other (spec: report-request-
     * extraction "Voice classified exactly like text").
     *
     * The dispatch result is validated before routing; only `transaction`
     * proceeds to {@see analyzeTransaction}, `report` routes to
     * {@see extractReport}, `other` takes the fallback path. The returned
     * envelope carries the validated {@see DispatchResult} as its intent plus
     * token usage / latency for telemetry.
     *
     * @throws IntentExtractionException when the response is malformed, schema-
     *                                   invalid, or the provider fails after retries.
     */
    public function classifyDispatch(AIRequest $request): AIResponse;

    /**
     * Second stage: extract a structured {@see ReportRequest} from a message
     * already classified as `report`. Validates all model output — period,
     * filters, amount — before any query runs (Decision 3; spec: report-request-
     * extraction). The returned envelope carries the validated ReportRequest
     * as its intent plus token usage / latency for telemetry.
     *
     * @throws IntentExtractionException when the response is malformed, schema-
     *                                   invalid, or the provider fails after retries.
     */
    public function extractReport(AIRequest $request): AIResponse;
}
