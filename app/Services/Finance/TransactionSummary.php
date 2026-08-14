<?php

namespace App\Services\Finance;

use App\DTOs\CategoryTotal;
use App\DTOs\ReportResult;
use App\DTOs\TransactionIntent;
use App\Enums\ReportEmptyReason;
use App\Enums\ReportKind;
use App\Models\Category;
use App\Models\CounterpartyBalance;
use App\Models\Transaction;
use App\Models\User;
use App\Services\JalaliDate;
use App\Services\PersianDigits;

/**
 * Renders Persian user-facing summaries (spec: transaction-confirmation
 * "Confirmation request with inline keyboard" + "Basic counterparty balances";
 * spec: persian-localization).
 *
 * Amounts are rendered with Persian digits via {@see PersianDigits}; dates are
 * rendered in Jalali via {@see JalaliDate}. This is the only place transaction
 * text is composed, keeping the Persian UX centralized.
 */
class TransactionSummary
{
    public function __construct(
        private readonly PersianDigits $digits,
        private readonly JalaliDate $jalali,
    ) {}

    /**
     * The Persian confirmation summary for a proposed transaction.
     */
    public function forIntent(TransactionIntent $intent): string
    {
        $lines = [__('messages.confirmation.summary')];

        $lines[] = __('messages.confirmation.type_label').': '.__($intent->type->persianKey());

        if ($intent->categoryId !== null) {
            $category = Category::find($intent->categoryId)?->name;
            if ($category !== null) {
                $lines[] = __('messages.reporting.category_label').': '.$category;
            }
        }

        if ($intent->amount !== null) {
            $lines[] = __('messages.confirmation.amount_label').': '.$this->amount($intent->amount);
        }

        if ($intent->counterparty !== null) {
            $lines[] = __('messages.confirmation.counterparty').': '.$intent->counterparty->name;
        }

        $date = $intent->transactionDate ?? now();
        $lines[] = __('messages.confirmation.date_label').': '.$this->jalali->formatJalali($date);

        if ($intent->dueDate !== null) {
            $lines[] = __('messages.confirmation.due_date_label').': '.$this->jalali->formatJalali($intent->dueDate);
        }

        if ($intent->description !== null && $intent->description !== '') {
            $lines[] = __('messages.confirmation.description').': '.$intent->description;
        }

        return implode("\n", $lines);
    }

    /**
     * The Persian outstanding-balance summary for the /balance command.
     */
    public function forBalance(User $user): string
    {
        $balances = CounterpartyBalance::query()
            ->where('user_id', $user->id)
            ->where(static fn ($q) => $q->where('owed_to_user', '>', 0)->orWhere('owed_by_user', '>', 0))
            ->orderBy('counterparty_name')
            ->get();

        if ($balances->isEmpty()) {
            return __('messages.balance.title')."\n".__('messages.balance.no_balances');
        }

        $sections = [__('messages.balance.title')];

        $owedToYou = $balances->filter(fn (CounterpartyBalance $b) => $b->owed_to_user > 0);
        if ($owedToYou->isNotEmpty()) {
            $sections[] = __('messages.balance.owed_to_you');
            foreach ($owedToYou as $balance) {
                $sections[] = $this->balanceLine('owes', $balance->counterparty_name, (int) $balance->owed_to_user);
            }
        }

        $youOwe = $balances->filter(fn (CounterpartyBalance $b) => $b->owed_by_user > 0);
        if ($youOwe->isNotEmpty()) {
            $sections[] = __('messages.balance.you_owe');
            foreach ($youOwe as $balance) {
                $sections[] = $this->balanceLine('owed_by', $balance->counterparty_name, (int) $balance->owed_by_user);
            }
        }

        return implode("\n", $sections);
    }

    /**
     * Render a materialized {@see ReportResult} as a Persian message (spec:
     * persian-localization; Decision 6). The result carries everything needed —
     * rows, totals, balances, the empty reason — so rendering never queries.
     */
    public function forReport(User $user, ReportResult $result): string
    {
        if ($result->isEmpty()) {
            return $this->emptyReply($result);
        }

        return match ($result->kind) {
            ReportKind::TransactionList => $this->listReport($result),
            ReportKind::TransactionSummary => $this->summaryReport($result),
            ReportKind::DebtDetails => $this->debtReport($result),
        };
    }

    /**
     * Build the reply for an empty report, explaining why no rows matched.
     */
    private function emptyReply(ReportResult $result): string
    {
        $key = match ($result->emptyReason) {
            ReportEmptyReason::NoMatches => 'reporting.empty_no_matches',
            ReportEmptyReason::UnknownCategory => 'reporting.empty_unknown_category',
            ReportEmptyReason::UnknownCounterparty => 'reporting.empty_unknown_counterparty',
            ReportEmptyReason::NoRelationship => 'reporting.empty_no_relationship',
            default => 'reporting.empty_no_matches',
        };

        return (string) __("messages.{$key}", ['name' => $result->emptyName ?? '']);
    }

