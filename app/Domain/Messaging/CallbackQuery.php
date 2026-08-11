<?php

namespace App\Domain\Messaging;

/**
 * A button-tap delivered inline by the platform (spec: messaging-platforms
 * "Inline keyboard for confirmation"). `data` is the opaque callback_data we
 * embedded in the button (e.g. a pending-interaction token + action).
 */
final class CallbackQuery
{
    public function __construct(
        public readonly string $id,
        public readonly string $data,
        public readonly string $chatId,
        public readonly int|string $messageId,
        /** The external user id of whoever tapped. */
        public readonly ?string $fromExternalUserId = null,
    ) {
    }
}
