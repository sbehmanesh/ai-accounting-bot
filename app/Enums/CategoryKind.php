<?php

namespace App\Enums;

/**
 * Category kind (Decision 5; spec: transaction-categorization). Persisted as a
 * plain string so adding a case needs no migration.
 */
enum CategoryKind: string
{
    case Expense = 'expense';
    case Income = 'income';
}
