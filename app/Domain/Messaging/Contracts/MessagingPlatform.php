<?php

namespace App\Domain\Messaging\Contracts;

use App\Domain\Messaging\Bale\BalePlatform;
use App\Domain\Messaging\IncomingMessage;
use App\Domain\Messaging\InlineKeyboard;
use App\Domain\Messaging\MediaRef;
use App\Domain\Messaging\OutboundMessage;
use App\Domain\Messaging\ReplyKeyboard;
use App\Domain\Messaging\Telegram\TelegramPlatform;
use App\Enums\Platform;
use Illuminate\Http\Request;

/**
 * Platform-neutral messaging transport (Decision 5; spec: messaging-platforms
 * "Common messaging abstraction").
 *
 * Domain code depends only on this interface; {@see TelegramPlatform}
 * and {@see BalePlatform} are the two HTTP-client
 * implementations. Adding a platform is a new implementation + a Platform enum
 * case — no domain change.
 *
 * Every method returns the raw decoded platform response (an array) so callers
 * and tests can inspect it; outbound failures throw {@see PlatformException}.
 */
interface MessagingPlatform
{
    /**
     * Which platform this transport speaks.
     */
    public function platform(): Platform;

    /**
     * Edit a previously sent message's text. Removes the inline keyboard
     * (pass an empty InlineKeyboard to clear it). Bale and Telegram both
     * support the editMessageText method.
     *
     * @return array<string, mixed>
     */
    public function editMessageText(string $chatId, int $messageId, string $text, ?InlineKeyboard $keyboard = null): array;

    /**
     * Edit only the inline keyboard of a previously sent message.
     *
     * @return array<string, mixed>
     */
    public function editMessageReplyMarkup(string $chatId, int $messageId, ?InlineKeyboard $keyboard = null): array;

    /**
     * Verify the inbound webhook request is genuinely from this platform
     * (Decision 6). Returns false on any mismatch; the caller rejects + logs.
     */
    public function verifyWebhook(Request $request): bool;

    /**
     * Parse a raw platform update payload into the normalized representation,
     * or null if the update is unresolvable/sparse (caller logs + skips).
     *
     * @param  array<string, mixed>  $payload
     */
    public function parseUpdate(array $payload): ?IncomingMessage;

    /**
     * Download a media file to the configured media-tmp disk and return its
     * storage path (spec: media-handling).
     */
    public function downloadMedia(MediaRef $media): string;

    /**
     * Send a text message with an optional reply/inline keyboard.
     *
     * @return array<string, mixed>
     */
    public function sendText(string $chatId, string $text, ReplyKeyboard|InlineKeyboard|null $keyboard = null): array;

    /**
     * Send a richer outbound message.
     *
     * @return array<string, mixed>
     */
    public function sendMessage(OutboundMessage $message): array;

    /**
     * Acknowledge an inline button tap (stops the client's loading spinner).
     *
     * @return array<string, mixed>
     */
    public function answerCallback(string $callbackId, ?string $text = null): array;

    /**
     * Register the webhook with the platform. Telegram accepts a shared secret;
     * Bale ignores it (Decision 6).
     *
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, ?string $secret = null): array;

    /**
     * Remove the platform webhook.
     *
     * @return array<string, mixed>
     */
    public function deleteWebhook(): array;

    /**
     * Fetch the current webhook info from the platform.
     *
     * @return array<string, mixed>
     */
    public function getWebhookInfo(): array;

    /**
     * Fetch the bot identity (used by connection-test commands).
     *
     * @return array<string, mixed>
     */
    public function getMe(): array;
}
