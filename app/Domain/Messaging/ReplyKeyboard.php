<?php

namespace App\Domain\Messaging;

/**
 * A reply (persistent) keyboard of text buttons (spec: messaging-platforms
 * "Reply keyboard"). Rendered by each platform to its own reply_markup shape.
 */
final class ReplyKeyboard
{
    /**
     * @param  list<list<KeyboardButton>>  $rows  Grid of buttons, row by row.
     * @param  bool  $resize  Ask the client to fit the keyboard to the buttons.
     * @param  bool  $oneTime  Hide the keyboard after the first tap.
     */
    public function __construct(
        public readonly array $rows,
        public readonly bool $resize = true,
        public readonly bool $oneTime = false,
    ) {
    }

    /**
     * Build a keyboard from a flat list of buttons, laid out N-per-row.
     *
     * @param  list<KeyboardButton>|list<string>  $buttons
     */
    public static function grid(array $buttons, int $perRow = 2): self
    {
        $normalized = array_map(
            static fn (KeyboardButton|string $b): KeyboardButton => is_string($b) ? KeyboardButton::text($b) : $b,
            $buttons,
        );

        $rows = array_chunk($normalized, max(1, $perRow));

        return new self(rows: array_values($rows));
    }

    /**
     * Remove the reply keyboard entirely (e.g. during a free-text edit flow).
     */
    public static function remove(): self
    {
        return new self(rows: []);
    }

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }
}
