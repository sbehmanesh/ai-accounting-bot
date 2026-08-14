<?php

namespace App\Enums;

/**
 * Report kinds (spec: report-request-extraction "Structured report request").
 *
 * Persisted as a plain string so adding a kind is a new enum case plus handling
 * in the query layer, without altering the extraction contract.
 */
enum ReportKind: string
{
    /** A bounded, most-recent-first list of transactions. */
    case TransactionList = 'transaction_list';

    /** Aggregate totals (expenses/income, per-category sums). */
    case TransactionSummary = 'transaction_summary';

    /** Per-counterparty loan/debt balances, optionally with history. */
    case DebtDetails = 'debt_details';
}
