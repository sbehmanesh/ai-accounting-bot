<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Morilog\Jalali\Jalalian;

/**
 * Centralized Jalali↔Gregorian conversion (Decision 10; spec: persian-localization).
 *
 * Gregorian dates are stored internally everywhere; Jalali is rendered only at
 * the user-facing boundary through this single service, so conversion is never
 * reimplemented elsewhere. Round-trip stability is asserted by a unit test.
 */
class JalaliDate
{
    /** Default user-facing Jalali date format. */
    public const DEFAULT_FORMAT = 'Y/m/d';

    /** Default Jalali date + time format. */
    public const DATETIME_FORMAT = 'Y/m/d H:i';

    /**
     * Convert a Gregorian date to a Jalalian value object.
     */
    public function toJalali(CarbonInterface $date): Jalalian
    {
        // morilog v3 requires a mutable Carbon; normalize CarbonImmutable inputs.
        $carbon = $date instanceof Carbon ? $date : Carbon::instance($date);

        return Jalalian::fromCarbon($carbon);
    }

    /**
     * Parse a Jalali date string into a Gregorian Carbon instance.
     *
     * @throws \InvalidArgumentException on unparseable input.
     */
    public function fromJalali(string $jalali, string $format = self::DEFAULT_FORMAT): CarbonInterface
    {
        try {
            return Jalalian::fromFormat($format, $jalali)->toCarbon();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException("Invalid Jalali date for format [{$format}]: {$jalali}", 0, $e);
        }
    }

    /**
     * Format a Gregorian date as a Jalali string (Persian digits by default).
     *
     * @param  CarbonInterface|string  $date  A Gregorian date instance, or a Jalali
     *                                        string already in {@see DEFAULT_FORMAT}.
     */
    public function formatJalali(CarbonInterface|string $date, string $format = self::DEFAULT_FORMAT, bool $persianDigits = true): string
    {
        $jalalian = $date instanceof CarbonInterface
            ? $this->toJalali($date)
            : Jalalian::fromFormat(self::DEFAULT_FORMAT, $date);

        $formatted = $jalalian->format($format);

        return $persianDigits
            ? app(PersianDigits::class)->toPersianDigits($formatted)
            : $formatted;
    }

    /**
     * Render "today" in Jalali — convenience for confirmation summaries.
     */
    public function today(string $format = self::DEFAULT_FORMAT, bool $persianDigits = true): string
    {
        return $this->formatJalali(Date::today(), $format, $persianDigits);
    }
}
