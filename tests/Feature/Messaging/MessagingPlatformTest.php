<?php

namespace Tests\Feature\Messaging;

use App\Domain\Messaging\Bale\BalePlatform;
use App\Domain\Messaging\InlineKeyboard;
use App\Domain\Messaging\KeyboardButton;
use App\Domain\Messaging\ReplyKeyboard;
use App\Domain\Messaging\Telegram\TelegramPlatform;
use App\Enums\MediaType;
use App\Enums\Platform;
use App\Services\Messaging\PlatformRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Telegram + Bale parsing, rendering, and signature verification
 * (spec: messaging-platforms parsing + signature scenarios).
 */
class MessagingPlatformTest extends TestCase
{
    use RefreshDatabase;

    private function telegram(): TelegramPlatform
    {
        return app(TelegramPlatform::class);
    }

    private function bale(): BalePlatform
    {
        return app(BalePlatform::class);
    }

    public function test_telegram_parses_a_text_message(): void
    {
        $payload = $this->telegramTextUpdate();

        $msg = $this->telegram()->parseUpdate($payload);

        $this->assertNotNull($msg);
        $this->assertSame(Platform::Telegram, $msg->platform);
        $this->assertSame('123', $msg->externalUserId);
        $this->assertSame('456', $msg->chatId);
        $this->assertSame('سلام', $msg->text);
        $this->assertSame('sina', $msg->username);
        $this->assertSame('Sina Rezaei', $msg->displayName);
        $this->assertFalse($msg->hasMedia());
    }

    public function test_telegram_parses_a_voice_message(): void
    {
        $payload = $this->telegramTextUpdate();
        unset($payload['message']['text']);
        $payload['message']['voice'] = [
            'file_id' => 'voice-1',
            'mime_type' => 'audio/ogg',
            'duration' => 7,
            'file_size' => 12345,
        ];

        $msg = $this->telegram()->parseUpdate($payload);

        $this->assertNotNull($msg);
        $this->assertTrue($msg->hasMedia());
        $this->assertCount(1, $msg->media);
        $this->assertSame(MediaType::Audio, $msg->media[0]->type);
        $this->assertSame('voice-1', $msg->media[0]->fileId);
        $this->assertSame(7, $msg->media[0]->duration);
    }

    public function test_telegram_parses_a_photo_with_caption(): void
    {
        $payload = $this->telegramTextUpdate();
        unset($payload['message']['text']);
        $payload['message']['caption'] = 'رسید خرید';
        $payload['message']['photo'] = [
            ['file_id' => 's', 'file_size' => 100],
            ['file_id' => 'm', 'file_size' => 500],
            ['file_id' => 'l', 'file_size' => 900], // largest last
        ];

        $msg = $this->telegram()->parseUpdate($payload);

        $this->assertNotNull($msg);
        $this->assertSame('رسید خرید', $msg->text);
        $this->assertCount(1, $msg->media);
        $this->assertSame(MediaType::Image, $msg->media[0]->type);
        $this->assertSame('l', $msg->media[0]->fileId);
        $this->assertSame(900, $msg->media[0]->size);
    }

    public function test_telegram_parses_a_callback_query(): void
    {
        $payload = [
            'update_id' => 9,
            'callback_query' => [
                'id' => 'cb1',
                'data' => 'tx|confirm|token-abc',
                'from' => ['id' => 123, 'first_name' => 'Sina'],
                'message' => ['message_id' => 42, 'chat' => ['id' => 456]],
            ],
        ];

        $msg = $this->telegram()->parseUpdate($payload);

        $this->assertNotNull($msg);
        $this->assertTrue($msg->isCallback());
        $this->assertSame('cb1', $msg->callbackQuery->id);
        $this->assertSame('tx|confirm|token-abc', $msg->callbackQuery->data);
        $this->assertSame('456', $msg->callbackQuery->chatId);
    }

    public function test_bale_parses_a_text_message(): void
    {
        $payload = $this->telegramTextUpdate(); // Bale mirrors the Telegram shape

        $msg = $this->bale()->parseUpdate($payload);

        $this->assertNotNull($msg);
        $this->assertSame(Platform::Bale, $msg->platform);
        $this->assertSame('123', $msg->externalUserId);
        $this->assertSame('سلام', $msg->text);
    }

    public function test_unresolvable_or_sparse_update_is_skipped(): void
    {
        $telegram = $this->telegram();

        // No `from` — cannot resolve an identity.
        $this->assertNull($telegram->parseUpdate([
            'update_id' => 1,
            'message' => ['message_id' => 1, 'chat' => ['id' => 1], 'text' => 'hi'],
        ]));

        // No recognized content.
        $this->assertNull($telegram->parseUpdate([
            'update_id' => 2,
            'message' => ['message_id' => 2, 'from' => ['id' => 1], 'chat' => ['id' => 1]],
        ]));

        // Unknown update type.
        $this->assertNull($telegram->parseUpdate(['update_id' => 3, 'edited_message' => []]));

        // Empty payload.
        $this->assertNull($telegram->parseUpdate([]));
    }

    public function test_telegram_renders_bare_reply_markup(): void
    {
        $kb = ReplyKeyboard::grid(['📚 راهنما', '💰 باقی‌مانده', '✖️ لغو'], perRow: 2);

        $rendered = $this->renderPrivate($this->telegram(), $kb);

        $this->assertArrayHasKey('keyboard', $rendered);
        $this->assertTrue($rendered['resize_keyboard']);
        $this->assertCount(2, $rendered['keyboard']);
        $this->assertSame('📚 راهنما', $rendered['keyboard'][0][0]['text']);
    }

