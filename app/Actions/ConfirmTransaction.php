<?php

namespace App\Actions;

use App\Domain\AI\IntentExtractionException;
use App\Domain\AI\IntentValidator;
use App\DTOs\ConfirmResult;
use App\DTOs\TransactionIntent;
use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use App\Models\PendingInteraction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\CounterpartyBalanceUpdater;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Persist a confirmed transaction from a confirmation pending interaction
 * (Decision 13; spec: transaction-confirmation "Confirm persists the
 * transaction" + "Idempotent confirmation").
 *
 * The pending→resolved transition is claimed atomically inside the
 * transaction, so a repeated confirm callback (double-tap or redelivery) finds
 * the row already resolved and creates no duplicate. The stored partial_intent
 * is re-validated through {@see IntentValidator} before persistence — the model
 * never writes; Laravel is the source of truth.
 */
class ConfirmTransaction
{
    public function __construct(
        private readonly IntentValidator $validator,
        private readonly CounterpartyBalanceUpdater $balances,
    ) {}

    public function confirm(PendingInteraction $pending, User $user): ConfirmResult
    {
        if ($pending->type !== PendingInteractionType::Confirmation) {
            return ConfirmResult::failed('messages.confirmation.expired');
        }

        $partial = $pending->partial_intent;
        if (! is_array($partial)) {
            return ConfirmResult::failed('errors.generic');
        }

        try {
            $intent = TransactionIntent::fromValidatedArray($partial, $this->validator);
        } catch (IntentExtractionException $e) {
            Log::channel('messaging')->warning('Confirm: stored intent failed re-validation', [
                'pending_interaction_id' => $pending->id,
                'kind' => $e->kind,
                'detail' => $e->getMessage(),
            ]);

            // Still clear the stale pending interaction so the user can start over.
            $this->resolveQuietly($pending);

            return ConfirmResult::failed('errors.generic');
        }

        if ($intent->amount === null || $intent->type->value === 'unknown') {
            $this->resolveQuietly($pending);

            return ConfirmResult::failed('messages.confirmation.expired');
        }

        return DB::transaction(function () use ($pending, $user, $intent): ConfirmResult {
            // Atomic claim: only this call flips active→resolved. A concurrent /
            // repeated callback affects 0 rows and short-circuits with no write.
            $claimed = PendingInteraction::query()
                ->whereKey($pending->id)
                ->where('status', PendingInteractionStatus::Active->value)
                ->update([
                    'status' => PendingInteractionStatus::Resolved->value,
                    'resolved_at' => now(),
                ]);

            if ($claimed === 0) {
                return ConfirmResult::alreadyDone();
            }

            $transaction = Transaction::create([
                'user_id' => $user->id,
                'type' => $intent->type,
                'amount' => $intent->amount,
                'currency' => $intent->currency,
                'counterparty' => $intent->counterparty?->name,
                'transaction_date' => $intent->transactionDate ?? now(),
                'due_date' => $intent->dueDate,
                'description' => $intent->description,
                'category_id' => $intent->categoryId,
                'pending_interaction_id' => $pending->id,
                'confirmed_at' => now(),
            ]);

            $this->balances->apply($user, $intent);

            Log::channel('messaging')->info('Confirmed and persisted transaction', [
                'transaction_id' => $transaction->id,
                'user_id' => $user->id,
                'type' => $intent->type->value,
                'amount' => $intent->amount,
            ]);

            return ConfirmResult::confirmed($transaction);
        });
    }

    /**
     * Mark a pending interaction resolved without persisting a transaction
     * (re-validation failed or the intent is not confirmable).
     */
    protected function resolveQuietly(PendingInteraction $pending): void
    {
        PendingInteraction::query()
            ->whereKey($pending->id)
            ->where('status', PendingInteractionStatus::Active->value)
            ->update([
                'status' => PendingInteractionStatus::Resolved->value,
                'resolved_at' => now(),
            ]);
    }
}
