<?php

namespace App\DTOs;

use App\Enums\TransactionType;
use Carbon\Carbon;

/**
 * A validated, structured transaction intent parsed from model output
 * (spec: ai-intent-extraction "Structured transaction intent output").
 *
 * This is a pure value object: constructing it never touches the database. The
 * AI layer produces it; persistence happens later, in Laravel actions, only
 * after the user confirms (Decision 13 / "never let AI write").
 *
 * Amounts are Toman-denominated integers throughout the app (the Persian UX
 * unit). `$evidence` maps a field name to its certainty: `observed`,
 * `inferred`, or `uncertain` (the prompt instructs the model to distinguish).
 */
final class TransactionIntent
{
    /**
     * @param  string[]  $missingInformation
     * @param  array<string, string>  $evidence
     */
    public function __construct(
        public readonly string $intent,
        public readonly TransactionType $type,
        public readonly ?int $amount,
        public readonly string $currency = 'IRR',
        public readonly ?Counterparty $counterparty = null,
        public readonly ?Carbon $transactionDate = null,
        public readonly ?Carbon $dueDate = null,
        public readonly ?string $description = null,
        public readonly float $confidence = 0.0,
        public readonly bool $requiresConfirmation = false,
        public readonly array $missingInformation = [],
        public readonly array $evidence = [],
    ) {
    }

    /**
     * Ambiguous / incomplete intent that must be clarified, not confirmed.
     */
    public function isAmbiguous(): bool
    {
        return $this->requiresConfirmation || $this->missingInformation !== [];
    }
}
