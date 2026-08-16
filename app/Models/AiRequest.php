<?php

namespace App\Models;

use Database\Factories\AiRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Telemetry for a single MultimodalAI call (Decision 11; spec: observability).
 * Token usage and estimated cost come from the SDK response + AiCostCalculator.
 */
class AiRequest extends Model
{
    /** @use HasFactory<AiRequestFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'provider',
        'model',
        'request_type',
        'latency_ms',
        'success',
        'prompt_tokens',
        'completion_tokens',
        'total_tokens',
        'estimated_cost',
        'error',
        'raw_response',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'latency_ms' => 'integer',
        'success' => 'boolean',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'total_tokens' => 'integer',
        'estimated_cost' => 'decimal:6',
        'raw_response' => 'json',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
