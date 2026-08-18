<?php

namespace App\DTOs;

use App\Domain\AI\IntentValidator;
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
        public readonly ?int $categoryId = null,
        public readonly float $confidence = 0.0,
        public readonly bool $requiresConfirmation = false,
        public readonly array $missingInformation = [],
        public readonly array $evidence = [],
    ) {}

    /**
     * Ambiguous / incomplete intent that must be clarified, not confirmed.
     */
    public function isAmbiguous(): bool
    {
        return $this->requiresConfirmation || $this->missingInformation !== [];
    }

    /**
     * Serialize to the model-output schema shape for storage in
     * `pending_interactions.partial_intent`, so the persisted copy can be
     * re-validated by {@see IntentValidator} on confirm (Decision 3 / Decision
     * 13). Dates become ISO date strings; counterparty keeps its object shape.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'intent' => $this->intent,
            'transaction_type' => $this->type->value,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'counterparty' => $this->counterparty !== null ? [
                'name' => $this->counterparty->name,
                'confidence' => $this->counterparty->confidence,
                'inferred' => $this->counterparty->inferred,
            ] : null,
            'transaction_date' => $this->transactionDate?->toDateString(),
            'due_date' => $this->dueDate?->toDateString(),
            'description' => $this->description,
            'category' => $this->categoryId,
            'confidence' => $this->confidence,
            'requires_confirmation' => $this->requiresConfirmation,
            'missing_information' => $this->missingInformation,
            'evidence' => $this->evidence,
        ];
    }

    /**
     * Reconstruct a validated intent from a stored partial_intent payload.
     *
     * The stored array may be either the flat per-element format (from legacy
     * single-intent storage or edit merge) or the collection-wrapped format
     * (with a `transactions` key). It is re-run through {@see IntentValidator}
     * so the same authoritative gate that vetted the live model output vets
     * the persisted copy before any business logic consumes it. The caller
     * receives the single validated element from the returned collection.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromValidatedArray(array $data, IntentValidator $validator): self
    {
        // If the payload already has a `transactions` key, pass it through.
        // Otherwise, wrap the flat per-element shape for the validator.
        if (array_key_exists('transactions', $data)) {
            return $validator->validate($data)->first();
        }

        return $validator->validate(['transactions' => [$data]])->first();
    }
}
