<?php

namespace App\Console\Commands;

use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\Contracts\PlatformException;
use Illuminate\Console\Command;

/**
 * Base artisan command for bot webhook ops (Decision 15; spec: messaging-platforms
 * artisan scenarios).
 *
 * Concrete subclasses ({@see BotTelegram} and {@see BotBale}) configure the
 * platform and the webhook URL builder.
 */
abstract class BotCommand extends Command
{
    /**
     * The concrete MessagingPlatform instance for this bot.
     */
    abstract protected function platform(): MessagingPlatform;

    /**
     * The platform config key under `messaging.platforms.*` (e.g. 'telegram').
     */
    abstract protected function configKey(): string;

    /**
     * Build the fully-qualified webhook URL for this platform.
     */
    protected function webhookUrl(): string
    {
        $base = rtrim((string) config('messaging.webhook_base_url', config('app.url')), '/');
        $path = ltrim((string) config("messaging.platforms.{$this->configKey()}.webhook_path", ''), '/');

        return "{$base}/{$path}";
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        /** @var string $action */
        $action = $this->argument('action');

        return match ($action) {
            'webhook-set' => $this->setWebhook(),
            'webhook-remove' => $this->removeWebhook(),
            'test-connection' => $this->testConnection(),
            default => throw new \InvalidArgumentException("Unknown action: {$action}"),
        };
    }

    protected function setWebhook(): int
    {
        $this->components->info("Setting {$this->configKey()} webhook…");

        $url = $this->webhookUrl();
        $secret = config("messaging.platforms.{$this->configKey()}.webhook_secret");

        try {
            $result = $this->platform()->setWebhook($url, $secret ?: null);
            $this->components->info('Webhook set successfully.');
        } catch (PlatformException $e) {
            $this->components->error("Failed to set webhook: {$e->getMessage()}");

            return self::FAILURE;
        }

        // Show the confirmed webhook info.
        $this->showWebhookInfo();

        return self::SUCCESS;
    }

    protected function removeWebhook(): int
    {
        $this->components->info("Removing {$this->configKey()} webhook…");

        try {
            $this->platform()->deleteWebhook();
            $this->components->info('Webhook removed successfully.');
        } catch (PlatformException $e) {
            $this->components->error("Failed to remove webhook: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->showWebhookInfo();

        return self::SUCCESS;
    }

    protected function testConnection(): int
    {
        $this->components->info("Testing {$this->configKey()} bot connection…");

        try {
            $me = $this->platform()->getMe();
        } catch (PlatformException $e) {
            $this->components->error("Connection failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $id = $me['id'] ?? 'unknown';
        $username = $me['username'] ?? 'unknown';
        $firstName = $me['first_name'] ?? '';

        $this->components->twoColumnDetail('Bot ID', (string) $id);
        $this->components->twoColumnDetail('Username', "@{$username}");
        if ($firstName !== '') {
            $this->components->twoColumnDetail('Name', $firstName);
        }

        $this->components->info('Connection OK.');

        return self::SUCCESS;
    }

    /**
     * Fetch and display the current webhook registration status.
     */
    protected function showWebhookInfo(): void
    {
        try {
            $info = $this->platform()->getWebhookInfo();
        } catch (PlatformException) {
            $this->components->warn('Could not fetch webhook info.');

            return;
        }

        $this->components->twoColumnDetail('Webhook URL', (string) ($info['url'] ?? '—'));
        $this->components->twoColumnDetail('Has custom certificate', isset($info['has_custom_certificate']) ? ($info['has_custom_certificate'] ? 'yes' : 'no') : '—');
        $this->components->twoColumnDetail('Pending update count', (string) ($info['pending_update_count'] ?? 0));
        $this->components->twoColumnDetail('Last error date', (string) ($info['last_error_date'] ?? '—'));
        $this->components->twoColumnDetail('Last error message', (string) ($info['last_error_message'] ?? '—'));
    }
}
