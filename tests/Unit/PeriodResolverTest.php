<?php

namespace Tests\Unit;

use App\Services\JalaliDate;
use App\Services\Reports\PeriodResolver;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * Period-token → Gregorian-boundary resolution (spec: persian-localization
 * "Persian relative date phrases resolve to concrete ranges").
 *
 * Uses fixed reference dates so the assertions are deterministic: a Jalali
 * month that spans a Gregorian month boundary must resolve to the *whole*
 * Jalali month, and "last month" must cover the entire previous Jalali month.
 */
class PeriodResolverTest extends TestCase
{
    /**
     * 2026-08-14 Gregorian = 1405/05/23 Jalali (Mordad). "This month" must
     * cover all of Mordad 1405: 1405/05/01 (2026-07-23) through 1405/05/31
     * (2026-08-22). Note this Jalali month spans the Gregorian Jul/Aug
     * boundary — the spec's boundary scenario.
     */
    public function test_this_month_spans_gregorian_boundary(): void
    {
        $reference = Carbon::create(2026, 8, 14, 12, 0, 0, 'Asia/Tehran');
        $resolver = $this->resolver($reference);

        $range = $resolver->resolve('this_month', referenceDate: $reference);

        $this->assertSame('2026-07-23', $range['from']->toDateString());
        $this->assertSame('2026-08-22', $range['to']->toDateString());
        $this->assertSame('00:00:00', $range['from']->format('H:i:s'), 'from must be a day boundary');
        $this->assertSame('23:59:59', $range['to']->format('H:i:s'), 'to must be a day boundary');
    }

    /**
     * "Last month" relative to 2026-08-14 (Mordad 1405) is all of Tir 1405:
     * 1405/04/01 (2026-06-22) through 1405/04/31 (2026-07-22).
     */
    public function test_last_month_covers_entire_previous_jalali_month(): void
    {
        $reference = Carbon::create(2026, 8, 14, 12, 0, 0, 'Asia/Tehran');
        $resolver = $this->resolver($reference);

        $range = $resolver->resolve('last_month', referenceDate: $reference);

        $this->assertSame('2026-06-22', $range['from']->toDateString());
        $this->assertSame('2026-07-22', $range['to']->toDateString());
    }

    public function test_today_resolves_to_a_single_day(): void
    {
        $reference = Carbon::create(2026, 8, 14, 12, 0, 0, 'Asia/Tehran');
        $resolver = $this->resolver($reference);

        $range = $resolver->resolve('today', referenceDate: $reference);

        $this->assertSame('2026-08-14', $range['from']->toDateString());
        $this->assertSame('2026-08-14', $range['to']->toDateString());
        $this->assertSame('00:00:00', $range['from']->format('H:i:s'));
        $this->assertSame('23:59:59', $range['to']->format('H:i:s'));
    }

    /**
     * "None" (or an absent token) yields no boundaries at all — the report
     * then covers all of the user's data.
     */
    public function test_none_and_unknown_tokens_yield_no_boundaries(): void
    {
        $reference = Carbon::create(2026, 8, 14, 12, 0, 0, 'Asia/Tehran');
        $resolver = $this->resolver($reference);

        $this->assertSame(['from' => null, 'to' => null], $resolver->resolve('none', referenceDate: $reference));
        $this->assertSame(['from' => null, 'to' => null], $resolver->resolve(null, referenceDate: $reference));
    }

    /**
     * "Custom" honours the caller-provided from/to (normalized to day
     * boundaries) rather than running calendar arithmetic.
     */
    public function test_custom_passes_through_caller_dates(): void
    {
        $reference = Carbon::create(2026, 8, 14, 12, 0, 0, 'Asia/Tehran');
        $resolver = $this->resolver($reference);

        $from = Carbon::create(2026, 1, 1, 0, 0, 0, 'Asia/Tehran');
        $to = Carbon::create(2026, 1, 31, 23, 59, 0, 'Asia/Tehran');

        $range = $resolver->resolve('custom', from: $from, to: $to, referenceDate: $reference);

        $this->assertSame('2026-01-01', $range['from']->toDateString());
        $this->assertSame('2026-01-31', $range['to']->toDateString());
    }

    private function resolver(?Carbon $reference = null): PeriodResolver
    {
        $jalali = $this->app->make(JalaliDate::class);

        return new PeriodResolver($jalali);
    }
}
