<?php

namespace App\Domain\AI;

use RuntimeException;

/**
 * Thrown when an intent cannot be extracted (spec: ai-intent-extraction
 * "Validate all AI output" + "Provider error handling").
 *
 * `$kind` classifies the failure for logging; `$messageKey` is a lang/fa key so
 * the caller renders a friendly Persian reply and never exposes internal
 * provider details.
 */
class IntentExtractionException extends RuntimeException
{
    /** Model returned non-JSON. */
    public const KIND_MALFORMED = 'malformed';

    /** Model returned JSON that violates the intent schema. */
    public const KIND_SCHEMA = 'schema';

    /** Provider timeout / rate limit / 5xx / transport failure after retries. */
    public const KIND_PROVIDER = 'provider';

    public function __construct(
        public readonly string $messageKey,
        public readonly string $kind,
        ?string $message = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message ?? $messageKey, 0, $previous);
    }
}
