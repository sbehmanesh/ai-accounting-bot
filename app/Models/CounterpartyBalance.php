<?php

namespace App\Models;

use Database\Factories\CounterpartyBalanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lightweight per-counterparty running balance (Decision 13; spec:
 * transaction-confirmation balance scenario).
 */
class CounterpartyBalance extends Model
{
    /** @use HasFactory<CounterpartyBalanceFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'counterparty_name',
        'owed_to_user',
        'owed_by_user',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'owed_to_user' => 'integer',
        'owed_by_user' => 'integer',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
