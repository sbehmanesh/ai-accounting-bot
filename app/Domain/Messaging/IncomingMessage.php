<?php

namespace App\Domain\Messaging;

use App\Enums\Platform;

/**
 * The normalized, platform-neutral representation of an inbound update (spec:
 * messaging-platforms "Common messaging abstraction"). The domain layer consumes
 * exactly this object and never branches on platform.
 *
 * Either `text` and/or `media` are present for a normal message, or
 * `callbackQuery` is present for an inline button tap. Sparse/unresolvable
 * updates are rejected by the parser and never reach this object.
 */
final class IncomingMessage
{
    /**
     * @param  list<MediaRef>  $media
     */
    public function __construct(
        public readonly Platform $platform,
        public readonly string $externalUserId,
        public readonly string $chatId,
        public readonly int|string $messageId,
        public readonly ?string $text = null,
        public readonly array $media = [],
        public readonly ?string $username = null,
        public readonly ?string $displayName = null,
        public readonly int|string|null $replyToMessageId = null,
        public readonly ?CallbackQuery $callbackQuery = null,
    ) {
    }

    public function hasMedia(): bool
    {
        return $this->media !== [];
    }

    public function isCallback(): bool
    {
        return $this->callbackQuery !== null;
    }

    /**
     * The raw text command (e.g. "/start") in lowercase, or null.
     */
    public function command(): ?string
    {
        if ($this->text === null) {
            return null;
        }

        $trimmed = trim($this->text);
        if (! str_starts_with($trimmed, '/')) {
            return null;
        }

        // "/link ABCD" → "link"; " /help@bot " → "help".
        $first = strtok($trimmed, " \t\n\r@");

        return mb_strtolower(ltrim((string) $first, '/'));
    }
}
