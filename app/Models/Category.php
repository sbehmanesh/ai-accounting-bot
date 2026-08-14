<?php

namespace App\Models;

use App\Enums\CategoryKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A seeded fixed-set category (Decision 5; spec: transaction-categorization).
 * Not user-owned and not user-editable — the set is seeded (idempotently) and
 * forms the closed vocabulary the AI layer proposes from and validators check
 * against.
 */
class Category extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'kind',
    ];

    /** @var array<string, class-string> */
    protected $casts = [
        'kind' => CategoryKind::class,
    ];

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfKind(Builder $query, CategoryKind $kind): Builder
    {
        return $query->where('kind', $kind->value);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeBySlug(Builder $query, string $slug): Builder
    {
        return $query->where('slug', $slug);
    }
}
