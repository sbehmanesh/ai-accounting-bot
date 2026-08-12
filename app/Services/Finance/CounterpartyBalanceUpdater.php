<?php

namespace App\Services\Finance;

use App\DTOs\TransactionIntent;
use App\Enums\TransactionType;
use App\Models\CounterpartyBalance;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies a confirmed transaction's effect on the lightweight per-counterparty
 * running balance (Decision 13; spec: transaction-confirmation balance scenario).
 *
 * `owed_to_user` is how much the counterparty owes this user; `owed_by_user` is
 * how much this user owes the counterparty. Loans increase the relevant side;
 * repayments decrease it, floored at zero. Only loan/repayment types move a
 * balance — expenses, income, and transfers simply persist as transactions.
 */
class CounterpartyBalanceUpdater
{
    /**
     * @throws \Throwable when the wrapped transaction fails.
     */
    public function apply(User $user, TransactionIntent $intent): ?CounterpartyBalance
    {
        if (! $intent->type->affectsCounterpartyBalance() || $intent->amount === null) {
            return null;
        }

        $name = $intent->counterparty?->name;
        if ($name === null || $name === '') {
            return null;
        }

        return DB::transaction(function () use ($user, $intent, $name): CounterpartyBalance {
            /** @var CounterpartyBalance $balance */
            $balance = CounterpartyBalance::query()
                ->where('user_id', $user->id)
                ->where('counterparty_name', $name)
                ->lockForUpdate()
                ->firstOrCreate(
                    ['user_id' => $user->id, 'counterparty_name' => $name],
                    ['owed_to_user' => 0, 'owed_by_user' => 0],
                );

            $balance = $this->mutate($balance, $intent->type, (int) $intent->amount);
            $balance->save();

            Log::channel('messaging')->info('Updated counterparty balance', [
                'user_id' => $user->id,
                'counterparty' => $name,
                'type' => $intent->type->value,
                'owed_to_user' => $balance->owed_to_user,
                'owed_by_user' => $balance->owed_by_user,
            ]);

            return $balance;
        });
    }

    protected function mutate(CounterpartyBalance $balance, TransactionType $type, int $amount): CounterpartyBalance
    {
        $balance->owed_to_user = (int) $balance->owed_to_user;
        $balance->owed_by_user = (int) $balance->owed_by_user;

        switch ($type) {
            case TransactionType::LoanGiven:
                $balance->owed_to_user += $amount;
                break;
            case TransactionType::LoanReceived:
                $balance->owed_by_user += $amount;
                break;
            case TransactionType::DebtRepayment:
                // The user pays down what they owe this counterparty.
                $balance->owed_by_user = max(0, $balance->owed_by_user - $amount);
                break;
            case TransactionType::ReceivableRepayment:
                // The counterparty pays back what they owe the user.
                $balance->owed_to_user = max(0, $balance->owed_to_user - $amount);
                break;
        }

        return $balance;
    }
}
