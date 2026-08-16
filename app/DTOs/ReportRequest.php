<?php

namespace App\DTOs;

use App\Enums\ReportKind;
use Carbon\Carbon;

/**
 * A validated report request parsed from model output (spec: report-request-
 * extraction "Structured report request"; Decision 3 — output is re-validated
 * by {@see \App\Domain\AI\ReportRequestValidator} before any query runs).
 *
 * Pure value object: constructing it never touches the database. The AI layer
 * produces it; the report-generation query layer consumes it. `from`/`to` are
 * already-resolved concrete Gregorian boundaries — period resolution happens in
 * the validator via {@see \App\Services\Reports\PeriodResolver}, not here.
 * Absent filters are null: the model is instructed never to fabricate filters,
 * and the validator leaves them null when absent.
 */
final class ReportRequest
{
    public function __construct(
        public readonly ReportKind $kind,
        public readonly ?Carbon $from = null,
        public readonly ?Carbon $to = null,
        public readonly ?int $categoryId = null,
        public readonly ?string $categoryName = null,
        public readonly ?string $counterpartyName = null,
        public readonly ?AmountCondition $amount = null,
       public readonly ?string $periodToken = null,
        public readonly ?int $limit = null,
   ) {}

    /**
     * Whether a period boundary is set (either side).
     */
    public function hasPeriod(): bool
    {
        return $this->from !== null || $this->to !== null;
    }

    /**
     * Whether a counterparty filter is present (selects the single-counterparty
     * debt-details form).
     */
    public function hasCounterparty(): bool
    {
        return $this->counterpartyName !== null && $this->counterpartyName !== '';
    }

    /**
     * Whether the model proposed a category at all. When true but
     * {@see $categoryId} is null the proposal was outside the seeded set — the
     * query layer answers that with an unknown-category result rather than an
     * unfiltered report (spec: filter resolution against owned data).
     */
    public function hasUnresolvedCategory(): bool
    {
        return $this->categoryName !== null && $this->categoryName !== ''
            && $this->categoryId === null;
    }

    /**
     * Serialize to the model-output schema shape. Dates become ISO date strings
     * so the persisted copy is re-validatable.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'period_token' => $this->periodToken,
            'from' => $this->from?->toDateString(),
            'to' => $this->to?->toDateString(),
            'category' => $this->categoryId,
            'category_name' => $this->categoryName,
            'counterparty' => $this->counterpartyName,
           'amount' => $this->amount?->toArray(),
            'limit' => $this->limit,
       ];
    }

    /**
     * Reconstruct a validated request from a stored array. The stored array is
     * already-resolved (from/to concrete); no period resolution runs here.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromValidatedArray(array $data): self
    {
        $amount = null;
        if (isset($data['amount']) && is_array($data['amount'])) {
            $op = $data['amount']['op'] ?? null;
            $min = isset($data['amount']['min']) ? (int) $data['amount']['min'] : null;
            $max = isset($data['amount']['max']) ? (int) $data['amount']['max'] : null;
            $amount = match ($op) {
                'over' => $min !== null ? AmountCondition::over($min) : null,
                'under' => $max !== null ? AmountCondition::under($max) : null,
                'range' => ($min !== null && $max !== null) ? AmountCondition::range($min, $max) : null,
                default => null,
            };
        }

        $from = isset($data['from']) && is_string($data['from']) && $data['from'] !== ''
            ? Carbon::parse($data['from'])->startOfDay() : null;
        $to = isset($data['to']) && is_string($data['to']) && $data['to'] !== ''
            ? Carbon::parse($data['to'])->endOfDay() : null;

        return new self(
            kind: ReportKind::from((string) ($data['kind'] ?? 'transaction_summary')),
            from: $from,
            to: $to,
            categoryId: isset($data['category']) && is_int($data['category']) ? $data['category'] : null,
            categoryName: isset($data['category_name']) && is_string($data['category_name']) && $data['category_name'] !== ''
                ? $data['category_name'] : null,
            counterpartyName: isset($data['counterparty']) && is_string($data['counterparty']) && $data['counterparty'] !== ''
                ? $data['counterparty'] : null,
            amount: $amount,
           periodToken: isset($data['period_token']) && is_string($data['period_token']) && $data['period_token'] !== ''
               ? $data['period_token'] : null,
            limit: isset($data['limit']) && (is_int($data['limit']) || (is_string($data['limit']) && $data['limit'] !== ''))
                ? (int) $data['limit'] : null,
       );
    }
}
