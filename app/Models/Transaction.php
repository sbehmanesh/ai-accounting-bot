<?php

namespace App\Models;

use App\Enums\TransactionType;
use Database\Factories\TransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * A financial event, persisted only by Laravel actions after validation +
 * confirmation (Decision 13; spec: transaction-confirmation). Never written by AI.
 */
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'currency',
        'counterparty',
        'category_id',
        'transaction_date',
        'due_date',
        'description',
        'pending_interaction_id',
        'confirmed_at',
    ];

    /** @var array<string, string|class-string> */
    protected $casts = [
        'type' => TransactionType::class,
        'amount' => 'integer',
        'category_id' => 'integer',
        'transaction_date' => 'date',
        'due_date' => 'date',
        'confirmed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Nullable — pre-categorization rows and uncategorized transactions have no
     * category and render «بدون دسته» (Decision 5).
     *
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
