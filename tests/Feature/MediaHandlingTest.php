<?php

namespace Tests\Feature;

use App\Domain\Messaging\MediaRef;
use App\Enums\MediaType;
use App\Enums\Platform;
use App\Services\Media\MediaDownloader;
use App\Services\Media\MediaValidationException;
use App\Services\Messaging\PlatformRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Media handling (spec: media-handling).
 *
 * Verifies Telegram and Bale media converge to one Media shape, that the byte
 * validators reject oversized / disguised-MIME / unsupported / over-duration
 * files with Persian message keys, and that ownership is recorded on the
 * resolved user. Fixtures are built by hand (valid PNG + WAV) so the suite does
 * not depend on the GD extension.
 */
class MediaHandlingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media-tmp');

        config(['messaging.platforms.telegram.bot_token' => 'tg-token']);
        config(['messaging.platforms.bale.bot_token' => 'bale-token']);
    }

    public function test_telegram_image_converges_to_media_shape_and_is_owned_by_user(): void
    {
        $user = \App\Models\User::factory()->create();
        $png = $this->makePng();

        $this->fakeDownloads($png, 'photos/test.png');

        $media = $this->downloader()->download(
            $this->platform(Platform::Telegram),
            $user,
            new MediaRef(MediaType::Image, 'file-id-1', 'image/png'),
        );

        $this->assertSame($user->id, $media->user_id);
        $this->assertSame(Platform::Telegram, $media->platform);
        $this->assertSame(MediaType::Image, $media->type);
        $this->assertSame('image/png', $media->mime_type);
        $this->assertSame('file-id-1', $media->external_file_id);
        $this->assertNotEmpty($media->storage_path);
        $this->assertSame(strlen($png), $media->size);
        $this->assertNull($media->duration);
        Storage::disk('media-tmp')->assertExists($media->storage_path);
    }

    public function test_bale_image_converges_to_the_same_shape(): void
    {
        $user = \App\Models\User::factory()->create();
        $png = $this->makePng();

        $this->fakeDownloads($png, 'photos/test.png');

        $media = $this->downloader()->download(
            $this->platform(Platform::Bale),
            $user,
            new MediaRef(MediaType::Image, 'file-id-2', 'image/png'),
        );

        // Same fillable shape as Telegram; only the platform column differs.
        $this->assertSame(Platform::Bale, $media->platform);
        $this->assertSame(MediaType::Image, $media->type);
        $this->assertSame('image/png', $media->mime_type);
        $this->assertSame('file-id-2', $media->external_file_id);
        $this->assertNotEmpty($media->storage_path);
        $this->assertSame(strlen($png), $media->size);
    }

    public function test_oversized_image_is_rejected_and_temp_file_removed(): void
    {
        config(['messaging.media.limits.image.max_size' => 10]); // tiny cap

        $user = \App\Models\User::factory()->create();
        $this->fakeDownloads($this->makePng(), 'photos/test.png');

        try {
            $this->downloader()->download(
                $this->platform(Platform::Telegram),
                $user,
                new MediaRef(MediaType::Image, 'big', 'image/png'),
            );
            $this->fail('Expected MediaValidationException');
        } catch (MediaValidationException $e) {
            $this->assertSame('errors.media_too_large', $e->messageKey);
        }

        $this->assertDatabaseCount('media', 0);
        // The rejected temp file must not linger on disk.
        $this->assertSame(0, count(Storage::disk('media-tmp')->allFiles()));
    }

    public function test_disguised_mime_is_rejected(): void
    {
        $user = \App\Models\User::factory()->create();

        // Declared image/png, but the bytes are plain text.
        $this->fakeDownloads("not an image, just text\n", 'photos/fake.png');

        try {
            $this->downloader()->download(
                $this->platform(Platform::Telegram),
                $user,
                new MediaRef(MediaType::Image, 'fake', 'image/png'),
            );
            $this->fail('Expected MediaValidationException');
        } catch (MediaValidationException $e) {
            $this->assertSame('errors.media_invalid', $e->messageKey);
        }

        $this->assertDatabaseCount('media', 0);
    }

    public function test_unsupported_declared_mime_is_rejected_without_download(): void
    {
        $user = \App\Models\User::factory()->create();

        $calls = [];
        Http::fake(function (Request $request) use (&$calls) {
            $calls[] = $request->url();

            return Http::response(['ok' => true, 'result' => ['file_path' => 'docs/x.pdf']], 200);
        });

        try {
            $this->downloader()->download(
                $this->platform(Platform::Telegram),
                $user,
                new MediaRef(MediaType::Image, 'pdf', 'application/pdf'),
            );
            $this->fail('Expected MediaValidationException');
        } catch (MediaValidationException $e) {
            $this->assertSame('errors.media_unsupported', $e->messageKey);
        }

        $this->assertDatabaseCount('media', 0);
        // The pre-download check must reject before any platform hit.
        $fileCalls = array_values(array_filter($calls, static fn ($url) => str_contains($url, '/file/')));
        $this->assertSame([], $fileCalls);
    }

    public function test_audio_duration_cap_rejects_long_voice(): void
    {
        config(['messaging.media.limits.audio.max_duration_sec' => 5]);

        $user = \App\Models\User::factory()->create();
        $this->fakeDownloads($this->makeWav(800), 'voice/clip.wav');

        try {
            $this->downloader()->download(
                $this->platform(Platform::Telegram),
                $user,
                new MediaRef(MediaType::Audio, 'voice-1', 'audio/wav', null, 600),
            );
            $this->fail('Expected MediaValidationException');
        } catch (MediaValidationException $e) {
            $this->assertSame('errors.media_too_large', $e->messageKey);
        }

        $this->assertDatabaseCount('media', 0);
    }

    public function test_retention_cleanup_removes_bytes_but_keeps_media_record(): void
    {
        $user = \App\Models\User::factory()->create();
        $this->fakeDownloads($this->makePng(), 'photos/test.png');

        $media = $this->downloader()->download(
            $this->platform(Platform::Telegram),
            $user,
            new MediaRef(MediaType::Image, 'file-id-retention', 'image/png'),
        );

        Storage::disk('media-tmp')->assertExists($media->storage_path);

        // Backdate the file past retention, then run the cleanup command.
        $retention = (int) config('messaging.media.retention_minutes', 60);
        $old = now()->subMinutes($retention + 5)->getTimestamp();
        touch(Storage::disk('media-tmp')->path($media->storage_path), $old);

        $this->artisan('media:cleanup')->assertSuccessful();

        Storage::disk('media-tmp')->assertMissing($media->storage_path);

        // The Media row survives with its external_file_id + metadata intact.
        $this->assertDatabaseHas('media', [
            'id' => $media->id,
            'external_file_id' => 'file-id-retention',
        ]);
    }

    // ---- helpers ----------------------------------------------------------------

    private function downloader(): MediaDownloader
    {
        return $this->app->make(MediaDownloader::class);
    }

    private function platform(Platform $platform)
    {
        return $this->app->make(PlatformRegistry::class)->for($platform);
    }

    private function fakeDownloads(string $body, string $filePath): void
    {
        Http::fake(function (Request $request) use ($body, $filePath) {
            if (str_contains($request->url(), 'getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_path' => $filePath]], 200);
            }

            return Http::response($body, 200);
        });
    }

    /**
     * Build a valid 1x1 truecolour PNG without the GD extension.
     */
    private function makePng(): string
    {
        $signature = "\x89PNG\r\n\x1a\n";
        $ihdr = $this->pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0));
        // One scanline: filter byte (0) + one RGB pixel.
        $idat = $this->pngChunk('IDAT', gzcompress("\x00\xff\x00\x00"));
        $iend = $this->pngChunk('IEND', '');

        return $signature.$ihdr.$idat.$iend;
    }

    private function pngChunk(string $type, string $data): string
    {
        $crc = hash('crc32b', $type.$data, true);

        return pack('N', strlen($data)).$type.$data.$crc;
    }

    /**
     * Build a minimal valid PCM WAV of `$dataBytes` silence.
     */
    private function makeWav(int $dataBytes): string
    {
        $header = pack(
            'A4VA4A4VvvVVvvA4V',
            'RIFF',
            36 + $dataBytes,
            'WAVE',
            'fmt ',
            16,
            1,     // PCM
            1,     // mono
            8000,  // sample rate
            8000,  // byte rate
            1,     // block align
            8,     // bits per sample
            'data',
            $dataBytes,
        );

        return $header.str_repeat("\x00", $dataBytes);
    }
}
