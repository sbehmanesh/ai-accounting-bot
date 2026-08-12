<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Platform-independent internal user (spec: unified-identity).
 *
 * A real person is identified by this row alone. Platform identities live on
 * MessagingAccount rows attached here; nothing platform-specific is stored on
 * the user itself.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * Bot users have no password/email; those are nullable and never set by the
     * platform/AI pipelines. Platform and AI-derived data is never mass-assigned
     * here — it lives on its own models.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * @return HasMany<MessagingAccount, $this>
     */
    public function messagingAccounts(): HasMany
    {
        return $this->hasMany(MessagingAccount::class);
    }

    /**
     * @return HasMany<Conversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * @return HasMany<CounterpartyBalance, $this>
     */
    public function counterpartyBalances(): HasMany
    {
        return $this->hasMany(CounterpartyBalance::class);
    }

    /**
     * @return HasMany<Media, $this>
     */
    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }

    /**
     * @return HasMany<PendingInteraction, $this>
     */
    public function pendingInteractions(): HasMany
    {
        return $this->hasMany(PendingInteraction::class);
    }

    /**
     * @return HasMany<AiRequest, $this>
     */
    public function aiRequests(): HasMany
    {
        return $this->hasMany(AiRequest::class);
    }

    /**
     * @return HasMany<LinkCode, $this>
     */
    public function linkCodes(): HasMany
    {
        return $this->hasMany(LinkCode::class);
    }
}
