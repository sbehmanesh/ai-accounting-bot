<?php

namespace Tests\Unit;

use App\Services\JalaliDate;
use App\Services\PersianDigits;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Persian / Jalali correctness (spec: persian-localization scenarios).
 */
class PersianLocalizationTest extends TestCase
{
    public function test_gregorian_to_jalali_round_trip_is_stable(): void
    {
        $service = app(JalaliDate::class);

        // Pick a date that crosses a month/year boundary in both calendars.
        $original = Carbon::create(2026, 8, 11, 14, 30, 0, 'Asia/Tehran');

        $roundTripped = $service->toJalali($original)->toCarbon();

        $this->assertTrue(
            $original->equalTo($roundTripped),
            "Gregorian {$original} → Jalali → {$roundTripped} must equal the original"
        );
    }

    public function test_format_then_parse_round_trips_a_date(): void
    {
        $service = app(JalaliDate::class);

        $gregorian = CarbonImmutable::create(2026, 5, 21, 0, 0, 0, 'Asia/Tehran');
        $formatted = $service->formatJalali($gregorian, 'Y/m/d', persianDigits: false);

        $parsed = $service->fromJalali($formatted, 'Y/m/d');

        $this->assertSame(
            $gregorian->format('Y-m-d'),
            $parsed->format('Y-m-d')
        );
    }

    public function test_jalali_format_is_correct_known_date(): void
    {
        // 2026-08-11 Gregorian == 1405/05/20 Jalali (a known anchor for the test).
        $service = app(JalaliDate::class);
        $g = CarbonImmutable::create(2026, 8, 11, 0, 0, 0, 'Asia/Tehran');

        $this->assertSame('1405/05/20', $service->formatJalali($g, 'Y/m/d', persianDigits: false));
    }

    public function test_to_persian_digits_converts_ascii_and_arabic(): void
    {
        $digits = app(PersianDigits::class);

        $this->assertSame('۵۰۰', $digits->toPersianDigits('500'));
        $this->assertSame('۵۰۰', $digits->toPersianDigits('٥٠٠')); // Arabic-Indic
        $this->assertSame('۵۰۰', $digits->toPersianDigits('۵۰۰')); // already Persian
    }

    public function test_normalize_to_ascii_is_idempotent(): void
    {
        $digits = app(PersianDigits::class);

        $persian = '۵۰۰ هزار تومن';
        $once = $digits->normalizePersianDigitsToAscii($persian);
        $twice = $digits->normalizePersianDigitsToAscii($once);

        $this->assertSame('500 هزار تومن', $once);
        $this->assertSame($once, $twice, 'normalizing ASCII output again must not change it');
    }

    public function test_normalize_accepts_mixed_digit_scripts(): void
    {
        $digits = app(PersianDigits::class);

        $mixed = 'مبلغ ۵۰۰ و ٢٥۰'; // Persian 500, Arabic-Indic 250
        $this->assertSame('مبلغ 500 و 250', $digits->normalizePersianDigitsToAscii($mixed));
    }

    public function test_format_amount_renders_persian_digits_with_separators(): void
    {
        $digits = app(PersianDigits::class);

        $this->assertSame('۵۰۰٬۰۰۰', str_replace(',', '٬', $digits->formatAmount(500000)));
        // The raw helper uses a comma separator; the assertion normalizes the glyph.
        $this->assertStringContainsString('۵۰۰', $digits->formatAmount(500000));
        $this->assertStringContainsString('۰۰۰', $digits->formatAmount(500000));
    }
}
