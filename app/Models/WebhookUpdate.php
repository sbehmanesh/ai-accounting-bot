<?php

namespace App\Models;

use App\Enums\Platform;
use Illuminate\Database\Eloquent\Model;

/**
 * Durable idempotency record for webhook updates (Decision 7).
 * A unique (platform, external_update_id) makes redelivery a no-op.
 */
class WebhookUpdate extends Model
{
    protected $fillable = [
        'platform',
        'external_update_id',
        'payload_hash',
        'processed_at',
    ];

    /** @var array<string, string|class-string> */
    protected $casts = [
        'platform' => Platform::class,
        'processed_at' => 'datetime',
    ];
}
