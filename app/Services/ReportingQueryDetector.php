<?php

namespace App\Services;

/**
 * Detects deferred free-form reporting queries (Decision 13 / Non-Goals; spec:
 * transaction-confirmation "Reporting queries deferred").
 *
 * Reporting/aggregation questions ("این ماه چقدر خرج کردم؟") are explicitly out
 * of scope for this phase. Rather than route them through the AI (which would
 * invent an answer) or fail, they get a friendly "not yet available" Persian
 * reply. This detector is the clean extension point: a later phase swaps it for
 * a real reporting engine.
 */
class ReportingQueryDetector
{
    /**
     * Persian keyword fragments that signal a reporting rather than a recording
     * intent. Kept deliberately conservative so ordinary transaction messages
     * are not misclassified.
     */
    protected const FRAGMENTS = [
        'چقدر خرج',
        'چقدر دادم',
        'چقدر گرفتم',
        'چقدر درآورد',
        'گزارش',
        'آمار',
        'مجموع',
        'هزینه‌ها',
        'هزینه ها',
        'جمع کل',
        'مانده حساب',
        'این ماه',
        'ماه گذشته',
        'هفته گذشته',
        'امسال',
    ];

    public function isReportingQuery(?string $text): bool
    {
        if ($text === null || $text === '') {
            return false;
        }

        foreach (self::FRAGMENTS as $fragment) {
            if (mb_strpos($text, $fragment) !== false) {
                return true;
            }
        }

        return false;
    }
}
