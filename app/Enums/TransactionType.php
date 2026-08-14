<?php

namespace App\Enums;

/**
 * Transaction types (Decisions 1, 3; spec: ai-intent-extraction, transaction-confirmation).
 *
 * Designed to be extended: adding a new type is a new enum case plus handling in
 * the relevant actions, without altering the extraction-to-confirmation contract
 * for existing types. Persisted as a plain string so no migration is needed to
 * add cases.
 */
enum TransactionType: string
{
    case Expense = 'expense';
    case Income = 'income';
    case LoanGiven = 'loan_given';
    case LoanReceived = 'loan_received';
    case DebtRepayment = 'debt_repayment';
    case ReceivableRepayment = 'receivable_repayment';
    case Transfer = 'transfer';
    case Unknown = 'unknown';

    /**
     * Whether this type participates in counterparty balance tracking
     * (spec: transaction-confirmation balance scenario).
     */
    public function affectsCounterpartyBalance(): bool
    {
        return match ($this) {
            self::LoanGiven,
            self::LoanReceived,
            self::DebtRepayment,
            self::ReceivableRepayment => true,
            default => false,
        };
    }

    /**
     * Persian label (rendered via lang/fa/messages.php types catalog).
     */
    public function persianKey(): string
    {
        return "messages.types.{$this->value}";
    }

    /**
     * Whether this type is a counterparty-moving loan/repayment that should
     * surface in the debt-details report history.
     */
    public function isCounterpartyMovement(): bool
    {
        return $this === self::LoanGiven
            || $this === self::LoanReceived
            || $this === self::DebtRepayment
            || $this === self::ReceivableRepayment;
    }
}
