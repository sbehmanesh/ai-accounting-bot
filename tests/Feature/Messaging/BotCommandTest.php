<?php

namespace Tests\Feature\Messaging;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Artisan bot commands (spec: messaging-platforms artisan scenarios; Decision 15;
 * tasks 13.1–13.3).
 *
 * Tests Telegram and Bale bot:webhook-set, webhook-remove, and test-connection
 * against a mocked HTTP client.
 */
class BotCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'messaging.platforms.telegram.bot_token' => 'tg-test-token',
            'messaging.platforms.telegram.webhook_secret' => 'tg-secret',
            'messaging.platforms.bale.bot_token' => 'bale-test-token',
            'messaging.webhook_base_url' => 'https://example.com',
            'messaging.platforms.telegram.webhook_path' => 'webhooks/telegram',
            'messaging.platforms.bale.webhook_path' => 'webhooks/bale',
        ]);
    }

    // ---- bot:telegram -----------------------------------------------------------

    public function test_telegram_test_connection_prints_bot_info(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => [
                'id' => 123456,
                'username' => 'MyTestBot',
                'first_name' => 'My Test Bot',
            ]]),
        ]);

        $exitCode = Artisan::call('bot:telegram', ['action' => 'test-connection']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('123456', $output);
        $this->assertStringContainsString('@MyTestBot', $output);
        $this->assertStringContainsString('Connection OK', $output);
    }

    public function test_telegram_test_connection_with_invalid_token_exits_non_zero(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401),
        ]);

        $exitCode = Artisan::call('bot:telegram', ['action' => 'test-connection']);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Connection failed', $output);
    }

    public function test_telegram_webhook_set_round_trip(): void
    {
        Http::fakeSequence()
            ->push(['ok' => true, 'result' => ['description' => 'Webhook was set']]) // setWebhook
            ->push(['ok' => true, 'result' => [                               // getWebhookInfo
                'url' => 'https://example.com/webhooks/telegram',
                'has_custom_certificate' => false,
                'pending_update_count' => 0,
                'last_error_date' => null,
                'last_error_message' => null,
            ]]);

        $exitCode = Artisan::call('bot:telegram', ['action' => 'webhook-set']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Webhook set successfully', $output);
        $this->assertStringContainsString('https://example.com/webhooks/telegram', $output);
    }

    public function test_telegram_webhook_remove_round_trip(): void
    {
        Http::fakeSequence()
            ->push(['ok' => true, 'result' => ['description' => 'Webhook was deleted']]) // deleteWebhook
            ->push(['ok' => true, 'result' => [                                       // getWebhookInfo
                'url' => '',
                'has_custom_certificate' => false,
                'pending_update_count' => 0,
            ]]);

        $exitCode = Artisan::call('bot:telegram', ['action' => 'webhook-remove']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Webhook removed successfully', $output);
    }

    // ---- bot:bale ---------------------------------------------------------------

    public function test_bale_test_connection_prints_bot_info(): void
    {
        Http::fake([
            'tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => [
                'id' => 789,
                'username' => 'BaleTestBot',
                'first_name' => 'Bale Test',
            ]]),
        ]);

        $exitCode = Artisan::call('bot:bale', ['action' => 'test-connection']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('789', $output);
        $this->assertStringContainsString('@BaleTestBot', $output);
        $this->assertStringContainsString('Connection OK', $output);
    }

    public function test_bale_test_connection_with_invalid_token_exits_non_zero(): void
    {
        Http::fake([
            'tapi.bale.ai/*' => Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401),
        ]);

        $exitCode = Artisan::call('bot:bale', ['action' => 'test-connection']);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Connection failed', $output);
    }

    public function test_bale_webhook_set_round_trip(): void
    {
        Http::fakeSequence()
            ->push(['ok' => true, 'result' => ['description' => 'Webhook was set']]) // setWebhook
            ->push(['ok' => true, 'result' => [                               // getWebhookInfo
                'url' => 'https://example.com/webhooks/bale',
                'has_custom_certificate' => false,
                'pending_update_count' => 0,
            ]]);

        $exitCode = Artisan::call('bot:bale', ['action' => 'webhook-set']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Webhook set successfully', $output);
        $this->assertStringContainsString('https://example.com/webhooks/bale', $output);
    }

    public function test_bale_webhook_remove_round_trip(): void
    {
        Http::fakeSequence()
            ->push(['ok' => true, 'result' => ['description' => 'Webhook was deleted']]) // deleteWebhook
            ->push(['ok' => true, 'result' => [                                       // getWebhookInfo
                'url' => '',
                'has_custom_certificate' => false,
                'pending_update_count' => 0,
            ]]);

        $exitCode = Artisan::call('bot:bale', ['action' => 'webhook-remove']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Webhook removed successfully', $output);
    }

    public function test_bot_telegram_unknown_action_shows_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Artisan::call('bot:telegram', ['action' => 'invalid-action']);
    }
}
