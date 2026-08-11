<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Purge expired files from the ephemeral `media-tmp` disk (Decisions 8, 12; spec:
 * media-handling). Metadata + `external_file_id` remain in the `media` table so a
 * file can be re-fetched within the platform's validity window; only the local
 * temp bytes are removed after the configured retention window.
 */
class CleanupTempMedia extends Command
{
    protected $signature = 'media:cleanup {--hours= : override the retention window}';

    protected $description = 'Delete media-tmp files older than the retention window';

    public function handle(): int
    {
        $diskName = (string) config('messaging.media.disk', 'media-tmp');

        // Retention is configured in minutes; an explicit --hours override wins.
        $retentionMinutes = $this->option('hours') !== null
            ? ((int) $this->option('hours')) * 60
            : (int) config('messaging.media.retention_minutes', 60);

        $disk = Storage::disk($diskName);
        $cutoff = now()->subMinutes($retentionMinutes);

        $deleted = 0;
        foreach ($disk->allFiles() as $file) {
            if ($disk->lastModified($file) < $cutoff->getTimestamp()) {
                $disk->delete($file);
                $deleted++;
            }
        }

        Log::channel('messaging')->info('media:cleanup removed temp files', [
            'disk' => $diskName,
            'deleted' => $deleted,
            'retention_minutes' => $retentionMinutes,
        ]);

        $this->info("Deleted {$deleted} expired temp media file(s).");

        return self::SUCCESS;
    }
}
