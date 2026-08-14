<?php

namespace App\Domain\AI\Contracts;

use App\DTOs\ContentPart;
use Carbon\Carbon;

/**
 * A prompt definition for one stage of the AI pipeline (Decision 2; spec:
 * ai-intent-extraction).
 *
 * Each stage (transaction analysis, dispatch classification, report extraction)
 * has its own prompt class implementing this interface, providing the Persian
 * system prompt + the OpenAI/Gemini JSON-schema guardrails + the content-part
 * mapping. The OpenAI-compatible adapter is agnostic to which stage it runs —
 * it builds the payload from whatever prompt it is handed.
 */
interface Prompt
{
    /**
     * The sampling temperature for this stage. Dispatch classification runs at
     * 0; transaction/report extraction use the configured default.
     */
    public function temperature(): float;

    /**
     * The system message. The reference date is injected so the model can
     * resolve relative Persian date expressions.
     */
    public function systemPrompt(?Carbon $referenceDate = null): string;

    /**
     * System prompt variant for Gemini's OpenAI-compatible layer (no nullable
     * JSON-Schema types → default-fallback instructions appended).
     */
    public function geminiSystemPrompt(?Carbon $referenceDate = null): string;

    /**
     * The OpenAI-compatible structured-output JSON schema (response_format).
     *
     * @return array<string, mixed>
     */
    public function jsonSchema(): array;

    /**
     * Gemini-compatible JSON-schema variant (single types,
     * `additionalProperties: false`, no nullable arrays).
     *
     * @return array<string, mixed>
     */
    public function geminiJsonSchema(): array;

    /**
     * Map a platform-neutral ContentPart to the OpenAI chat message
     * content-part shape.
     *
     * @return array<string, mixed>
     */
    public function toOpenAiContentPart(ContentPart $part): array;
}
