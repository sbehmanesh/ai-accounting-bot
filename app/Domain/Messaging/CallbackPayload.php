<?php

namespace App\Domain\Messaging;

/**
 * Opaque payload encoded into inline-keyboard `callback_data` so a button tap
 * resolves back to the pending interaction it belongs to (Decision 9; spec:
 * transaction-confirmation "Confirmation request with inline keyboard").
 *
 * Format: `<domain>|<action>|<token>[|<field>]` (pipe-delimited, URL-safe).
 * The optional 4th segment names the field to edit for ACTION_EDIT_FIELD.
 * Unknown or malformed payloads parse to null so the callback handler can
 * ignore them gracefully.
 */
final class CallbackPayload
{
    public const DOMAIN_TRANSACTION = 'tx';

    public const ACTION_CONFIRM = 'confirm';

    public const ACTION_EDIT = 'edit';

    public const ACTION_EDIT_FIELD = 'edit_field';

    public const ACTION_CANCEL = 'cancel';

    public function __construct(
        public readonly string $domain,
        public readonly string $action,
        public readonly string $token,
        public readonly ?string $field = null,
    ) {}

    public function encode(): string
    {
        $encoded = "{$this->domain}|{$this->action}|{$this->token}";

        return $this->field !== null ? "{$encoded}|{$this->field}" : $encoded;
    }

    /**
     * Build a transaction callback payload for the given action + token.
     */
    public static function transaction(string $action, string $token, ?string $field = null): self
    {
        return new self(self::DOMAIN_TRANSACTION, $action, $token, $field);
    }

    /**
     * Parse a raw callback_data string, or null when it is not one of ours.
     */
    public static function parse(?string $data): ?self
    {
        if ($data === null || $data === '') {
            return null;
        }

        $parts = explode('|', $data);
        if (count($parts) < 3 || count($parts) > 4) {
            return null;
        }

        [$domain, $action, $token] = $parts;
        $field = count($parts) === 4 ? $parts[3] : null;

        if ($domain === '' || $action === '' || $token === '' || $field === '') {
            return null;
        }

        return new self($domain, $action, $token, $field);
    }
}
