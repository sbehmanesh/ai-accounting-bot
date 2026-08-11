<?php

namespace App\Services\Media;

use RuntimeException;

/**
 * Thrown when an inbound media file fails validation (spec: media-handling
 * "MIME and size validation" + "Safe media handling"). Carries a lang/fa
 * message key so the caller renders a friendly Persian reply and never exposes
 * internal details.
 */
class MediaValidationException extends RuntimeException
{
    public function __construct(
        public readonly string $messageKey,
        ?string $message = null,
    ) {
        parent::__construct($message ?? $messageKey);
    }
}
