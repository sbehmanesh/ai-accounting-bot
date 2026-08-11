<?php

namespace App\Domain\Messaging;

/**
 * An inline keyboard of callback buttons attached to a message (spec:
 * messaging-platforms "Inline keyboard for confirmation"). Each tap delivers the
 * button's `callbackData` back through a CallbackQuery.
 */
final class InlineKeyboard
{
    /**
     * @param  list<list<KeyboardButton>>  $rows
     */
    public function __construct(
        public readonly array $rows,
    ) {
    }

    /**
     * @param  list<list<KeyboardButton>>|list<KeyboardButton>  $rows
     */
    public static function make(array $rows): self
    {
        // Accept either a pre-gridded [[a,b],[c]] or a flat [a,b,c] (1 per row).
        $gridded = [];
        foreach ($rows as $row) {
            if ($row instanceof KeyboardButton) {
                $gridded[] = [$row];
            } elseif (is_array($row)) {
                $gridded[] = array_values($row);
            }
        }

        return new self(rows: array_values($gridded));
    }
}
