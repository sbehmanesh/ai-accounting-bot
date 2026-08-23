<?php

namespace App\Domain\Messaging;

use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\Contracts\PlatformException;
use App\Enums\MediaType;
use App\Enums\Platform;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shared HTTP-client implementation for Telegram-shaped bot APIs (Decision 5).
 *
 * Telegram (`https://api.telegram.org/bot<token>/<method>`) and Bale
 * (`https://tapi.bale.ai/bot<token>/<method>`) share the same method surface
 * and update shape, so the call/parse/download/send mechanics live here once.
 * Each concrete platform configures its endpoint + token and renders its own
 * `reply_markup` shape (Telegram bare; Bale wrapped).
 */
abstract class HttpBotPlatform implements MessagingPlatform
{
    public function parseUpdate(array $payload): ?IncomingMessage
    {
        $updateId = $payload['update_id'] ?? null;

        // Callback-query path (inline button tap).
        if (isset($payload['callback_query']) && is_array($payload['callback_query'])) {
            return $this->parseCallbackQuery($payload['callback_query'], $updateId);
        }

        // Message path (text / voice / audio / photo + caption).
        if (isset($payload['message']) && is_array($payload['message'])) {
            return $this->parseMessage($payload['message'], $updateId);
        }

        // Edited messages and other update types are out of scope for the MVP.
        return null;
    }

    public function downloadMedia(MediaRef $media): string
    {
        $file = $this->call('getFile', ['file_id' => $media->fileId]);
        $filePath = $file['file_path'] ?? null;

        if (! is_string($filePath) || $filePath === '') {
            throw PlatformException::notOk($this->platform()->value, 'getFile', 'no file_path in response');
        }

        $url = rtrim($this->apiBase(), '/').'/file/bot'.$this->token().'/'.$filePath;

        try {
            $contents = Http::timeout($this->timeout())
                ->connectTimeout($this->timeout())
                ->get($url)
                ->throw()
                ->body();
        } catch (ConnectionException|RequestException $e) {
            throw PlatformException::requestFailed($this->platform()->value, 'getFile(download)', $e->getMessage());
        }

        $disk = Storage::disk((string) config('messaging.media.disk', 'media-tmp'));
        $path = $this->storagePath($media, $filePath);
        $disk->put($path, $contents);

        return $path;
    }

    public function sendText(string $chatId, string $text, ReplyKeyboard|InlineKeyboard|null $keyboard = null): array
    {
        return $this->sendMessage(new OutboundMessage(
            chatId: $chatId,
            text: $text,
            keyboard: $keyboard,
        ));
    }

    public function sendMessage(OutboundMessage $message): array
    {
        $params = [
            'chat_id' => $message->chatId,
            'text' => $message->text,
        ];

        if ($message->parseMode !== null) {
            $params['parse_mode'] = $message->parseMode;
        }
        if ($message->replyToMessageId !== null) {
            $params['reply_to_message_id'] = $message->replyToMessageId;
        }
        if ($message->keyboard !== null) {
            $params['reply_markup'] = $this->renderKeyboard($message->keyboard);
        }

        return $this->call('sendMessage', $params);
    }

    public function answerCallback(string $callbackId, ?string $text = null): array
    {
        $params = ['callback_query_id' => $callbackId];
        if ($text !== null) {
            $params['text'] = $text;
        }

        return $this->call('answerCallbackQuery', $params);
    }

    public function editMessageText(string $chatId, int $messageId, string $text, ?InlineKeyboard $keyboard = null): array
    {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
        ];

        if ($keyboard !== null) {
            if ($keyboard->rows === []) {
                // Remove the inline keyboard entirely.
                $params['reply_markup'] = ['inline_keyboard' => []];
            } else {
                $params['reply_markup'] = $this->renderKeyboard($keyboard);
            }
        }

