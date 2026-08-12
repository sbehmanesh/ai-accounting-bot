<?php

namespace App\DTOs;

use App\Models\Transaction;

/**
 * Outcome of a confirm callback (spec: transaction-confirmation
 * "Confirm persists the transaction" + "Idempotent confirmation").
 *
 * Readonly value object — the callback handler branches on the factory methods
 * to decide which Persian reply + callback acknowledgement to send, and never
 * reaches into the action's internals.
 */
final class ConfirmResult
{
    public function __construct(
        public readonly bool $confirmed,
        public readonly bool $alreadyDone = false,
        public readonly ?string $messageKey = null,
        public readonly ?Transaction $transaction = null,
    ) {}

    public static function confirmed(Transaction $transaction): self
    {
        return new self(confirmed: true, transaction: $transaction);
    }

    /**
     * The pending interaction was already resolved — a repeated callback (double
     * tap / redelivery) that must not create a duplicate transaction.
     */
    public static function alreadyDone(): self
    {
        return new self(confirmed: false, alreadyDone: true, messageKey: 'messages.confirmation.already_done');
    }

    /**
     * The stored intent could not be re-validated (e.g. tampered / drifted); ask
     * the user to retry instead of persisting.
     */
    public static function failed(string $messageKey = 'errors.generic'): self
    {
        return new self(confirmed: false, messageKey: $messageKey);
    }
}
