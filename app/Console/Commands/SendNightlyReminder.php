<?php

namespace App\Console\Commands;

use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\Contracts\PlatformException;
use App\Domain\Messaging\Telegram\TelegramPlatform;
use App\Domain\Messaging\Bale\BalePlatform;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends a nightly Persian reminder to users who haven't interacted with the
 * bot today (spec: nightly-reminder).
 *
 * Scheduled at 22:00 Asia/Tehran in routes/console.php.
 */
class SendNightlyReminder extends Command
{
    protected $signature = 'reminder:nightly';

    protected $description = 'Send nightly reminder to users with no activity today';

    public function __construct(
        private readonly TelegramPlatform $telegram,
        private readonly BalePlatform $bale,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $todayStart = Carbon::now('Asia/Tehran')->startOfDay();
        $dateKey = $todayStart->toDateString();

        $users = User::query()
            ->where(function ($query) use ($todayStart) {
                $query->whereNull('last_interaction_at')
                    ->orWhere('last_interaction_at', '<', $todayStart);
            })
            ->get();

        if ($users->isEmpty()) {
            $this->info('No users to remind — everyone has been active today.');

            return self::SUCCESS;
        }

        $this->info("Found {$users->count()} user(s) to remind.");

        $reminded = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($users as $user) {
            // Deduplication: at most one reminder per user per night.
            $cacheKey = "nightly_reminder:{$user->id}:{$dateKey}";
            if (Cache::has($cacheKey)) {
                $skipped++;
                continue;
            }

            $account = $user->messagingAccounts()->first();
            if ($account === null) {
                $this->warn("User {$user->id} has no messaging account — skipping.");
                $skipped++;
                continue;
            }

            $platform = $this->platformFor($account->platform->value);

            try {
                $platform->sendText(
                    $account->external_user_id,
                    __('messages.reminder.nightly'),
                );

                Cache::put($cacheKey, true, now()->addHours(24));
                $reminded++;
            } catch (PlatformException $e) {
                Log::channel('messaging')->warning('Nightly reminder failed for user', [
                    'user_id' => $user->id,
                    'platform' => $account->platform->value,
                    'error' => $e->getMessage(),
                ]);
                $failed++;
            }
        }

        $this->info("Reminders sent: {$reminded}, skipped: {$skipped}, failed: {$failed}.");

        return self::SUCCESS;
    }

    private function platformFor(string $platform): MessagingPlatform
    {
        return match ($platform) {
            'telegram' => $this->telegram,
            'bale' => $this->bale,
            default => throw new \InvalidArgumentException("Unknown platform: {$platform}"),
        };
    }
}