        return $this->call('editMessageText', $params);
    }

    public function editMessageReplyMarkup(string $chatId, int $messageId, ?InlineKeyboard $keyboard = null): array
    {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
        ];

        if ($keyboard !== null) {
            $params['reply_markup'] = $this->renderKeyboard($keyboard);
        } else {
            // Remove the inline keyboard entirely.
            $params['reply_markup'] = ['inline_keyboard' => []];
        }

        return $this->call('editMessageReplyMarkup', $params);
    }

    public function setWebhook(string $url, ?string $secret = null): array
    {
        $params = [
            'url' => $url,
            'allowed_updates' => $this->allowedUpdates(),
        ];

        if ($secret !== null) {
            $params['secret_token'] = $secret;
        }

        Log::channel('webhooks')->info('Setting webhook', [
            'platform' => $this->platform()->value,
            'url' => $url,
            'has_secret' => $secret !== null,
        ]);

        return $this->call('setWebhook', $params);
    }

    public function deleteWebhook(): array
    {
        Log::channel('webhooks')->info('Removing webhook', [
            'platform' => $this->platform()->value,
        ]);

        return $this->call('deleteWebhook');
    }

    public function getWebhookInfo(): array
    {
        Log::channel('webhooks')->info('Fetching webhook info', [
            'platform' => $this->platform()->value,
        ]);

        return $this->call('getWebhookInfo');
    }

    public function getMe(): array
    {
        Log::channel('webhooks')->info('Testing bot connection', [
            'platform' => $this->platform()->value,
        ]);

        return $this->call('getMe');
    }

    /**
     * POST to `<apiBase>/bot<token>/<method>` and return the `result` payload.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws PlatformException
     */
    protected function call(string $method, array $params = []): array
    {
        $token = $this->token();
        if ($token === '' || $token === '0') {
            throw PlatformException::requestFailed($this->platform()->value, $method, 'no bot token configured');
        }

        $url = rtrim($this->apiBase(), '/').'/bot'.$token.'/'.$method;

        try {
            $response = Http::timeout($this->timeout())
                ->connectTimeout($this->timeout())
                ->asJson()
                ->post($url, $params);
        } catch (ConnectionException $e) {
            throw PlatformException::requestFailed($this->platform()->value, $method, $e->getMessage());
        }

        if (! $response->successful()) {
            throw PlatformException::requestFailed(
                $this->platform()->value,
                $method,
                'HTTP '.$response->status()
            );
        }

        $body = $response->json();

        if (! is_array($body) || ($body['ok'] ?? false) !== true) {
            $description = is_array($body) ? (string) ($body['description'] ?? 'unknown error') : 'malformed response';

            throw PlatformException::notOk($this->platform()->value, $method, $description);
        }

        $result = $body['result'] ?? [];
        if (! is_array($result)) {
            // getMe and others return objects; non-array results are returned as-is
            // wrapped for caller consistency. Most methods we use return arrays.
            return ['value' => $result];
        }

        return $result;
    }

    /**
     * Parse a `message` update into the normalized shape, or null when sparse.
     *
     * @param  array<string, mixed>  $message
     */
    protected function parseMessage(array $message, int|string|null $updateId): ?IncomingMessage
    {
        $from = $message['from'] ?? null;
        $chat = $message['chat'] ?? null;

        if (! is_array($from) || ! is_array($chat)) {
            return null;
        }

        $externalUserId = $from['id'] ?? null;
        $chatId = $chat['id'] ?? null;

        if ($externalUserId === null || $chatId === null) {
            return null;
        }

        $media = $this->extractMedia($message);
        $text = isset($message['text']) && is_string($message['text'])
            ? $message['text']
            : (isset($message['caption']) && is_string($message['caption']) ? $message['caption'] : null);

        // Nothing usable: no text and no recognized media.
        if ($text === null && $media === []) {
            return null;
        }

        return new IncomingMessage(
            platform: $this->platform(),
            externalUserId: (string) $externalUserId,
            chatId: (string) $chatId,
            messageId: $message['message_id'] ?? ($updateId ?? ''),
            text: $text,
            media: $media,
            username: $this->stringOrNull($from['username'] ?? null),
            displayName: $this->displayName($from),
            replyToMessageId: isset($message['reply_to_message']['message_id'])
                ? $message['reply_to_message']['message_id']
                : null,
        );
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function parseCallbackQuery(array $query, int|string|null $updateId): ?IncomingMessage
    {
        $from = $query['from'] ?? null;
        $message = $query['message'] ?? null;

        if (! is_array($from) || ! is_array($message)) {
            return null;
        }

        $externalUserId = $from['id'] ?? null;
        $chat = $message['chat'] ?? null;
        $chatId = is_array($chat) ? ($chat['id'] ?? null) : null;
        $data = $query['data'] ?? null;

        if ($externalUserId === null || $chatId === null || ! is_string($data)) {
            return null;
        }

        return new IncomingMessage(
            platform: $this->platform(),
            externalUserId: (string) $externalUserId,
            chatId: (string) $chatId,
            messageId: $message['message_id'] ?? ($updateId ?? ''),
            callbackQuery: new CallbackQuery(
                id: (string) ($query['id'] ?? ''),
                data: $data,
                chatId: (string) $chatId,
                messageId: $message['message_id'] ?? '',
                fromExternalUserId: (string) $externalUserId,
            ),
            username: $this->stringOrNull($from['username'] ?? null),
            displayName: $this->displayName($from),
        );
    }

    /**
     * Extract normalized media references from a message (voice/audio/photo).
     *
     * @param  array<string, mixed>  $message
     * @return list<MediaRef>
     */
    protected function extractMedia(array $message): array
    {
        $media = [];

        // Photo arrays arrive as a list of sizes; pick the largest (last) entry.
        if (isset($message['photo']) && is_array($message['photo'])) {
            $sizes = array_values($message['photo']);
            $largest = end($sizes);
            if (is_array($largest) && isset($largest['file_id'])) {
                $media[] = new MediaRef(
                    type: MediaType::Image,
                    fileId: (string) $largest['file_id'],
                    mimeType: 'image/jpeg',
                    size: isset($largest['file_size']) ? (int) $largest['file_size'] : null,
                );
            }
        }

        if (isset($message['voice']) && is_array($message['voice']) && isset($message['voice']['file_id'])) {
            $media[] = $this->audioRef($message['voice'], MediaType::Audio);
        }

        if (isset($message['audio']) && is_array($message['audio']) && isset($message['audio']['file_id'])) {
            $media[] = $this->audioRef($message['audio'], MediaType::Audio);
        }

        return $media;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    protected function audioRef(array $entry, MediaType $type): MediaRef
    {
        return new MediaRef(
            type: $type,
            fileId: (string) $entry['file_id'],
            mimeType: $this->stringOrNull($entry['mime_type'] ?? null) ?? 'audio/ogg',
            size: isset($entry['file_size']) ? (int) $entry['file_size'] : null,
            duration: isset($entry['duration']) ? (int) $entry['duration'] : null,
        );
    }

    /**
     * Compose a display name from first/last name fragments where present.
     *
     * @param  array<string, mixed>  $from
     */
    protected function displayName(array $from): ?string
    {
        $parts = array_filter([
            $from['first_name'] ?? null,
            $from['last_name'] ?? null,
        ], static fn ($v) => is_string($v) && $v !== '');

        return $parts === [] ? null : implode(' ', $parts);
    }

    protected function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Build a unique storage path for a downloaded media file.
     */
    protected function storagePath(MediaRef $media, string $filePath): string
    {
        $ext = pathinfo($filePath, PATHINFO_EXTENSION);
        if ($ext === '') {
            $ext = $media->type === MediaType::Image ? 'jpg' : 'ogg';
        }

        return $media->type->value.'/'.Str::random(40).'.'.$ext;
    }

    /**
     * Render a platform-neutral keyboard as the platform's reply_markup array.
     *
     * @return array<string, mixed>
     */
    abstract protected function renderKeyboard(ReplyKeyboard|InlineKeyboard $keyboard): array;

    /**
     * Shared button-grid builder; subclasses wrap it per platform.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    protected function buttonRows(ReplyKeyboard|InlineKeyboard $keyboard): array
    {
        $rows = [];
        foreach ($keyboard->rows as $row) {
            $buttons = [];
            foreach ($row as $button) {
                $entry = ['text' => $button->text];
                if ($button->callbackData !== null) {
                    $entry['callback_data'] = $button->callbackData;
                }
                $buttons[] = $entry;
            }
            $rows[] = $buttons;
        }

        return $rows;
    }

    /**
     * Reject a webhook whose source IP is outside the configured allowlist.
     * Returns true when no allowlist is configured (open) or the IP matches.
     */
    protected function passesIpAllowlist(Request $request, array $allowlist): bool
    {
        if ($allowlist === []) {
            return true;
        }

        $ip = $request->ip();

        if ($ip === null) {
            return false;
        }

        return in_array($ip, $allowlist, true);
    }

    protected function timeout(): int
    {
        return (int) config('messaging.http_timeout', 30);
    }

    /**
     * @return list<string>
     */
    protected function allowedUpdates(): array
    {
        return ['message', 'callback_query'];
    }

    /**
     * Log a rejected webhook with structured context (spec: messaging-platforms).
     */
    protected function logRejection(string $reason, array $context = []): void
    {
        Log::channel('webhooks')->warning("Rejected {$this->platform()->value} webhook: {$reason}", $context);
    }

    /**
     * The platform API base URL (no trailing slash).
     */
    abstract protected function apiBase(): string;

    /**
     * The bot token for this platform, from config (empty when unconfigured).
     */
    abstract protected function token(): string;

    abstract public function platform(): Platform;

    abstract public function verifyWebhook(Request $request): bool;
}
