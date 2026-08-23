<?php

namespace App\Models;

use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use Database\Factories\PendingInteractionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pending clarification or confirmation awaiting the user's next message
 * (Decision 9; spec: conversation-context). The opaque token is carried in
 * inline-keyboard callback_data so callbacks resolve back to this row.
 */
class PendingInteraction extends Model
{
    /** @use HasFactory<PendingInteractionFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'type',
        'status',
        'question',
        'partial_intent',
        'token',
        'pending_field',
        'message_id',
        'expires_at',
        'resolved_at',
    ];

    /** @var array<string, string|class-string> */
    protected $casts = [
        'type' => PendingInteractionType::class,
        'status' => PendingInteractionStatus::class,
        'partial_intent' => 'array',
        'expires_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether this interaction can still capture the user's next message.
     */
    public function isActive(): bool
    {
        return $this->status === PendingInteractionStatus::Active
            && $this->expires_at?->isFuture();
    }
}
