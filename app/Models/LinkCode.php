<?php

namespace App\Models;

use Database\Factories\LinkCodeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Short-lived code for the minimal /link flow (spec: unified-identity linking).
 */
class LinkCode extends Model
{
    /** @use HasFactory<LinkCodeFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'code',
        'platform',
        'expires_at',
        'consumed_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isValid(): bool
    {
        return $this->consumed_at === null
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }
}
