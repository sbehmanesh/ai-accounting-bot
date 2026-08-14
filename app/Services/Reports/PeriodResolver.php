<?php

namespace App\Services\Reports;

use App\Services\JalaliDate;
use Carbon\Carbon;
use Morilog\Jalali\Jalalian;

/**
 * Resolves Persian relative period tokens to concrete Gregorian boundaries
 * (spec: persian-localization "Persian relative date phrases resolve to
 * concrete ranges").
 *
 * The Jalali calendar is authoritative whenever the phrase refers to a Jalali
 * unit (month/year): a Jalali month spans Gregorian months, so boundaries are
 * computed by Jalali arithmetic through {@see Jalalian} and only then converted
 * to Gregorian. Weeks are Persian weeks (شنبه…جمعه). All conversion goes
 * through the centralized {@see JalaliDate} service — never reimplemented.
 */
class PeriodResolver
{
    public function __construct(
        private readonly JalaliDate $jalali,
    ) {}

    /**
     * Map a period token to concrete Gregorian from/to boundaries.
     *
     * `custom` passes the caller-provided from/to through; `none` (or an
     * absent token with no custom dates) yields no boundaries at all — the
     * report then covers all of the user's data.
     *
     * @param  array{from: ?Carbon, to: ?Carbon}
     */
    public function resolve(?string $token, ?Carbon $from = null, ?Carbon $to = null, ?Carbon $referenceDate = null): array
    {
        $reference = $referenceDate ?? Carbon::today();

        return match ($token) {
            'today' => [
                'from' => $reference->copy()->startOfDay(),
                'to' => $reference->copy()->endOfDay(),
            ],
            'this_week' => $this->persianWeek($reference),
            'this_month' => $this->jalaliMonth($reference, 0),
            'last_month' => $this->jalaliMonth($reference, -1),
            'this_year' => $this->jalaliYear($reference),
            'custom' => [
                'from' => $from?->copy()->startOfDay(),
                'to' => $to?->copy()->endOfDay(),
            ],
            default => ['from' => null, 'to' => null],
        };
    }

    /**
     * The Persian week: شنبه (Saturday) through جمعه (Friday).
     *
     * @param  array{from: Carbon, to: Carbon}
     */
    private function persianWeek(Carbon $reference): array
    {
        // Carbon: 0=Saturday … 6=Friday under the Persian week convention —
        // days since Saturday (weekday() gives 0=Sunday, so shift by one).
        $daysSinceSaturday = ($reference->weekday() + 1) % 7;

        return [
            'from' => $reference->copy()->subDays($daysSinceSaturday)->startOfDay(),
            'to' => $reference->copy()->addDays(6 - $daysSinceSaturday)->endOfDay(),
        ];
    }

    /**
     * A Jalali month's full span as Gregorian boundaries. `$offset` shifts by
     * whole Jalali months (0 = current, -1 = previous) — arithmetic happens in
     * Jalali so a month spanning a Gregorian boundary stays intact.
     *
     * @param  array{from: Carbon, to: Carbon}
     */
    private function jalaliMonth(Carbon $reference, int $offset): array
    {
        $jalali = $this->jalali->toJalali($reference);
        if ($offset < 0) {
            $jalali = $jalali->subMonths(abs($offset));
        }

        return [
            'from' => $jalali->getFirstDayOfMonth()->toCarbon()->startOfDay(),
            'to' => $jalali->getEndDayOfMonth()->toCarbon()->endOfDay(),
        ];
    }

    /**
     * The current Jalali year's full span (فروردین ۱ through اسفند آخر).
     *
     * @param  array{from: Carbon, to: Carbon}
     */
    private function jalaliYear(Carbon $reference): array
    {
        $jalali = $this->jalali->toJalali($reference);

        return [
            'from' => $jalali->getFirstDayOfYear()->toCarbon()->startOfDay(),
            'to' => $jalali->getEndDayOfYear()->toCarbon()->endOfDay(),
        ];
    }
}
