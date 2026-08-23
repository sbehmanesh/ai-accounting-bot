<?php

namespace App\Services\Conversation;

use App\DTOs\TransactionIntent;
use App\DTOs\TransactionIntentCollection;
use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use App\Models\PendingInteraction;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Lifecycle manager for the single active pending interaction per user
 * (Decision 9; spec: conversation-context "Pending interaction association"
 * and "Pending state clearing").
 *
 * At most one interaction is active for a user at a time: creating a new one
 * supersedes any currently-active row. Rows are resolved (answer/confirm),
 * cancelled, superseded, or expired past their TTL so stale state never
 * captures unrelated future messages. The opaque token is carried in inline
 * callback_data so a button tap resolves back to exactly one row.
 */
class PendingInteractionManager
{
    /**
     * Find the user's active (unexpired) pending interaction, expiring any
     * stale rows along the way. Returns null when nothing is active.
     */
    public function findActive(User $user): ?PendingInteraction
    {
        $this->expireStale($user);

        /** @var PendingInteraction|null $pending */
        $pending = PendingInteraction::query()
            ->where('user_id', $user->id)
            ->where('status', PendingInteractionStatus::Active->value)
            ->orderByDesc('id')
            ->first();

        return $pending?->isActive() ? $pending : null;
    }

    /**
     * Record a confirmation for the batch-edit path — does NOT supersede
     * sibling confirmation rows. Only the previous edit row (if any) is
     * superseded. Used by handleEditAnswer after an edit is completed.
     */
    public function createConfirmationForBatch(User $user, TransactionIntent $intent): PendingInteraction
    {
        $this->supersedeActiveEdits($user);

        return PendingInteraction::create([
            'user_id' => $user->id,
            'type' => PendingInteractionType::Confirmation,
            'status' => PendingInteractionStatus::Active,
            'question' => null,
            'partial_intent' => $intent->toArray(),
            'token' => Str::random(32),
            'pending_field' => null,
            'expires_at' => now()->addMinutes((int) config('messaging.pending_interaction_ttl_minutes', 30)),
            'resolved_at' => null,
        ]);
    }

    /**
     * Record an edit row for the batch path — only supersedes previous edit
     * rows, not confirmation batch rows. Used by onEditField during batch
     * confirmation editing.
     */
    public function createEditForBatch(
        User $user,
        TransactionIntent $intent,
        string $question,
        string $pendingField,
    ): PendingInteraction {
        $this->supersedeActiveEdits($user);

        return PendingInteraction::create([
            'user_id' => $user->id,
            'type' => PendingInteractionType::Edit,
            'status' => PendingInteractionStatus::Active,
            'question' => $question,
            'partial_intent' => $intent->toArray(),
            'token' => Str::random(32),
            'pending_field' => $pendingField,
            'expires_at' => now()->addMinutes((int) config('messaging.pending_interaction_ttl_minutes', 30)),
            'resolved_at' => null,
        ]);
    }

    /**
     * Record a clarifying question and the partial intent it is resolving.
     */
    public function createClarification(
        User $user,
        TransactionIntent $partial,
        string $question,
        ?string $pendingField = null,
    ): PendingInteraction {
        return $this->create($user, PendingInteractionType::Clarification, $question, $partial, $pendingField);
    }

    /**
     * Record a confirm/edit/cancel prompt for a proposed transaction.
     */
    public function createConfirmation(User $user, TransactionIntent $intent): PendingInteraction
    {
        return $this->create($user, PendingInteractionType::Confirmation, null, $intent);
    }

