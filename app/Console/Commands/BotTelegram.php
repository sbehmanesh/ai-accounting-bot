<?php

namespace App\Console\Commands;

use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\Telegram\TelegramPlatform;

/**
 * Artisan ops for the Telegram bot (Decision 15; spec: messaging-platforms
 * artisan scenarios).
 *
 * Usage:
 *   php artisan bot:telegram webhook-set
 *   php artisan bot:telegram webhook-remove
 *   php artisan bot:telegram test-connection
 */
class BotTelegram extends BotCommand
{
    protected $signature = 'bot:telegram {action : webhook-set|webhook-remove|test-connection}';

    protected $description = 'Manage the Telegram bot webhook and test connectivity';

    public function __construct(
        private readonly TelegramPlatform $telegram,
    ) {
        parent::__construct();
    }

    protected function platform(): MessagingPlatform
    {
        return $this->telegram;
    }

    protected function configKey(): string
    {
        return 'telegram';
    }
}
