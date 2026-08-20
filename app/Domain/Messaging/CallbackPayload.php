<?php

namespace App\Domain\Messaging;

/**
 * Opaque payload encoded into inline-keyboard `callback_data` so a button tap
 * resolves back to the pending interaction it belongs to (Decision 9; spec:
 * transaction-confirmation "Confirmation request with inline keyboard").
 *
 * Format: `<domain>|<action>|<token>[|<field>]` (pipe-delimited, URL-safe).
 * The optional 4th segment names the field to edit for ACTION_EDIT_FIELD.
 * For ACTION_EDIT_CONFLICT_ABANDON, the 5th segment carries the old edit token
 * to supersede.
 * Unknown or malformed payloads parse to null so the callback handler can
 * ignore them gracefully.
 */
final class CallbackPayload
{
    public const DOMAIN_TRANSACTION = 'tx';

    public const DOMAIN_REPORT = 'rpt';

    public const ACTION_CONFIRM = 'confirm';

    public const ACTION_REPORT_RECENT_10 = 'recent_10';

    public const ACTION_REPORT_TODAY = 'today';

    public const ACTION_REPORT_YESTERDAY = 'yesterday';

    public const ACTION_REPORT_WEEK = 'week';

    public const ACTION_REPORT_MONTH = 'month';

    public const ACTION_REPORT_SEARCH = 'search';

    public const ACTION_REPORT_CUSTOM = 'custom';

    public const ACTION_EDIT = 'edit';

    public const ACTION_EDIT_FIELD = 'edit_field';

    public const ACTION_CANCEL = 'cancel';

    public const ACTION_EDIT_CONFLICT_CONTINUE = 'edit_conflict_continue';

    public const ACTION_EDIT_CONFLICT_ABANDON = 'edit_conflict_abandon';

    public function __construct(
        public readonly string $domain,
        public readonly string $action,
        public readonly string $token,
        public readonly ?string $field = null,
        public readonly ?string $extra = null,
    ) {}

    public function encode(): string
    {
        $encoded = "{$this->domain}|{$this->action}|{$this->token}";

        if ($this->field !== null) {
            $encoded .= "|{$this->field}";
        }

        if ($this->extra !== null) {
            $encoded .= "|{$this->extra}";
        }

        return $encoded;
    }

    /**
     * Build a transaction callback payload for the given action + token.
     */
    public static function transaction(string $action, string $token, ?string $field = null, ?string $extra = null): self
    {
        return new self(self::DOMAIN_TRANSACTION, $action, $token, $field, $extra);
    }

    /**
     * Build a report callback payload for the given action.
     */
    public static function report(string $action): self
    {
        return new self(self::DOMAIN_REPORT, $action, 'rpt');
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
        if (count($parts) < 3 || count($parts) > 5) {
            return null;
        }

        [$domain, $action, $token] = $parts;
        $field = isset($parts[3]) && $parts[3] !== '' ? $parts[3] : null;
        $extra = isset($parts[4]) && $parts[4] !== '' ? $parts[4] : null;

        if ($domain === '' || $action === '' || $token === '') {
            return null;
        }

        return new self($domain, $action, $token, $field, $extra);
    }
}
