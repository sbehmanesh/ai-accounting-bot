<?php

namespace App\Enums;

/**
 * Why a report came back empty (spec: report-generation "empty and unknown
 * filter replies"). Every case has a corresponding Persian reply under
 * `messages.reporting.empty.*`; the reason is set by {@see \App\Services\Reports\ReportQuery}
 * so the renderer explains the result instead of showing a bare zero.
 */
enum ReportEmptyReason: string
{
    /** Filters matched nothing the user owns — suggest narrowing differently. */
    case NoMatches = 'no_matches';

    /** The model proposed a category outside the seeded set. */
    case UnknownCategory = 'unknown_category';

    /** The named counterparty has no relationship with the user. */
    case UnknownCounterparty = 'unknown_counterparty';

    /** Debt report over all counterparties with no outstanding balance rows. */
    case NoRelationship = 'no_relationship';
}
