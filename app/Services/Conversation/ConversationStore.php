<?php

namespace App\Services\Conversation;

use App\Domain\Messaging\IncomingMessage;
use App\Enums\ConversationRole;
use App\Enums\MediaType;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Media;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Persists the per-user conversation and its messages (spec: conversation-context
 * "Conversation message history" + "Persistent conversation state").
 *
 * Each turn is recorded as a short text summary plus role/platform/media
 * reference — never raw audio bytes (a voice turn stores a "[پیام صوتی]" marker
 * and the Media row, nothing more). One conversation per internal user; the
 * conversation is created lazily on first contact.
 */
class ConversationStore
{
    /**
     * Get the user's single conversation, creating it on first contact.
     */
    public function forUser(User $user): Conversation
    {
        /** @var Conversation|null $conversation */
        $conversation = Conversation::query()->where('user_id', $user->id)->first();

        if ($conversation !== null) {
            return $conversation;
        }

        return Conversation::create(['user_id' => $user->id]);
    }

    /**
     * Record a user-authored inbound turn.
     */
    public function recordUserMessage(User $user, IncomingMessage $message, ?Media $media = null): ConversationMessage
    {
        return $this->record($user, ConversationRole::User, $message->platform->value, $this->userSummary($message), $media);
    }

    /**
     * Record an assistant-authored turn (the bot's reply/summary).
     */
    public function recordAssistant(User $user, string $summary): ConversationMessage
    {
        return $this->record($user, ConversationRole::Assistant, null, $summary);
    }

    /**
     * A compact Persian context string of the most recent turns, fed to the AI
     * so a fresh extraction can consider prior conversation (Decision 9).
     */
    public function recentContext(User $user, int $limit = 6): ?string
    {
        $messages = ConversationMessage::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        if ($messages->isEmpty()) {
            return null;
        }

        $lines = [];
        foreach ($messages as $message) {
            $who = $message->role === ConversationRole::User ? 'کاربر' : 'دستیار';
            $lines[] = "{$who}: ".$message->text_summary;
        }

        return implode("\n", $lines);
    }

    /**
     * Persist one turn and touch the conversation's last-message timestamp.
     */
    protected function record(User $user, ConversationRole $role, ?string $platform, string $summary, ?Media $media = null): ConversationMessage
    {
        return DB::transaction(function () use ($user, $role, $platform, $summary, $media): ConversationMessage {
            $conversation = $this->forUser($user);

            $message = ConversationMessage::create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'platform' => $platform,
                'role' => $role,
                'text_summary' => $summary,
                'media_id' => $media?->id,
            ]);

            $conversation->update(['last_message_at' => now()]);

            return $message;
        });
    }

    /**
     * Build the stored summary for a user turn: the literal text, or a marker
     * describing the media when there is no text (never the raw bytes).
     */
    protected function userSummary(IncomingMessage $message): string
    {
        if ($message->text !== null && $message->text !== '') {
            return $message->text;
        }

        foreach ($message->media as $media) {
            return $media->type === MediaType::Audio ? '[پیام صوتی]' : '[عکس/رسید]';
        }

        return '';
    }
}
