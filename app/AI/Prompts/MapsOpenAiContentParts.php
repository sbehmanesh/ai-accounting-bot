<?php

namespace App\AI\Prompts;

use App\DTOs\ContentPart;

/**
 * Maps platform-neutral ContentParts to the OpenAI chat message content-part
 * shape — shared by every {@see \App\Domain\AI\Contracts\Prompt} (the mapping
 * is provider-level, identical across pipeline stages).
 */
trait MapsOpenAiContentParts
{
    /**
     * @return array<string, mixed>
     */
    public function toOpenAiContentPart(ContentPart $part): array
    {
        return match ($part->type) {
            'image' => [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:'.($part->mimeType ?? 'image/jpeg').';base64,'.($part->base64 ?? '')],
            ],
            'audio' => [
                'type' => 'input_audio',
                'input_audio' => [
                    'data' => (string) $part->base64,
                    'format' => $this->audioFormat($part->mimeType ?? 'audio/ogg'),
                ],
            ],
            default => ['type' => 'text', 'text' => (string) ($part->text ?? '')],
        };
    }

    /**
     * Map a MIME type to an OpenAI input_audio format token.
     */
    protected function audioFormat(string $mimeType): string
    {
        return match ($mimeType) {
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/m4a', 'audio/x-m4a' => 'm4a',
            default => 'ogg',
        };
    }
}
