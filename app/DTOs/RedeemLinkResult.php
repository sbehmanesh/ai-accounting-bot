<?php

namespace App\DTOs;

use App\Models\MessagingAccount;

/**
 * Outcome of redeeming a /link code (spec: unified-identity linking).
 */
final class RedeemLinkResult
{
    public function __construct(
        public readonly bool $success,
        public readonly bool $invalid = false,
        public readonly bool $alreadyLinked = false,
        public readonly ?MessagingAccount $messagingAccount = null,
    ) {
    }

    public static function linked(MessagingAccount $account): self
    {
        return new self(success: true, messagingAccount: $account);
    }

    public static function alreadyLinked(MessagingAccount $account): self
    {
        return new self(success: true, alreadyLinked: true, messagingAccount: $account);
    }

    public static function invalid(): self
    {
        return new self(success: false, invalid: true);
    }
}
