<?php

namespace App\Http\Controllers;

use App\Actions\ResolveUserFromUpdate;
use App\Domain\Messaging\Contracts\PlatformException;
use App\Enums\Platform;
use App\Jobs\ProcessIncomingMessage;
use App\Models\WebhookUpdate;
use App\Services\Messaging\PlatformRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Webhook ingress for Telegram and Bale (Decisions 7, 8; spec: messaging-platforms
 * quick-ack + idempotency scenarios).
 *
 * Each handler verifies the request, dedupes by (platform, update_id) via the
 * `webhook_updates` unique constraint, resolves the internal user, sends the
 * Persian "در حال بررسی پیام شما…" ack, dispatches the heavy work to the queue,
 * and returns 200 fast — synchronously cheap work only.
 */
class WebhookController extends Controller
{
    private Response $ok;

    public function __construct(private readonly PlatformRegistry $registry)
    {
        $this->ok = response('', 200);
    }

    public function telegram(Request $request): Response
    {
        return $this->handle($request, Platform::Telegram);
    }

    public function bale(Request $request): Response
    {
        return $this->handle($request, Platform::Bale);
    }

    private function handle(Request $request, Platform $platform): Response
    {
        $this->registry->setActive($platform);
        $transport = $this->registry->active();

        // Generate a unique interaction ID so every log entry for this
        // request can be correlated (Decision 11; spec: observability).
        $interactionId = (string) Str::uuid();
        Log::withContext(['interaction_id' => $interactionId]);

        // 1) Signature / structural verification — fail closed.
        if (! $transport->verifyWebhook($request)) {
            return response('Unauthorized', 401);
        }

        $payload = $request->input();
        if (! is_array($payload)) {
            return $this->ok;
        }

        $updateId = $payload['update_id'] ?? null;
        if ($updateId === null) {
            Log::channel('webhooks')->info('Update without update_id acknowledged and ignored', [
                'platform' => $platform->value, 'interaction_id' => $interactionId,
            ]);

            return $this->ok;
        }

        // 2) Idempotency — a unique violation means a redelivery: ack and bail.
        if (! $this->recordUpdate($platform, (string) $updateId, $payload)) {
            Log::channel('webhooks')->info('Skipped duplicate update', [
                'platform' => $platform->value,
                'external_update_id' => (string) $updateId, 'interaction_id' => $interactionId,
            ]);

            return $this->ok;
        }

        // 3) Parse — unresolvable/sparse updates are logged at the parser and skipped.
        $message = $transport->parseUpdate($payload);
        if ($message === null) {
            Log::channel('webhooks')->info('Unresolvable update skipped', [
                'platform' => $platform->value,
                'external_update_id' => (string) $updateId, 'interaction_id' => $interactionId,
            ]);

            return $this->ok;
        }

        // 4) Resolve the internal user (platform-independent identity).
        $user = app(ResolveUserFromUpdate::class)(
            platform: $message->platform,
            externalUserId: $message->externalUserId,
            username: $message->username,
            displayName: $message->displayName,
        );

        // 5) Persian processing ack — only for fresh messages, never for button taps.
        if (! $message->isCallback()) {
            $this->acknowledge($transport, $message->chatId);
        }

        // 6) Offload the latency-sensitive work; 7) fast 200.
        ProcessIncomingMessage::dispatch($platform, $user->id, $payload, $message->chatId, $interactionId);

        Log::channel('webhooks')->info('Dispatched message to queue', [
            'platform' => $platform->value,
            'user_id' => $user->id,
            'interaction_id' => $interactionId,
        ]);

        return $this->ok;
    }

    /**
     * Persist the idempotency row. Returns false on a unique violation (redelivery).
     *
     * @param  array<string, mixed>  $payload
     */
    private function recordUpdate(Platform $platform, string $updateId, array $payload): bool
    {
        try {
            WebhookUpdate::create([
                'platform' => $platform,
                'external_update_id' => $updateId,
                'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE) ?: ''),
            ]);

            return true;
        } catch (UniqueConstraintViolationException $e) {
            return false;
        }
    }

    private function acknowledge(object $transport, string $chatId): void
    {
        try {
            $transport->sendText($chatId, (string) __('messages.processing'));
        } catch (PlatformException $e) {
            // The ack is best-effort; the real reply comes from the queue. Don't
            // surface internal details — log with context and carry on.
            Log::channel('messaging')->warning('Processing ack send failed', array_filter([
                'error' => $e->getMessage(),
            ]));
        }
    }
}
