<?php

namespace App\DTOs;

/**
 * One row of a summary report's per-category breakdown (spec:
 * report-generation "summary content"). Expense and income sides are carried
 * separately; the renderer omits sides that are zero.
 */
final class CategoryTotal
{
    public function __construct(
        public readonly ?int $categoryId,
        public readonly string $name,
        public readonly int $expense = 0,
        public readonly int $income = 0,
    ) {}

    /**
     * Sort weight: categories with movement on either side come first.
     */
    public function total(): int
    {
        return $this->expense + $this->income;
    }
}