    /**
     * A bounded most-recent-first transaction list.
     */
    private function listReport(ReportResult $result): string
    {
        $lines = [__('messages.reporting.title_list')];

        foreach ($result->rows as $row) {
            $lines[] = $this->listRow($row);
        }

        if ($result->hasMore) {
            $lines[] = __('messages.reporting.narrowing_hint');
        }

        if ($result->allTime) {
            $lines[] = __('messages.reporting.all_time_note');
        }

        return implode("\n", $lines);
    }

    /**
     * One list row. A row with a counterparty gets the counterparty variant so
     * the lender/borrower is visible in the list.
     */
    private function listRow(Transaction $row): string
    {
        $category = $row->category?->name ?? __('messages.reporting.uncategorized');
        $replacements = [
            'date' => $this->jalali->formatJalali($row->transaction_date),
            'type' => __($row->type->persianKey()),
            'amount' => $this->amount((int) $row->amount),
            'category' => $category,
        ];

        if (! empty($row->counterparty)) {
            $replacements['counterparty'] = $row->counterparty;

            return (string) __('messages.reporting.list_row_counterparty', $replacements);
        }

        return (string) __('messages.reporting.list_row', $replacements);
    }

    /**
     * Aggregate totals and a per-category breakdown.
     */
    private function summaryReport(ReportResult $result): string
    {
        $lines = [
            __('messages.reporting.title_summary'),
            __('messages.reporting.total_expenses', ['amount' => $this->amount((int) $result->totalExpenses)]),
            __('messages.reporting.total_income', ['amount' => $this->amount((int) $result->totalIncome)]),
        ];

        if (! empty($result->categoryTotals)) {
            $lines[] = __('messages.reporting.by_category');
            foreach ($result->categoryTotals as $total) {
                $lines[] = $this->categoryLine($total);
            }
        }

        if ($result->allTime) {
            $lines[] = __('messages.reporting.all_time_note');
        }

        return implode("\n", $lines);
    }

    /**
     * One category breakdown line. The variant depends on which sides have
     * movement; «بدون دسته» is shown when the category id is null.
     */
    private function categoryLine(CategoryTotal $total): string
    {
        $name = $total->categoryId !== null && $total->name !== '' ? $total->name : __('messages.reporting.uncategorized');

        if ($total->expense > 0 && $total->income > 0) {
            return (string) __('messages.reporting.category_line', [
                'name' => $name,
                'expense' => $this->amount($total->expense),
                'income' => $this->amount($total->income),
            ]);
        }

        if ($total->expense > 0) {
            return (string) __('messages.reporting.category_line_expense', [
                'name' => $name,
                'amount' => $this->amount($total->expense),
            ]);
        }

        return (string) __('messages.reporting.category_line_income', [
            'name' => $name,
            'amount' => $this->amount($total->income),
        ]);
    }

    /**
     * Debt details: either the all-counterparty form or the single-counterparty
     * form with underlying loan/repayment history.
     */
    private function debtReport(ReportResult $result): string
    {
        if ($result->balances !== null) {
            return $this->allDebtReport($result->balances);
        }

        return $this->singleDebtReport($result);
    }

    /**
     * Every outstanding balance the user owns, split into "owes you" / "you owe".
     */
    private function allDebtReport($balances): string
    {
        $lines = [__('messages.reporting.title_debt_all')];

        foreach ($balances as $balance) {
            $lines[] = $this->debtLine($balance);
        }

        return implode("\n", $lines);
    }

    /**
     * One balance's outstanding line — owes you, you owe, or settled.
     */
    private function debtLine(CounterpartyBalance $balance): string
    {
        if ($balance->owed_to_user > 0) {
            return (string) __('messages.reporting.debt_owes_you', [
                'name' => $balance->counterparty_name,
                'amount' => $this->amount((int) $balance->owed_to_user),
            ]);
        }

        if ($balance->owed_by_user > 0) {
            return (string) __('messages.reporting.debt_you_owe', [
                'name' => $balance->counterparty_name,
                'amount' => $this->amount((int) $balance->owed_by_user),
            ]);
        }

        return (string) __('messages.reporting.debt_settled', ['name' => $balance->counterparty_name]);
    }

    /**
     * A single counterparty's balance + the loan/repayment history that built it.
     */
    private function singleDebtReport(ReportResult $result): string
    {
        $balance = $result->balance;
        $lines = [__('messages.reporting.title_debt_one', ['name' => $balance->counterparty_name])];

        $lines[] = $this->debtLine($balance);

        if ($result->rows->isNotEmpty()) {
            $lines[] = __('messages.reporting.debt_history');
            foreach ($result->rows as $row) {
                $lines[] = (string) __('messages.reporting.debt_history_row', [
                    'date' => $this->jalali->formatJalali($row->transaction_date),
                    'type' => __($row->type->persianKey()),
                    'amount' => $this->amount((int) $row->amount),
                ]);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Render an integer amount with Persian digits + the currency label.
     */
    protected function amount(int $amount): string
    {
        return $this->digits->formatAmount($amount).' '.__('messages.balance.currency');
    }

    /**
     * Render one balance line ("بدهکار: name — amount").
     */
    protected function balanceLine(string $key, string $name, int $amount): string
    {
        return (string) __("messages.balance.{$key}", [
            'name' => $name,
            'amount' => $this->amount($amount),
        ]);
    }
}
