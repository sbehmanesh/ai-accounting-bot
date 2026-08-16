<?php

namespace App\Services\Reports;

use App\DTOs\CategoryTotal;
use App\DTOs\ReportRequest;
use App\DTOs\ReportResult;
use App\Enums\ReportEmptyReason;
use App\Enums\TransactionType;
use App\Models\CounterpartyBalance;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Runs a validated {@see ReportRequest} against the requesting user's data
 * (Decision 4; spec: report-generation).
 *
 * Every query is rooted at the user — `where('user_id', $user->id)` is the
 * query root, never a filter bolted on afterwards — so no filter combination
 * can leak another user's rows (privacy-by-scoping). Read-only: nothing in
 * here writes, and it is safe to call from any report pipeline.
 */
class ReportQuery
{
    /**
     * Maximum rows rendered in one message; one extra row is fetched to detect
     * "more than twenty matches" without a count query (Decision 4).
     */
    public const LIST_LIMIT = 20;

    /**
     * A bounded, most-recent-first transaction list. At most twenty rows are
     * returned; a twenty-first match sets `hasMore` so the renderer adds the
     * Persian narrow-the-period hint instead of truncating silently.
     */
    public function transactionList(User $user, ReportRequest $request): ReportResult
    {
        if ($request->hasUnresolvedCategory()) {
            return $this->empty($request->kind, ReportEmptyReason::UnknownCategory, $request->categoryName);
        }

       $rows = $this->filtered($user, $request)
           ->with('category')
           ->orderByDesc('transaction_date')
           ->orderByDesc('id')
            ->take(($request->limit ?? self::LIST_LIMIT) + 1)
           ->get();

       if ($rows->isEmpty()) {
           return $this->empty($request->kind, ReportEmptyReason::NoMatches, allTime: ! $request->hasPeriod());
       }

        $effectiveLimit = $request->limit ?? self::LIST_LIMIT;
        $hasMore = $rows->count() > $effectiveLimit;

       return new ReportResult(
           kind: $request->kind,
            rows: $hasMore ? $rows->take($effectiveLimit) : $rows,
           hasMore: $hasMore,
           allTime: ! $request->hasPeriod(),
       );
    }

    /**
     * Aggregate totals for the period: total expenses, total income, and a
     * per-category breakdown combining both sides. Categories with no movement
     * are omitted; a category filter narrows the breakdown but both grand
     * totals still come from the filtered set (spec: summary content).
     */
    public function transactionSummary(User $user, ReportRequest $request): ReportResult
    {
        if ($request->hasUnresolvedCategory()) {
            return $this->empty($request->kind, ReportEmptyReason::UnknownCategory, $request->categoryName);
        }

        $aggregates = (clone $this->filtered($user, $request))
            ->selectRaw('type, category_id, SUM(amount) as total')
            ->groupBy('type', 'category_id')
            ->get();

        if ($aggregates->isEmpty()) {
            return $this->empty($request->kind, ReportEmptyReason::NoMatches, allTime: ! $request->hasPeriod());
        }

        $totalExpenses = 0;
        $totalIncome = 0;
        /** @var array<int|null, array{expense: int, income: int, name: ?string}> $byCategory */
        $byCategory = [];

        foreach ($aggregates as $row) {
            $amount = (int) $row->total;
            $isExpense = $row->type === TransactionType::Expense;
            if (! $isExpense && $row->type !== TransactionType::Income) {
                continue; // loans/repayments/transfers are not spending or income
            }

            $isExpense ? $totalExpenses += $amount : $totalIncome += $amount;

            $categoryId = $row->category_id !== null ? (int) $row->category_id : null;
            $byCategory[$categoryId] ??= ['expense' => 0, 'income' => 0, 'name' => null];
            $isExpense
                ? $byCategory[$categoryId]['expense'] += $amount
                : $byCategory[$categoryId]['income'] += $amount;
        }

        $categoryTotals = $this->categoryTotals($byCategory);

        return new ReportResult(
            kind: $request->kind,
            totalExpenses: $totalExpenses,
            totalIncome: $totalIncome,
            categoryTotals: $categoryTotals,
            allTime: ! $request->hasPeriod(),
        );
    }

