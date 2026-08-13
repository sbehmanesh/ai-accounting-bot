<?php

namespace App\Domain\Messaging;

use App\Enums\MediaType;

/**
 * A reference to a piece of inbound media on a platform (spec: media-handling,
 * messaging-platforms "Inbound media and text parsing").
 *
 * Carries only what is needed to download + validate the bytes later — the
 * platform file identifier plus any metadata the platform reports inline. It is
 * platform-neutral: the same shape is produced for Telegram and Bale.
 */
final class MediaRef
{
    public function __construct(
        public readonly MediaType $type,
        public readonly string $fileId,
        public readonly ?string $mimeType = null,
        public readonly ?int $size = null,
        public readonly ?int $duration = null,
    ) {}

    public function __toString()
    {
        return 'MediaRef:('.PHP_EOL.
            '-fileId:'.$this->fileId.PHP_EOL.
            '-mimeType:'.$this->mimeType.PHP_EOL.
            '-size:'.$this->size.PHP_EOL.
            '-duration:'.$this->duration.PHP_EOL.
            '-type:'.$this->type->value.PHP_EOL.
            ')'.PHP_EOL;
    }
}
