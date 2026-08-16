<?php

namespace App\Domain\AI;

use App\Domain\AI\Contracts\Validator;
use App\DTOs\AmountCondition;
use App\DTOs\ReportRequest;
use App\Enums\ReportKind;
use App\Services\Reports\PeriodResolver;
use App\Services\Reports\ReportQuery;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;

/**
 * Re-validates a decoded report-extraction response and resolves its period
 * before any query runs (Decision 3; spec: report-request-extraction).
 *
 * The model may misbehave regardless of the json_schema guardrail; this is the
 * authoritative gate. It never queries the database — period resolution is pure
 * calendar arithmetic, amount is normalized to base-currency Toman integers, and
 * absent filters stay null (the model is instructed never to fabricate them,
 * and this gate enforces it). On any violation it throws
 * {@see IntentExtractionException} (schema kind) so the caller treats the
 * message as unroutable — no report query runs.
 */
class ReportRequestValidator implements Validator
{
    public function __construct(
        private readonly PeriodResolver $periods,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws IntentExtractionException
     */
    public function validate(array $data): ReportRequest
    {
        $kind = $this->kind($data['kind'] ?? null);
        $token = $this->periodToken($data['period_token'] ?? null);

        $from = $this->date($data['from'] ?? null, 'from');
        $to = $this->date($data['to'] ?? null, 'to');

        // Resolve the period token to concrete boundaries; `custom` honours
        // the caller-provided from/to, `none` (or null) yields no boundaries.
        $resolved = $this->periods->resolve($token, $from, $to);

        // The raw proposal is kept alongside the resolved id so the query layer
        // can tell "no category filter" from "proposed category not in the set".
        $categoryName = $this->stringOrNull($data['category'] ?? null);

       return new ReportRequest(
           kind: $kind,
           from: $resolved['from'],
           to: $resolved['to'],
           categoryId: $categoryName === null ? null : $this->categoryId($categoryName),
           categoryName: $categoryName,
           counterpartyName: $this->stringOrNull($data['counterparty'] ?? null),
           amount: $this->amount($data['amount'] ?? null),
           periodToken: $token,
            limit: $this->limit($data['limit'] ?? null),
       );
    }

    /**
     * @throws IntentExtractionException
     */
    protected function kind(mixed $value): ReportKind
    {
        $value = $this->stringOrNull($value);
        if ($value === null) {
            throw $this->schema('missing report kind');
        }

        try {
            return ReportKind::from($value);
        } catch (\ValueError $e) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, "invalid report kind: {$value}", $e);
        }
    }

    /**
     * @throws IntentExtractionException
     */
    protected function periodToken(mixed $value): ?string
    {
        $value = $this->stringOrNull($value);
        if ($value === null) {
            return null;
        }

        $allowed = ['today', 'this_week', 'this_month', 'last_month', 'this_year', 'custom', 'none'];
        if (! in_array($value, $allowed, true)) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, "invalid period_token: {$value}");
        }

        return $value;
    }

    /**
     * @throws IntentExtractionException
     */
    protected function date(mixed $value, string $field): ?Carbon
    {
        $value = $this->stringOrNull($value);
        if ($value === null) {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException $e) {
            throw new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, "invalid {$field}: {$value}", $e);
        }
    }

    /**
     * Resolve a proposed category name to a seeded Category row's id. Out-of-set
     * or unknown → null (the report request is still valid; spec:
     * report-generation "filter resolution against owned data" answers the
     * unresolved case downstream). No invention, no error.
     *
     * @throws IntentExtractionException
     */
    protected function categoryId(string $name): ?int
    {
        $category = \App\Models\Category::query()
            ->where('slug', $name)
            ->orWhere('name', $name)
            ->first();

        return $category?->id;
    }

    /**
     * @throws IntentExtractionException
     */
    protected function amount(mixed $value): ?AmountCondition
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value)) {
            throw $this->schema('amount must be object or null');
        }

        $op = $this->stringOrNull($value['op'] ?? null);
        $min = $this->intOrNull($value['min'] ?? null);
        $max = $this->intOrNull($value['max'] ?? null);

        return match ($op) {
            'over' => $min !== null ? AmountCondition::over($min) : throw $this->schema('amount.over requires min'),
            'under' => $max !== null ? AmountCondition::under($max) : throw $this->schema('amount.under requires max'),
            'range' => ($min !== null && $max !== null)
                ? AmountCondition::range($min, $max)
                : throw $this->schema('amount.range requires min and max'),
            null => null, // amount object present but no op — treat as absent
            default => throw $this->schema("invalid amount op: {$op}"),
        };
    }

    protected function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value)) {
            return (int) $value;
        }
        if (is_float($value) && $value >= 0 && floor($value) === $value) {
            return (int) $value;
        }

        return null;
    }

    protected function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Parse and cap the limit. Gemini emits 0 for "no limit" since its schema
     * rejects nullable types; 0 is converted to null. The value is capped at
     * ReportQuery::LIST_LIMIT (20) to prevent the model from requesting
     * unbounded results.
     */
    protected function limit(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $int = $this->intOrNull($value);
        if ($int === null) {
            return null;
        }

        // Gemini sentinel: 0 means "no limit".
        if ($int === 0) {
            return null;
        }

        return min($int, ReportQuery::LIST_LIMIT);
    }

    protected function schema(string $detail): IntentExtractionException
    {
        return new IntentExtractionException('errors.ai_malformed', IntentExtractionException::KIND_SCHEMA, $detail);
    }
}
