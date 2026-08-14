<?php

namespace App\Services\Media;

use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\MediaRef;
use App\Enums\MediaType;
use App\Models\Media;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Downloads + validates inbound media and records the platform-neutral Media
 * row (Decision 12; spec: media-handling).
 *
 * Validation runs *before* the model ever sees the bytes. A cheap pre-pass
 * (declared MIME + per-modality feature flag) rejects obviously-unsupported
 * media without a download; after download the heavy checks run: declared MIME
 * vs `finfo` content sniff, size cap, audio duration cap, image dimension cap.
 * Disguised/oversized/unsupported media is rejected with a Persian message key;
 * the temp file is removed on rejection. Raw audio bytes are never logged —
 * only the Media reference.
 */
class MediaDownloader
{
    /**
     * Download, validate, and persist a Media record owned by the resolved user.
     *
     * @throws MediaValidationException
     */
    public function download(MessagingPlatform $platform, User $user, MediaRef $ref): Media
    {
        // Pre-pass: reject unsupported modality / declared MIME without downloading.
        $this->validateDeclared($ref);

        $diskName = (string) config('messaging.media.disk', 'media-tmp');
        $disk = Storage::disk($diskName);

        $storagePath = $platform->downloadMedia($ref);

        try {
            $absolute = $disk->path($storagePath);
            $size = $disk->size($storagePath);

            $sniffedMime = $this->sniffMime($absolute);
            $this->validateBytes($ref, $absolute, $size, $sniffedMime);

            $media = Media::create([
                'user_id' => $user->id,
                'platform' => $platform->platform(),
                'type' => $ref->type,
                'mime_type' => $sniffedMime ?? ($ref->mimeType ?? ($ref->type === MediaType::Image ? 'image/jpeg' : 'audio/ogg')),
                'size' => $size,
                'duration' => $ref->type === MediaType::Audio ? $ref->duration : null,
                'external_file_id' => $ref->fileId,
                'storage_path' => $storagePath,
                'metadata' => $this->metadata($ref, $absolute, $sniffedMime),
            ]);

            Log::channel('messaging')->info('Downloaded media', [
                'media_id' => $media->id,
                'user_id' => $user->id,
                'platform' => $platform->platform()->value,
                'type' => $ref->type->value,
                'mime' => $media->mime_type,
                'size' => $size,
            ]);

            return $media;
        } catch (MediaValidationException $e) {
            // Don't keep a rejected file on disk.
            $disk->delete($storagePath);

            Log::channel('messaging')->warning('Media rejected', [
                'user_id' => $user->id,
                'platform' => $platform->platform()->value,
                'type' => $ref->type->value,
                'declared_mime' => $ref->mimeType,
                'reason' => $e->messageKey,
            ]);

            throw $e;
        }
    }

    /**
     * Cheap pre-download checks using only MediaRef metadata.
     *
     * @throws MediaValidationException
     */
    protected function validateDeclared(MediaRef $ref): void
    {
        $modalityKey = $ref->type === MediaType::Image ? 'image' : 'audio';
        if (! (bool) config("ai.modalities.{$modalityKey}", true)) {
            throw new MediaValidationException('errors.'.($ref->type === MediaType::Image ? 'media_image_disabled' : 'media_audio_disabled'));
        }

        $limits = config("messaging.media.limits.{$ref->type->value}");
        $allowedMime = is_array($limits) ? ($limits['allowed_mime'] ?? []) : [];

        if ($ref->mimeType !== null && $ref->mimeType !== '') {
            $refMimeNotAllowed = collect($allowedMime)
                ->filter(fn($mime) => str_contains($ref->mimeType, $mime))
                ->isEmpty();
            if($refMimeNotAllowed){
                throw new MediaValidationException('errors.media_unsupported');
            }
        }
    }

    /**
     * Post-download byte-level checks.
     *
     * @throws MediaValidationException
     */
    protected function validateBytes(MediaRef $ref, string $absolute, int $size, ?string $sniffedMime): void
    {
        $limits = config("messaging.media.limits.{$ref->type->value}");
        if (! is_array($limits)) {
            throw new MediaValidationException('errors.media_unsupported');
        }

        $maxSize = (int) ($limits['max_size'] ?? PHP_INT_MAX);
        if ($ref->size > $maxSize) {
            throw new MediaValidationException('errors.media_too_large');
        }

        // Disguised MIME: the actual content must match the media category.
        if ($sniffedMime !== null && $sniffedMime !== '' && $sniffedMime !== 'application/octet-stream') {
            $expectedPrefix = $ref->type === MediaType::Image ? 'image/' : 'audio/';
            // Some containers sniff as video/ or application/ogg — accept if the
            // sniffed type is itself in the allowlist; otherwise require the prefix.
            if (! in_array($sniffedMime, $limits['allowed_mime'] ?? [], true) && ! str_starts_with($sniffedMime, $expectedPrefix)) {
                throw new MediaValidationException('errors.media_invalid');
            }
        }

        if ($ref->type === MediaType::Audio) {
            $maxDuration = (int) ($limits['max_duration_sec'] ?? PHP_INT_MAX);
            if ($ref->duration !== null && $ref->duration > $maxDuration) {
                throw new MediaValidationException('errors.media_too_large');
            }
        }

        if ($ref->type === MediaType::Image) {
            $info = @getimagesize($absolute);
            $maxWidth = (int) ($limits['max_width'] ?? PHP_INT_MAX);
            $maxHeight = (int) ($limits['max_height'] ?? PHP_INT_MAX);
            if ($info !== false && ((($info[0] ?? 0) > $maxWidth) || (($info[1] ?? 0) > $maxHeight))) {
                throw new MediaValidationException('errors.media_too_large');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function metadata(MediaRef $ref, string $absolute, ?string $sniffedMime): array
    {
        $metadata = [
            'declared_mime' => $ref->mimeType,
            'sniffed_mime' => $sniffedMime,
        ];

        if ($ref->type === MediaType::Image) {
            $info = @getimagesize($absolute);
            if ($info !== false) {
                $metadata['width'] = $info[0] ?? null;
                $metadata['height'] = $info[1] ?? null;
            }
        }

        return $metadata;
    }

    protected function sniffMime(string $absolute): ?string
    {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return null;
        }

        $mime = finfo_file($finfo, $absolute);
        finfo_close($finfo);

        return is_string($mime) && $mime !== '' ? $mime : null;
    }
}
