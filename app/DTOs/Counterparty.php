<?php

namespace App\DTOs;

/**
 * A person involved in a transaction (spec: ai-intent-extraction).
 *
 * Confidence is the model's own certainty in the identification (0..1);
 * `inferred` records whether the name was observed verbatim or inferred. The
 * IntentValidator does not trust these values blindly — they are re-checked.
 */
final class Counterparty
{
    public function __construct(
        public readonly string $name,
        public readonly float $confidence = 1.0,
        public readonly bool $inferred = false,
    ) {
    }
}
