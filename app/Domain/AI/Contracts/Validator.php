<?php

namespace App\Domain\AI\Contracts;

/**
 * Re-validates a decoded model response before any business logic consumes it
 * (Decision 3; spec: ai-intent-extraction "Validate all AI output").
 *
 * The model may misbehave regardless of the json_schema guardrail; the validator
 * is the authoritative gate. Each stage of the pipeline has its own validator
 * producing a typed DTO, so the OpenAI-compatible adapter can run any stage's
 * validator through the same code path.
 *
 * @template T of object
 */
interface Validator
{
    /**
     * @param  array<string, mixed>  $data
     * @return T
     *
     * @throws \App\Domain\AI\IntentExtractionException
     */
    public function validate(array $data): object;
}
