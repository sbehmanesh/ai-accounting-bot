<?php

namespace App\Domain\Messaging\Bale;

use App\Domain\Messaging\HttpBotPlatform;
use App\Domain\Messaging\InlineKeyboard;
use App\Domain\Messaging\ReplyKeyboard;
use App\Enums\Platform;
use Illuminate\Http\Request;

/**
 * Bale Bot API transport over the Laravel HTTP client (Decision 5; spec:
 * messaging-platforms). Endpoint `https://tapi.bale.ai/bot<token>/<method>` and
 * file downloads via `https://tapi.bale.ai/file/bot<token>/<path>`.
 *
 * Bale exposes no webhook shared-secret, so verification is structural
 * (unguessable route path + real Update shape) plus an optional IP allowlist
 * (Decision 6). Keyboards render to Bale's wrapped reply_markup shape
 * (`ReplyKeyboardMarkup` / `InlineKeyboardMarkup`).
 */
class BalePlatform extends HttpBotPlatform
{
    public function platform(): Platform
    {
        return Platform::Bale;
    }

    public function verifyWebhook(Request $request): bool
    {
        $allowlist = config('messaging.platforms.bale.ip_allowlist', []);
        $allowlist = is_array($allowlist) ? $allowlist : [];

        if (! $this->passesIpAllowlist($request, $allowlist)) {
            $this->logRejection('IP not on allowlist', ['ip' => $request->ip()]);

            return false;
        }

        // Structural validation that the payload is a real Bale Update.
        $payload = $request->input();

        if (! is_array($payload) || ! array_key_exists('update_id', $payload)) {
            $this->logRejection('missing update_id');

            return false;
        }

        if (! (isset($payload['message']) || isset($payload['callback_query']))) {
            $this->logRejection('no message or callback_query');

            return false;
        }

        return true;
    }

    protected function apiBase(): string
    {
        return (string) config('messaging.platforms.bale.api_base', 'https://tapi.bale.ai');
    }

    protected function token(): string
    {
        return (string) config('messaging.platforms.bale.bot_token', '');
    }

    protected function renderKeyboard(ReplyKeyboard|InlineKeyboard $keyboard): array
    {
        if ($keyboard instanceof ReplyKeyboard) {
            if ($keyboard->isEmpty()) {
                return ['ReplyKeyboardRemove' => ['remove_keyboard' => true]];
            }

            return [
                'ReplyKeyboardMarkup' => [
                    'keyboard' => $this->buttonRows($keyboard),
                    'resize_keyboard' => $keyboard->resize,
                    'one_time_keyboard' => $keyboard->oneTime,
                ],
            ];
        }

        return [
            'InlineKeyboardMarkup' => [
                'inline_keyboard' => $this->buttonRows($keyboard),
            ],
        ];
    }
}
