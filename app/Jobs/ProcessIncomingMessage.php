<?php

namespace App\Jobs;

use App\Actions\HandleIncomingMessage;
use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\IncomingMessage;
use App\Enums\Platform;
use App\Models\User;
use App\Services\Messaging\PlatformRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queue job that does the latency-sensitive work the webhook offloaded
 * (Decision 8): normalize → resolve/download media → build AI request → call
 * MultimodalAI → validate → route to clarification/confirmation/follow-up.
 *
 * The orchestration lives in {@see HandleIncomingMessage}; this job re-parses
 * the raw payload, rebinds the active platform for the worker context, and hands
 * off a fully resolved user + normalized message.
 */
class ProcessIncomingMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Retry transient provider/queue hiccups, then surface a friendly error. */
    public int $tries = 3;

    /** Exponential-ish backoff between attempts (seconds). */
    public int $backoff = 10;

    /** Hard per-attempt time limit; AI calls can be slow. */
    public int $timeout = 120;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly Platform $platform,
        public readonly int $userId,
        public readonly array $payload,
        public readonly string $chatId,
        public readonly ?string $interactionId = null,
    ) {
    }

    public function handle(PlatformRegistry $registry, HandleIncomingMessage $handler): void
    {
        $registry->setActive($this->platform);

        if ($this->interactionId !== null) {
            Log::withContext(['interaction_id' => $this->interactionId]);
        }

        $transport = $registry->active();

        $message = $transport->parseUpdate($this->payload);
        if ($message === null) {
            // Already logged at ingress; nothing to do for a sparse update.
            return;
        }

        $user = User::find($this->userId);
        if ($user === null) {
            Log::channel('messaging')->warning('ProcessIncomingMessage: user vanished before processing', [
                'user_id' => $this->userId,
            ]);

            return;
        }

        $handler($transport, $user, $message);
    }

    /**
     * Surface a friendly Persian error when the job exhausts its retries; the
     * domain action is responsible for catching expected provider errors itself.
     */
    public function failed(Throwable $e): void
    {
        Log::channel('messaging')->error('ProcessIncomingMessage failed permanently', [
            'user_id' => $this->userId,
            'platform' => $this->platform->value,
            'interaction_id' => $this->interactionId,
            'error' => $e->getMessage(),
        ]);

        try {
            $this->registry()->active()->sendText(
                $this->chatId,
                (string) __('messages.errors.generic'),
            );
        } catch (Throwable) {
            // Best-effort user notice; the failure is already logged above.
        }
    }

    private function registry(): PlatformRegistry
    {
        return app(PlatformRegistry::class);
    }
}
