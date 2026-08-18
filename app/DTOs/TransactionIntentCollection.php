<?php

namespace App\DTOs;

use App\Domain\AI\IntentExtractionException;

/**
 * A typed collection of validated {@see TransactionIntent} elements parsed from
 * a single model extraction call (spec: ai-intent-extraction "Structured
 * transaction intent output").
 *
 * Guarantees at least one element — an empty array is a schema violation
 * (the model must emit at least one transaction). Consumers iterate over
 * {@see all()} to confirm/persist each intent independently.
 */
final class TransactionIntentCollection
{
    /** @var TransactionIntent[] */
    private array $items;

    /**
     * @param  TransactionIntent[]  $items
     *
     * @throws IntentExtractionException
     */
    public function __construct(array $items)
    {
        if ($items === []) {
            throw new IntentExtractionException(
                'errors.ai_malformed',
                IntentExtractionException::KIND_SCHEMA,
                'transactions array is empty',
            );
        }

        $this->items = array_values($items);
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function first(): TransactionIntent
    {
        return $this->items[0];
    }

    /**
     * @return TransactionIntent[]
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * Serialize the whole batch for storage in `pending_interactions.partial_intent`.
     *
     * Each element is serialized via {@see TransactionIntent::toArray()}, so the
     * stored copy can be re-validated by {@see \App\Domain\AI\IntentValidator} on
     * confirm.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'transactions' => array_map(
                static fn (TransactionIntent $intent): array => $intent->toArray(),
                $this->items,
            ),
        ];
    }
}
