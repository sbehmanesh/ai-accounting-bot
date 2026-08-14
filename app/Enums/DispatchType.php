<?php

namespace App\Enums;

/**
 * The dispatch classification outcome (Decision 1; spec: report-request-
 * extraction "Voice classified exactly like text").
 *
 * Exactly one of three: a message is either a transaction to record, a report
 * to generate, or something else (greetings, chit-chat, unsupported asks).
 */
enum DispatchType: string
{
    case Transaction = 'transaction';
    case Report = 'report';
    case Other = 'other';
}
