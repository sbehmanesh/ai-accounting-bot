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
}
