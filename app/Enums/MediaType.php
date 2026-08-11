<?php

namespace App\Enums;

/**
 * Kind of media handled by the generic Media abstraction (spec: media-handling).
 */
enum MediaType: string
{
    case Audio = 'audio';
    case Image = 'image';
}
