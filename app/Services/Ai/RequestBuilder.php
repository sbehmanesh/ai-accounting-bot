<?php

namespace App\Services\Ai;

use App\Domain\Messaging\IncomingMessage;
use App\DTOs\AIRequest;
use App\DTOs\ContentPart;
use App\Enums\MediaType;
use App\Models\Media;
use Illuminate\Support\Facades\Storage;

/**
 * Builds a provider-neutral {@see AIRequest} from a normalized inbound message
 * and any downloaded media (Decision 2; spec: ai-intent-extraction no-STT).
 *
 * Text is kept in Persian for the model. Media bytes are read from the
 * `media-tmp` disk and base64-encoded into image/audio content parts so voice
 * goes straight to the model with no transcription stage. The resulting
 * modality ("text" / "image" / "audio") is exposed for telemetry.
 */
class RequestBuilder
{
    /**
     * @return array{0: AIRequest, 1: string} [request, request-type-for-telemetry]
     */
    public function build(IncomingMessage $message, ?Media $media = null, ?string $context = null): array
    {
        $parts = [];

        $text = $this->normalizeText($message->text);

        if ($media !== null) {
            $part = $this->mediaPart($media);
            if ($part !== null) {
                $parts[] = $part;
                // If the user sent bare media (no caption), nudge the model with
                // a short Persian hint about what it is looking at / hearing.
                if (($text === null || $text === '') && $part->type !== 'text') {
                    $text = $media->type === MediaType::Audio
                        ? 'یک پیام صوتی درباره یک تراکنش است.'
                        : 'یک عکس (احتمالاً رسید) درباره یک تراکنش است.';
                }
            }
        }

        if ($text !== null && $text !== '') {
            $parts[] = ContentPart::text($text);
        }

        $requestType = $this->requestType($media);

        return [new AIRequest($parts, $context), $requestType];
    }

    /**
     * Map the (possibly missing) media to the telemetry modality label.
     */
    protected function requestType(?Media $media): string
    {
        if ($media === null) {
            return 'text';
        }

        return $media->type === MediaType::Audio ? 'audio' : 'image';
    }

    /**
     * Trim/squash whitespace; text is otherwise left intact (Persian, including
     * Persian digits, which the model understands).
     */
    protected function normalizeText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        return $text === '' ? null : $text;
    }

    /**
     * Read the downloaded file and build the matching multimodal content part.
     */
    protected function mediaPart(Media $media): ?ContentPart
    {
        $disk = Storage::disk((string) config('messaging.media.disk', 'media-tmp'));

        if (! $disk->exists($media->storage_path)) {
            return null;
        }

        $base64 = base64_encode((string) $disk->get($media->storage_path));

        return $media->type === MediaType::Audio
            ? ContentPart::audio($base64, $media->mime_type ?? 'audio/ogg')
            : ContentPart::image($base64, $media->mime_type ?? 'image/jpeg');
    }
}
