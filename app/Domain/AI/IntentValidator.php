<?php

namespace App\Domain\AI;

use App\Domain\AI\Contracts\Validator;
use App\DTOs\Counterparty;
use App\DTOs\TransactionIntent;
use App\DTOs\TransactionIntentCollection;
use App\Enums\TransactionType;
use App\Models\Category;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;

/**
 * Re-validates every field of a decoded model response before any business
 * logic consumes it (Decision 3; spec: ai-intent-extraction "Validate all AI
 * output").
 *
 * The model may misbehave regardless of the json_schema guardrail; this is the
 * authoritative gate. On any violation it throws {@see IntentExtractionException}
 * (schema kind) so the caller asks the user to retry — nothing is persisted.
 */
class IntentValidator implements Validator
{
    private const EVIDENCE_STATUSES = ['observed', 'inferred', 'uncertain'];

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws IntentExtractionException
     */
    public function validate(array $data): TransactionIntentCollection
    {
        $rawTransactions = $data['transactions'] ?? null;
        if (! is_array($rawTransactions)) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, 'missing transactions array');
        }

        $intents = array_map(
            fn (array $element): TransactionIntent => $this->validateElement($element),
            $rawTransactions,
        );

        return new TransactionIntentCollection($intents);
    }

    /**
     * Validate a single element of the transactions array, reusing the existing
     * per-field helper methods.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws IntentExtractionException
     */
    protected function validateElement(array $data): TransactionIntent
    {
        $intent = $this->stringOrNull($data['intent'] ?? null);
        if ($intent === null) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, 'missing intent');
        }

        $type = $this->transactionType($data['transaction_type'] ?? null);

        $amount = $this->amount($data['amount'] ?? null);
        $currency = $this->stringOrNull($data['currency'] ?? null) ?? 'IRR';
        $counterparty = $this->counterparty($data['counterparty'] ?? null);

        $transactionDate = $this->date($data['transaction_date'] ?? null, 'transaction_date');
        $dueDate = $this->date($data['due_date'] ?? null, 'due_date');
        $description = $this->stringOrNull($data['description'] ?? null);
        $categoryId = $this->category($data['category'] ?? null);

        $confidence = $this->confidence($data['confidence'] ?? null);
        $requiresConfirmation = $this->bool($data['requires_confirmation'] ?? false, 'requires_confirmation');
        $missing = $this->stringList($data['missing_information'] ?? [], 'missing_information');
        $evidence = $this->evidence($data['evidence'] ?? []);

        return new TransactionIntent(
            intent: $intent,
            type: $type,
            amount: $amount,
            currency: $currency,
            counterparty: $counterparty,
            transactionDate: $transactionDate,
            dueDate: $dueDate,
            description: $description,
            categoryId: $categoryId,
            confidence: $confidence,
            requiresConfirmation: $requiresConfirmation,
            missingInformation: $missing,
            evidence: $evidence,
        );
    }

    /**
     * Resolve the model's proposed category name against the seeded vocabulary
     * (spec: transaction-categorization "Closed-vocabulary category resolution";
     * Decision 5). The prompt hands the model the seeded *names* and forbids
     * inventing categories, so the model should echo one of them — but it is
     * still untrusted: a name that does not match a seeded row (by name or slug)
     * is dropped to null rather than rejected, so the transaction remains valid
     * and is simply persisted uncategorized.
     *
     * Only expense/income carry a category; for everything else the prompt
     * instructs the model to emit null/empty, which resolves here to null.
     */
    protected function category(mixed $value): ?int
    {
        $name = $this->stringOrNull($value);
        if ($name === null) {
            return null;
        }

        $category = Category::query()
            ->where('name', $name)
            ->orWhere('slug', $name)
            ->first();

        return $category?->id;
    }

    /**
     * @throws IntentExtractionException
     */
    protected function transactionType(mixed $value): TransactionType
    {
        $value = $this->stringOrNull($value);
        if ($value === null) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, 'missing transaction_type');
        }

        try {
            return TransactionType::from($value);
        } catch (\ValueError $e) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, "invalid transaction_type: {$value}", $e);
        }
    }

    /**
     * @throws IntentExtractionException
     */
    protected function amount(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value >= 0 ? $value : throw $this->schema("negative amount: {$value}");
        }
        if (is_string($value) && preg_match('/^\d+$/', $value)) {
            return (int) $value;
        }
        if (is_float($value) && $value >= 0 && floor($value) === $value) {
            return (int) $value;
        }
        throw $this->schema('invalid amount');
    }

    /**
     * @throws IntentExtractionException
     */
    protected function counterparty(mixed $value): ?Counterparty
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value)) {
            throw $this->schema('counterparty must be object or null');
        }
        $name = $this->stringOrNull($value['name'] ?? null);
        // An empty name means "no counterparty" — the OpenAI variant emits
        // `null`, but the Gemini variant (whose JSON schema rejects nullable
        // types) is prompted to emit `{"name": "", "confidence": 0, ...}`
        // instead. Both must resolve to no counterparty (spec scenario
        // "Persian expense extracted"; confirmation spec: counterparty "if
        // any"), so a present-but-empty name is treated as absent, not malformed.
        if ($name === null) {
            return null;
        }

        return new Counterparty(
            name: $name,
            confidence: $this->confidence($value['confidence'] ?? 1.0),
            inferred: $this->bool($value['inferred'] ?? false, 'counterparty.inferred'),
        );
    }

    /**
     * @throws IntentExtractionException
     */
    protected function date(mixed $value, string $field): ?Carbon
    {
        $value = $this->stringOrNull($value);
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException $e) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, "invalid {$field}: {$value}", $e);
        }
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
            throw $this->schema('invalid confidence');
        }

        return $value;
    }

    /**
     * @return string[]
     *
     * @throws IntentExtractionException
     */
    protected function stringList(mixed $value, string $field): array
    {
        if (! is_array($value)) {
            throw $this->schema("{$field} must be an array");
        }
        $out = [];
        foreach ($value as $item) {
            $item = $this->stringOrNull($item);
            if ($item !== null) {
                $out[] = $item;
            }
        }

        return array_values($out);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, string>
     */
    protected function evidence(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $field => $status) {
            $status = $this->stringOrNull($status);
            if (is_string($field) && in_array($status, self::EVIDENCE_STATUSES, true)) {
                $out[$field] = $status;
            }
        }

        return $out;
    }

    /**
     * @throws IntentExtractionException
     */
    protected function bool(mixed $value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        throw $this->schema("{$field} must be boolean");
    }

    protected function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function schema(string $detail): IntentExtractionException
    {
        return new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, $detail);
    }
}