    public function test_telegram_renders_inline_keyboard(): void
    {
        $kb = InlineKeyboard::make([
            [KeyboardButton::callback('✅ تأیید', 'confirm'), KeyboardButton::callback('✖️ لغو', 'cancel')],
        ]);

        $rendered = $this->renderPrivate($this->telegram(), $kb);

        $this->assertArrayHasKey('inline_keyboard', $rendered);
        $this->assertSame('confirm', $rendered['inline_keyboard'][0][0]['callback_data']);
        $this->assertSame('✖️ لغو', $rendered['inline_keyboard'][0][1]['text']);
    }

    public function test_bale_renders_bare_reply_markup(): void
    {
        $kb = ReplyKeyboard::grid(['📚 راهنما', '💰 باقی‌مانده', '✖️ لغو'], perRow: 2);

        $rendered = $this->renderPrivate($this->bale(), $kb);

        // Bale accepts the same bare reply_markup shape as Telegram.
        $this->assertArrayHasKey('keyboard', $rendered);
        $this->assertTrue($rendered['resize_keyboard']);
        $this->assertCount(2, $rendered['keyboard']);
        $this->assertSame('📚 راهنما', $rendered['keyboard'][0][0]['text']);
    }

    public function test_bale_renders_inline_keyboard(): void
    {
        $kb = InlineKeyboard::make([
            [KeyboardButton::callback('✅ تأیید', 'confirm')],
        ]);

        $rendered = $this->renderPrivate($this->bale(), $kb);

        $this->assertArrayHasKey('inline_keyboard', $rendered);
        $this->assertSame('confirm', $rendered['inline_keyboard'][0][0]['callback_data']);
    }

    public function test_telegram_accepts_a_correctly_signed_webhook(): void
    {
        config(['messaging.platforms.telegram.webhook_secret' => 's3cr3t']);
        $request = $this->makeJsonRequest(['update_id' => 1]);
        $request->headers->set('X-Telegram-Bot-Api-Secret-Token', 's3cr3t');

        $this->assertTrue($this->telegram()->verifyWebhook($request));
    }

    public function test_telegram_rejects_missing_or_wrong_secret(): void
    {
        config(['messaging.platforms.telegram.webhook_secret' => 's3cr3t']);

        $noHeader = $this->makeJsonRequest(['update_id' => 1]);
        $this->assertFalse($this->telegram()->verifyWebhook($noHeader));

        $wrong = $this->makeJsonRequest(['update_id' => 1]);
        $wrong->headers->set('X-Telegram-Bot-Api-Secret-Token', 'nope');
        $this->assertFalse($this->telegram()->verifyWebhook($wrong));
    }

    public function test_telegram_rejects_when_no_secret_configured(): void
    {
        config(['messaging.platforms.telegram.webhook_secret' => null]);

        $request = $this->makeJsonRequest(['update_id' => 1]);
        $request->headers->set('X-Telegram-Bot-Api-Secret-Token', 'anything');

        $this->assertFalse($this->telegram()->verifyWebhook($request));
    }

    public function test_bale_rejects_non_structural_payload(): void
    {
        $missingId = $this->makeJsonRequest(['message' => ['text' => 'hi']]);
        $this->assertFalse($this->bale()->verifyWebhook($missingId));

        $noMessage = $this->makeJsonRequest(['update_id' => 1]);
        $this->assertFalse($this->bale()->verifyWebhook($noMessage));
    }

    public function test_bale_accepts_structural_payload_without_allowlist(): void
    {
        $request = $this->makeJsonRequest([
            'update_id' => 1,
            'message' => ['message_id' => 1, 'from' => ['id' => 9], 'chat' => ['id' => 9], 'text' => 'hi'],
        ]);

        $this->assertTrue($this->bale()->verifyWebhook($request));
    }

    public function test_bale_enforces_ip_allowlist(): void
    {
        config(['messaging.platforms.bale.ip_allowlist' => ['5.6.7.8']]);

        $blocked = $this->makeJsonRequest($this->structuralBalePayload());
        $blocked->server->set('REMOTE_ADDR', '1.2.3.4');
        $this->assertFalse($this->bale()->verifyWebhook($blocked));

        $allowed = $this->makeJsonRequest($this->structuralBalePayload());
        $allowed->server->set('REMOTE_ADDR', '5.6.7.8');
        $this->assertTrue($this->bale()->verifyWebhook($allowed));
    }

    public function test_platform_registry_resolves_each_platform(): void
    {
        $registry = app(PlatformRegistry::class);

        $this->assertSame(Platform::Telegram, $registry->for(Platform::Telegram)->platform());
        $this->assertSame(Platform::Bale, $registry->for(Platform::Bale)->platform());

        $registry->setActive(Platform::Telegram);
        $this->assertSame(Platform::Telegram, $registry->activePlatform());
    }

    // ---- helpers ----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function telegramTextUpdate(): array
    {
        return [
            'update_id' => 1,
            'message' => [
                'message_id' => 10,
                'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Sina', 'last_name' => 'Rezaei', 'username' => 'sina'],
                'chat' => ['id' => 456, 'type' => 'private'],
                'text' => 'سلام',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function structuralBalePayload(): array
    {
        return [
            'update_id' => 1,
            'message' => ['message_id' => 1, 'from' => ['id' => 9], 'chat' => ['id' => 9], 'text' => 'hi'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeJsonRequest(array $payload): Request
    {
        return Request::create(
            '/webhooks/telegram',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload) ?: '',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function renderPrivate(TelegramPlatform|BalePlatform $platform, ReplyKeyboard|InlineKeyboard $kb): array
    {
        $ref = new \ReflectionClass($platform);
        $method = $ref->getMethod('renderKeyboard');
        $method->setAccessible(true);

        /** @var array<string, mixed> $result */
        $result = $method->invoke($platform, $kb);

        return $result;
    }
}
