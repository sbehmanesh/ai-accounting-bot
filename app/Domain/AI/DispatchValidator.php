<?php

namespace App\Domain\AI;

use App\Domain\AI\Contracts\Validator;
use App\DTOs\DispatchResult;
use App\Enums\DispatchType;

/**
 * Re-validates a decoded dispatch-classification response before routing
 * consumes it (Decision 3; spec: report-request-extraction).
 *
 * The model may misbehave regardless of the json_schema guardrail; this is the
 * authoritative gate. On any violation it throws {@see IntentExtractionException}
 * (schema kind) so the caller treats the message as unroutable — no extraction,
 * no report query.
 */
class DispatchValidator implements Validator
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws IntentExtractionException
     */
    public function validate(array $data): DispatchResult
    {
        $type = $data['type'] ?? null;
        if (! is_string($type) || $type === '') {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, 'missing dispatch type');
        }

        try {
            $dispatchType = DispatchType::from($type);
        } catch (\ValueError $e) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, "invalid dispatch type: {$type}", $e);
        }

        return new DispatchResult(
            type: $dispatchType,
            confidence: $this->confidence($data['confidence'] ?? null),
        );
    }

    /**
     * @throws IntentExtractionException
     */
    protected function confidence(mixed $value): float
    {
        if (is_int($value)) {
            $value = (float) $value;
        }
        if (! is_float($value) || $value < 0 || $value > 1) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, 'invalid dispatch confidence');
        }

        return $value;
    }
}
