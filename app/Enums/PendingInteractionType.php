<?php

namespace App\Enums;

/**
 * Kind of pending interaction awaiting a user answer (Decision 9).
 */
enum PendingInteractionType: string
{
    /** The system asked a clarifying question (missing/ambiguous info). */
    case Clarification = 'clarification';

    /** The system presented a confirm/edit/cancel keyboard for a proposed transaction. */
    case Confirmation = 'confirmation';

    /** The user tapped a field to edit; the system awaits that field's new value. */
    case Edit = 'edit';

    /** The user tapped a report search or custom report; the system awaits the description. */
    case AwaitingReport = 'awaiting_report';
}
