<?php

namespace App\Services\Finance;

use App\DTOs\TransactionIntent;
use App\Models\CounterpartyBalance;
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
