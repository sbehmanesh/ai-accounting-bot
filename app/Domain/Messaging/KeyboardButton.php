<?php

namespace App\Domain\Messaging;

/**
 * A single keyboard button, platform-neutral (spec: messaging-platforms reply
 * and inline keyboards).
 *
 * A reply button carries only text. An inline button additionally carries
 * opaque `callbackData` delivered back to us when the user taps it.
 */
final class KeyboardButton
{
    public function __construct(
        public readonly string $text,
        public readonly ?string $callbackData = null,
    ) {
    }

    public static function text(string $text): self
    {
        return new self(text: $text);
    }

    public static function callback(string $text, string $callbackData): self
    {
        return new self(text: $text, callbackData: $callbackData);
    }

    /**
     * Whether this button is an inline (callback) button.
     */
    public function isCallback(): bool
    {
        return $this->callbackData !== null;
    }
}
