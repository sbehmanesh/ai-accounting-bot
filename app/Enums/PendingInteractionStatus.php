<?php

namespace App\Enums;

/**
 * Lifecycle state of a pending interaction (Decision 9; spec: conversation-context).
 */
enum PendingInteractionStatus: string
{
    case Active = 'active';
    case Resolved = 'resolved';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Superseded = 'superseded';
}
