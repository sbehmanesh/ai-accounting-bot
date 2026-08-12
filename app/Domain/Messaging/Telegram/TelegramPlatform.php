<?php

namespace App\Domain\Messaging\Telegram;

use App\Domain\Messaging\HttpBotPlatform;
use App\Domain\Messaging\InlineKeyboard;
use App\Domain\Messaging\ReplyKeyboard;
use App\Enums\Platform;
use Illuminate\Http\Request;

/**
 * Telegram Bot API transport over the Laravel HTTP client (Decision 5; spec:
 * messaging-platforms). Endpoint `https://api.telegram.org/bot<token>/<method>`;
 * webhook security is the `X-Telegram-Bot-Api-Secret-Token` shared secret
 * registered via setWebhook (Decision 6). Keyboards render to Telegram's bare
 * reply_markup shape.
 */
class TelegramPlatform extends HttpBotPlatform
{
    public function platform(): Platform
    {
        return Platform::Telegram;
    }

    public function verifyWebhook(Request $request): bool
    {
        $secret = config('messaging.platforms.telegram.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            // Fail closed: without a configured secret we cannot authenticate
            // Telegram and must not process the update.
            $this->logRejection('no webhook secret configured');

            return false;
        }

        $headerName = (string) config('messaging.platforms.telegram.secret_header', 'X-Telegram-Bot-Api-Secret-Token');
        $provided = $request->header($headerName);
        $provided = is_array($provided) ? ($provided[0] ?? null) : $provided;

        if (! is_string($provided) || ! hash_equals($secret, $provided)) {
            $this->logRejection('secret token mismatch');

            return false;
        }

        return true;
    }

    protected function apiBase(): string
    {
        return (string) config('messaging.platforms.telegram.api_base', 'https://api.telegram.org');
    }

    protected function token(): string
    {
        return (string) config('messaging.platforms.telegram.bot_token', '');
    }

    protected function renderKeyboard(ReplyKeyboard|InlineKeyboard $keyboard): array
    {
        if ($keyboard instanceof ReplyKeyboard) {
            if ($keyboard->isEmpty()) {
                return ['remove_keyboard' => true];
            }

            return [
                'keyboard' => $this->buttonRows($keyboard),
                'resize_keyboard' => $keyboard->resize,
                'one_time_keyboard' => $keyboard->oneTime,
            ];
        }

        return ['inline_keyboard' => $this->buttonRows($keyboard)];
    }
}
