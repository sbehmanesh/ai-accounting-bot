<?php

namespace App\DTOs;

/**
 * One piece of multimodal model input (spec: ai-intent-extraction).
 *
 * Discriminated by `$type`: `text`, `image` (base64), or `audio` (base64). The
 * audio path is sent straight to the model — there is no separate STT step
 * (Decision 2). New modalities are an additive factory + a provider mapping.
 */
final class ContentPart
{
    private function __construct(
        public readonly string $type,
        public readonly ?string $text,
        public readonly ?string $base64,
        public readonly ?string $mimeType,
    ) {
    }

    public static function text(string $text): self
    {
        return new self('text', $text, null, null);
    }

    public static function image(string $base64, string $mimeType = 'image/jpeg'): self
    {
        return new self('image', null, $base64, $mimeType);
    }

    public static function audio(string $base64, string $mimeType = 'audio/ogg'): self
    {
        return new self('audio', null, $base64, $mimeType);
    }
}
