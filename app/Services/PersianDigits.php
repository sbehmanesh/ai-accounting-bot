<?php

namespace App\Services;

/**
 * Persian digit + amount formatting helpers (spec: persian-localization).
 *
 * Persian (فارسی) and Arabic-Indic (عربی) digits share glyphs in many fonts but
 * are distinct Unicode code points. Both appear in real user input, so both are
 * handled. Normalization to ASCII is used for amount parsing; rendering to
 * Persian is used for all user-facing numbers.
 */
class PersianDigits
{
    /** Persian digits (۰۱۲۳۴۵۶۷۸۹). */
    public const PERSIAN = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    /** Arabic-Indic digits (٠١٢٣٤٥٦٧٨٩). */
    public const ARABIC = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

    /** ASCII digits (0..9). Kept as a named list for readability. */
    public const ASCII = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    /**
     * Render any value's digits in Persian glyphs.
     */
    public function toPersianDigits(string|int|float $value): string
    {
        $s = (string) $value;

        // First fold Arabic-Indic → Persian, then ASCII → Persian. Persian glyphs
        // are not ASCII, so the second pass leaves the first pass's output intact.
        $s = str_replace(self::ARABIC, self::PERSIAN, $s);
        $s = str_replace(self::ASCII, self::PERSIAN, $s);

        return $s;
    }

    /**
     * Normalize Persian/Arabic-Indic digits to ASCII for internal processing
     * (e.g. amount parsing). Idempotent: ASCII input is returned unchanged.
     */
    public function normalizePersianDigitsToAscii(string $value): string
    {
        $s = str_replace(self::ARABIC, self::ASCII, $value);
        $s = str_replace(self::PERSIAN, self::ASCII, $s);

        return $s;
    }

    /**
     * Render an integer amount with thousands separators in Persian digits.
     *
     * The user-facing currency label ("تومان") is appended by the caller from
     * lang/fa/messages.php; this method only formats the number. Amounts are
     * stored as integer units of whatever scale the configured currency implies.
     */
    public function formatAmount(int $amount, ?string $currency = null): string
    {
        $number = number_format(abs($amount));

        return $this->toPersianDigits($number);
    }
}
