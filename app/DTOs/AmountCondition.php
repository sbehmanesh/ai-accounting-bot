<?php

namespace App\DTOs;

/**
 * An amount filter on a report request (spec: report-request-extraction).
 *
 * One of: `over` (min only), `under` (max only), or `range` (both). Amounts are
 * Toman-denominated integers, normalized to the base currency by the validator
 * before this object is built. Pure value object.
 */
final class AmountCondition
{
    private function __construct(
        public readonly string $operator,
        public readonly ?int $min,
        public readonly ?int $max,
    ) {}

    public static function over(int $min): self
    {
        return new self('over', $min, null);
    }

    public static function under(int $max): self
    {
        return new self('under', null, $max);
    }

    public static function range(int $min, int $max): self
    {
        return new self('range', $min, $max);
    }

    public function isOver(): bool
    {
        return $this->operator === 'over';
    }

    public function isUnder(): bool
    {
        return $this->operator === 'under';
    }

    public function isRange(): bool
    {
        return $this->operator === 'range';
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'op' => $this->operator,
            'min' => $this->min,
            'max' => $this->max,
        ];
    }
}
