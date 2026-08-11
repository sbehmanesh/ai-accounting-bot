<?php

namespace App\Enums;

/**
 * Authoring role of a stored conversation message (spec: conversation-context).
 */
enum ConversationRole: string
{
    case User = 'user';
    case Assistant = 'assistant';
}
