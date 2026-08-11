<?php

namespace App\Domain\Messaging;

/**
 * A platform-neutral outbound message (spec: messaging-platforms). Carries the
 * target chat, the Persian text, and an optional reply or inline keyboard.
 */
final class OutboundMessage
{
    public function __construct(
        public readonly string $chatId,
        public readonly string $text,
        public readonly ReplyKeyboard|InlineKeyboard|null $keyboard = null,
        public readonly ?int $replyToMessageId = null,
        public readonly ?string $parseMode = null,
    ) {
    }

    public static function text(string $chatId, string $text): self
    {
        return new self(chatId: $chatId, text: $text);
    }
}
