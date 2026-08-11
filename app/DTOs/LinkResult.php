<?php

namespace App\DTOs;

use App\Models\MessagingAccount;

/**
 * Outcome of an attempt to attach a platform identity to an internal user
 * (spec: unified-identity connecting scenarios).
 *
 * Readonly value object — callers branch on the factory methods, never on
 * arbitrary arrays.
 */
final class LinkResult
{
    public function __construct(
        public readonly bool $success,
        public readonly bool $alreadyOwned = false,
        public readonly bool $alreadyLinked = false,
        public readonly ?MessagingAccount $messagingAccount = null,
    ) {
    }

    /**
     * The identity was attached (or freshly created) for the user.
     */
    public static function linked(MessagingAccount $account): self
    {
        return new self(success: true, messagingAccount: $account);
    }

    /**
     * The identity was already this user's own — a harmless no-op.
     */
    public static function alreadyLinked(MessagingAccount $account): self
    {
        return new self(success: true, alreadyLinked: true, messagingAccount: $account);
    }

    /**
     * The identity belongs to a different internal user — refused.
     */
    public static function alreadyOwned(): self
    {
        return new self(success: false, alreadyOwned: true);
    }
}