    /**
     * Create N confirmation rows in a single DB transaction WITHOUT superseding
     * active rows. Used when routeCollection sends multiple confirmations from
     * one multi-transaction message — all N rows must stay active simultaneously.
     *
     * @param  TransactionIntent[]  $intents
     * @return PendingInteraction[]
     */
    public function createBatch(User $user, TransactionIntentCollection $collection): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($user, $collection): array {
            $rows = [];
            foreach ($collection->all() as $intent) {
                $rows[] = PendingInteraction::create([
                    'user_id' => $user->id,
                    'type' => PendingInteractionType::Confirmation,
                    'status' => PendingInteractionStatus::Active,
                    'question' => null,
                    'partial_intent' => $intent->toArray(),
                    'token' => Str::random(32),
                    'pending_field' => null,
                    'expires_at' => now()->addMinutes((int) config('messaging.pending_interaction_ttl_minutes', 30)),
                    'resolved_at' => null,
                ]);
            }

            return $rows;
        });
    }

    /**
     * Supersede a single row by token, without affecting siblings.
     * Used by edit-conflict resolution when the user abandons an old edit
     * in favour of a new one.
     */
    public function supersedeOne(string $token): void
    {
        PendingInteraction::query()
            ->where('token', $token)
            ->where('status', PendingInteractionStatus::Active->value)
            ->update([
                'status' => PendingInteractionStatus::Superseded->value,
                'resolved_at' => now(),
            ]);
    }

    /**
     * Find the user's currently active edit row, if any.
     * Returns null when no edit is in progress.
     */
    public function findActiveEdit(User $user): ?PendingInteraction
    {
        $this->expireStale($user);

        /** @var PendingInteraction|null $pending */
        $pending = PendingInteraction::query()
            ->where('user_id', $user->id)
            ->where('type', PendingInteractionType::Edit->value)
            ->where('status', PendingInteractionStatus::Active->value)
            ->orderByDesc('id')
            ->first();

        return $pending?->isActive() ? $pending : null;
    }

    /**
     * Record that the user is editing one field of the proposed transaction;
     * the stored intent is the reference copy the answer will be merged onto.
     */
    public function createEdit(
        User $user,
        TransactionIntent $intent,
        string $question,
        string $pendingField,
    ): PendingInteraction {
        return $this->create($user, PendingInteractionType::Edit, $question, $intent, $pendingField);
    }

    public function markResolved(PendingInteraction $pending): PendingInteraction
    {
        return $this->transition($pending, PendingInteractionStatus::Resolved);
    }

    public function markCancelled(PendingInteraction $pending): PendingInteraction
    {
        return $this->transition($pending, PendingInteractionStatus::Cancelled);
    }

    /**
     * Record that the user is in a report search/custom flow awaiting their
     * description. Stores the report kind in partial_intent for later routing.
     */
    public function createAwaitingReport(User $user, \App\Enums\ReportKind $reportKind): PendingInteraction
    {
        $this->supersedeActive($user);

        return PendingInteraction::create([
            'user_id' => $user->id,
            'type' => PendingInteractionType::AwaitingReport,
            'status' => PendingInteractionStatus::Active,
            'question' => null,
            'partial_intent' => ['report_kind' => $reportKind->value],
            'token' => Str::random(32),
            'pending_field' => null,
            'expires_at' => now()->addMinutes((int) config('messaging.pending_interaction_ttl_minutes', 30)),
            'resolved_at' => null,
        ]);
    }

    /**
     * Supersede a single row by token, without affecting siblings.
     * Used by edit-conflict resolution when the user abandons an old edit
     * in favour of a new one.
    public function markSuperseded(PendingInteraction $pending): PendingInteraction
    {
        return $this->transition($pending, PendingInteractionStatus::Superseded);
    }

    /**
     * Move any active rows for the user to "expired" once their TTL has passed.
     */
    protected function expireStale(User $user): void
    {
        PendingInteraction::query()
            ->where('user_id', $user->id)
            ->where('status', PendingInteractionStatus::Active->value)
            ->where('expires_at', '<', now())
            ->update([
                'status' => PendingInteractionStatus::Expired->value,
                'resolved_at' => now(),
            ]);
    }

    /**
     * Create a new pending interaction, first superseding any active one so the
     * user always has at most one outstanding question.
     */
    protected function create(
        User $user,
        PendingInteractionType $type,
        ?string $question,
        TransactionIntent $intent,
        ?string $pendingField = null,
    ): PendingInteraction {
        $this->supersedeActive($user);

        return PendingInteraction::create([
            'user_id' => $user->id,
            'type' => $type,
            'status' => PendingInteractionStatus::Active,
            'question' => $question,
            'partial_intent' => $intent->toArray(),
            'token' => Str::random(32),
            'pending_field' => $pendingField,
            'expires_at' => now()->addMinutes((int) config('messaging.pending_interaction_ttl_minutes', 30)),
            'resolved_at' => null,
        ]);
    }

    protected function supersedeActive(User $user): void
    {
        PendingInteraction::query()
            ->where('user_id', $user->id)
            ->where('status', PendingInteractionStatus::Active->value)
            ->update([
                'status' => PendingInteractionStatus::Superseded->value,
                'resolved_at' => now(),
            ]);
    }

    /**
     * Supersede only the user's active edit rows (type=Edit), leaving
     * confirmation batch rows untouched. Used during batch-mode edit
     * operations so sibling confirmations stay active.
     */
    protected function supersedeActiveEdits(User $user): void
    {
        PendingInteraction::query()
            ->where('user_id', $user->id)
            ->where('type', PendingInteractionType::Edit->value)
            ->where('status', PendingInteractionStatus::Active->value)
            ->update([
                'status' => PendingInteractionStatus::Superseded->value,
                'resolved_at' => now(),
            ]);
    }

    protected function transition(PendingInteraction $pending, PendingInteractionStatus $status): PendingInteraction
    {
        $pending->status = $status;
        $pending->resolved_at = now();
        $pending->save();

        return $pending;
    }
}
