<?php

namespace App\Console\Commands;

use App\Domain\Messaging\Bale\BalePlatform;
use App\Domain\Messaging\Contracts\MessagingPlatform;

/**
 * Artisan ops for the Bale bot (Decision 15; spec: messaging-platforms
 * artisan scenarios).
 *
 * Bale's setWebhook accepts only a URL (no secret_token), so the webhook-set
 * action omits the secret parameter. The webhook URL path should contain an
 * unguessable segment for security (Decision 6).
 *
 * Usage:
 *   php artisan bot:bale webhook-set
 *   php artisan bot:bale webhook-remove
 *   php artisan bot:bale test-connection
 */
class BotBale extends BotCommand
{
    protected $signature = 'bot:bale {action : webhook-set|webhook-remove|test-connection}';

    protected $description = 'Manage the Bale bot webhook and test connectivity';

    public function __construct(
        private readonly BalePlatform $bale,
    ) {
        parent::__construct();
    }

    protected function platform(): MessagingPlatform
    {
        return $this->bale;
    }

    protected function configKey(): string
    {
        return 'bale';
    }

    /**
     * Bale has no webhook secret, so we override to pass null.
     */
    protected function setWebhook(): int
    {
        $this->components->info('Setting Bale webhook…');

        $url = $this->webhookUrl();

        try {
            $result = $this->platform()->setWebhook($url, null);
            $this->components->info('Webhook set successfully.');
        } catch (PlatformException $e) {
            $this->components->error("Failed to set webhook: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->showWebhookInfo();

        return self::SUCCESS;
    }
}
