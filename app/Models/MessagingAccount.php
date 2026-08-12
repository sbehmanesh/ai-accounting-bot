<?php

namespace App\Models;

use App\Enums\Platform;
use Database\Factories\MessagingAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A platform identity (Telegram/Bale) attached to an internal user.
 * Unique per (platform, external_user_id) (spec: unified-identity).
 */
class MessagingAccount extends Model
{
    /** @use HasFactory<MessagingAccountFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'platform',
        'external_user_id',
        'username',
        'display_name',
        'metadata',
    ];

    /** @var array<string, string|class-string> */
    protected $casts = [
        'platform' => Platform::class,
        'metadata' => 'array',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
