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

    /**
     * Return the Gregorian start of the current Jalali week (Saturday).
     *
     * Jalali weeks start on Saturday (شنبه), which is day-of-week 0 in
     * morilog/jalali. The computation subtracts the current day-of-week
     * from today to find the most recent Saturday.
     */
    public function startOfWeek(): CarbonInterface
    {
        $today = Carbon::today();
        $jalaliToday = $this->toJalali($today);
        $dayOfWeek = $jalaliToday->getDayOfWeek(); // 0=Saturday, 6=Friday

        return $today->copy()->subDays($dayOfWeek)->startOfDay();
    }

    /**
     * Return the Gregorian start of the current Jalali month (1st day).
     *
     * Uses morilog/jalali's getFirstDayOfMonth() to get the Jalali 1st,
     * then converts it back to Gregorian.
     */
    public function startOfMonth(): CarbonInterface
    {
        $today = Carbon::today();
        $jalaliToday = $this->toJalali($today);

        $firstOfMonth = $jalaliToday->getFirstDayOfMonth();

        return $firstOfMonth->toCarbon()->startOfDay();
    }
}
