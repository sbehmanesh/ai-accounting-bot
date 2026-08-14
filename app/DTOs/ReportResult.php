<?php

namespace App\DTOs;

use App\Enums\ReportEmptyReason;
use App\Enums\ReportKind;
use App\Models\CounterpartyBalance;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * The result of running a validated {@see ReportRequest} against the user's
 * data (Decision 4). Read-only and fully materialized: rendering in
 * {@see \App\Services\Finance\TransactionSummary::forReport()} never queries.
 *
 * Which fields are populated depends on the kind:
 *  - TransactionList: `$rows` (≤20) + `$hasMore`
 *  - TransactionSummary: `$totalExpenses`/`$totalIncome` + `$categoryTotals`
 *  - DebtDetails: all-counterparty form → `$balances`; single-counterparty
 *    form → `$balance` + `$rows` (the loan/repayment history)
 *
 * `$emptyReason` explains an empty result for the renderer; null when there is
 * data to show.
 */
final class ReportResult
{
    /**
     * @param  Collection<int, Transaction>  $rows
     * @param  array<int, CategoryTotal>  $categoryTotals
     * @param  Collection<int, CounterpartyBalance>  $balances
     * @param  bool  $allTime  No period was requested — the report spans all of
     *                         the user's data; the renderer adds the note.
     * @param  ?string  $emptyName  The unresolved filter value (category or
     *                              counterparty name) when the empty reason is
     *                              unknown_category / unknown_counterparty.
     */
    public function __construct(
        public readonly ReportKind $kind,
        public readonly Collection $rows = new Collection(),
        public readonly bool $hasMore = false,
        public readonly ?int $totalExpenses = null,
        public readonly ?int $totalIncome = null,
        public readonly array $categoryTotals = [],
        public readonly ?CounterpartyBalance $balance = null,
        public readonly ?Collection $balances = null,
        public readonly ?ReportEmptyReason $emptyReason = null,
        public readonly bool $allTime = false,
        public readonly ?string $emptyName = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->emptyReason !== null;
    }
}