    /**
     * Debt details. Without a counterparty filter this is the all-counterparty
     * form: every {@see CounterpartyBalance} row the user owns. With one, it
     * resolves the name against the user's own counterparties — an unknown name
     * is answered, never guessed — and reports the outstanding balance plus the
     * underlying loan/repayment history.
     */
    public function debtDetails(User $user, ReportRequest $request): ReportResult
    {
        if ($request->hasCounterparty()) {
            return $this->singleCounterpartyDebt($user, $request);
        }

        $balances = CounterpartyBalance::query()
            ->where('user_id', $user->id)
            ->orderByDesc('owed_to_user')
            ->orderByDesc('owed_by_user')
            ->get();

        if ($balances->isEmpty()) {
            return $this->empty($request->kind, ReportEmptyReason::NoRelationship);
        }

        return new ReportResult(
            kind: $request->kind,
            balances: $balances,
        );
    }

    /**
     * @return Collection<int, Transaction>
     */
    private function singleCounterpartyDebt(User $user, ReportRequest $request): ReportResult
    {
        $balance = CounterpartyBalance::query()
            ->where('user_id', $user->id)
            ->where('counterparty_name', $request->counterpartyName)
            ->first();

        if ($balance === null) {
            return $this->empty($request->kind, ReportEmptyReason::UnknownCounterparty, $request->counterpartyName);
        }

        $history = Transaction::query()
            ->where('user_id', $user->id)
            ->where('counterparty', $request->counterpartyName)
            ->whereIn('type', array_map(
                static fn (TransactionType $t): string => $t->value,
                array_filter(TransactionType::cases(), static fn (TransactionType $t): bool => $t->isCounterpartyMovement()),
            ))
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->get();

        return new ReportResult(
            kind: $request->kind,
            rows: $history,
            balance: $balance,
        );
    }

    /**
     * The shared filter root: the user's rows narrowed by whatever filters the
     * request carries. Every report kind starts here so privacy scoping cannot
     * be forgotten on one path (Decision 4).
     *
     * @return \Illuminate\Database\Eloquent\Builder<Transaction>
     */
    private function filtered(User $user, ReportRequest $request)
    {
        $query = Transaction::query()->where('user_id', $user->id);

        if ($request->from !== null) {
            $query->where('transaction_date', '>=', $request->from->toDateString());
        }
        if ($request->to !== null) {
            $query->where('transaction_date', '<=', $request->to->toDateString());
        }
        if ($request->categoryId !== null) {
            $query->where('category_id', $request->categoryId);
        }
        if ($request->hasCounterparty()) {
            $query->where('counterparty', $request->counterpartyName);
        }
        if (($amount = $request->amount) !== null) {
            if ($amount->min !== null) {
                $query->where('amount', '>=', $amount->min);
            }
            if ($amount->max !== null) {
                $query->where('amount', '<=', $amount->max);
            }
        }

        return $query;
    }

    /**
     * Attach category names (seeded vocabulary) to the grouped sums. A null
     * category id renders as «بدون دسته» downstream (Decision 5).
     *
     * @param  array<int|null, array{expense: int, income: int, name: ?string}>  $byCategory
     * @return array<int, CategoryTotal>
     */
    private function categoryTotals(array $byCategory): array
    {
        $names = \App\Models\Category::query()
            ->whereIn('id', array_keys(array_filter(
                $byCategory,
                static fn ($key): bool => $key !== null,
                ARRAY_FILTER_USE_KEY,
            )))
            ->pluck('name', 'id');

        $totals = [];
        foreach ($byCategory as $categoryId => $sums) {
            if ($sums['expense'] === 0 && $sums['income'] === 0) {
                continue; // omit categories with no movement in the period
            }

            // PHP coerces a null array key to '' — normalize back so the
            // «بدون دسته» row carries a genuine null categoryId.
            $categoryId = ($categoryId === '' || $categoryId === null) ? null : (int) $categoryId;

            $totals[] = new CategoryTotal(
                categoryId: $categoryId,
                name: $categoryId !== null ? (string) $names->get($categoryId) : '',
                expense: $sums['expense'],
                income: $sums['income'],
            );
        }

        usort($totals, static fn (CategoryTotal $a, CategoryTotal $b): int => $b->total() <=> $a->total());

        return $totals;
    }

    private function empty(
        \App\Enums\ReportKind $kind,
        ReportEmptyReason $reason,
        ?string $emptyName = null,
        bool $allTime = false,
    ): ReportResult {
        return new ReportResult(kind: $kind, emptyReason: $reason, emptyName: $emptyName, allTime: $allTime);
    }
}
