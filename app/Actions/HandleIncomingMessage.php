<?php

namespace App\Actions;

use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\IncomingMessage;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates one normalized inbound message end-to-end (Decision 8; brief
 * §15/§17). Wired from {@see \App\Jobs\ProcessIncomingMessage} on the queue.
 *
 * Routing:
 *  - inline button tap → confirmation/edit/cancel handling (§11)
 *  - slash command (/start, /help, /balance, /link) → menu/reply handling (§11)
 *  - follow-up to an active pending interaction → resolve it (§10)
 *  - otherwise → download media (§8) → MultimodalAI extraction (§9) → validate
 *    → clarify / present confirm-edit-cancel (§9, §11)
 *
 * The branches are populated as the media / AI / conversation / confirmation
 * sections land; the skeleton is intentionally explicit so the routing is the
 * single place that decides what a message becomes.
 */
class HandleIncomingMessage
{
    public function __invoke(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        Log::channel('messaging')->info('Received message for processing', [
            'user_id' => $user->id,
            'platform' => $message->platform->value,
            'is_callback' => $message->isCallback(),
            'has_media' => $message->hasMedia(),
            'command' => $message->command(),
        ]);

        if ($message->isCallback()) {
            $this->handleCallback($platform, $user, $message);

            return;
        }

        if ($message->command() !== null) {
            $this->handleCommand($platform, $user, $message);

            return;
        }

        $this->processNewMessage($platform, $user, $message);
    }

    protected function handleCallback(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        // Populated in §11 (transaction-confirmation): resolve the pending token
        // from callback_data and dispatch confirm/edit/cancel.
        Log::channel('messaging')->info('Callback received', [
            'user_id' => $user->id,
            'platform' => $message->platform->value,
            'callback_data' => $message->callbackQuery?->data,
        ]);
    }

    protected function handleCommand(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        // Populated in §11 (menu/reply commands): /start, /help, /balance, /link.
        Log::channel('messaging')->info('Command received', [
            'user_id' => $user->id,
            'platform' => $message->platform->value,
            'command' => $message->command(),
        ]);
    }

    protected function processNewMessage(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        // Populated in §8–§10: media download → AI extraction → validate → route.
        Log::channel('messaging')->info('Processing new message', [
            'user_id' => $user->id,
            'platform' => $message->platform->value,
            'has_media' => $message->hasMedia(),
        ]);
    }
}
