<?php

namespace App\DTOs;

/**
 * A request to the multimodal AI layer (spec: ai-intent-extraction).
 *
 * Carries the user's content parts (text + media) and optional conversation
 * context. The concrete provider composes the system prompt and routes the
 * parts to the model. The request is provider-neutral.
 */
final class AIRequest
{
    /**
     * @param  ContentPart[]  $parts
     */
    public function __construct(
        public readonly array $parts,
        public readonly ?string $context = null,
        public readonly string $locale = 'fa',
    ) {
    }

    /**
     * The media parts (image/audio) only, in order.
     *
     * @return ContentPart[]
     */
    public function mediaParts(): array
    {
        return array_values(array_filter(
            $this->parts,
            static fn (ContentPart $p): bool => $p->type !== 'text',
        ));
    }
}
