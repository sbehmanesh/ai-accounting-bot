<?php

namespace App\Enums;

/**
 * Supported messaging platforms (Decision 5).
 *
 * Stored as a string column on persistence layers so that adding a platform
 * later is a code change (new enum case + platform implementation) without a
 * migration, while still being type-safe at the PHP boundary.
 */
enum Platform: string
{
    case Telegram = 'telegram';
    case Bale = 'bale';

    /**
     * Human-readable label (English, for logs).
     */
    public function label(): string
    {
        return match ($this) {
            self::Telegram => 'Telegram',
            self::Bale => 'Bale',
        };
    }
}
