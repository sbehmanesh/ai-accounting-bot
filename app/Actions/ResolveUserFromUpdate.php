<?php

namespace App\Actions;

use App\Enums\Platform;
use App\Models\MessagingAccount;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Resolve an incoming update to exactly one internal user (Decision 4;
 * spec: unified-identity "Resolve incoming update to one internal user").
 *
 * First contact creates the internal user + messaging account atomically;
 * returning users are resolved to their existing identity with mutable
 * profile attributes (display name / username) refreshed in place — the
 * internal identity is never affected. Uniqueness is enforced by the
 * (platform, external_user_id) DB constraint; a concurrent first-contact
 * race is absorbed by re-resolving on a unique violation.
 */
class ResolveUserFromUpdate
{
    public function __invoke(
        Platform $platform,
        string $externalUserId,
        ?string $username = null,
        ?string $displayName = null,
    ): User {
        try {
            return $this->resolve($platform, $externalUserId, $username, $displayName);
        } catch (UniqueConstraintViolationException $e) {
            // Another worker won the first-contact race between our SELECT and
            // INSERT. The account now exists, so re-resolving takes the
            // returning-user path and the constraint can no longer fire.
            return $this->resolve($platform, $externalUserId, $username, $displayName);
        }
    }

    protected function resolve(
        Platform $platform,
        string $externalUserId,
        ?string $username,
        ?string $displayName,
    ): User {
        return DB::transaction(function () use ($platform, $externalUserId, $username, $displayName): User {
            /** @var MessagingAccount|null $account */
            $account = MessagingAccount::query()
                ->where('platform', $platform->value)
                ->where('external_user_id', $externalUserId)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                return $this->createIdentity($platform, $externalUserId, $username, $displayName);
            }

            // Returning user: refresh mutable display attributes only.
            $this->refreshProfile($account, $username, $displayName);

            return $account->user;
        });
    }

    protected function createIdentity(
        Platform $platform,
        string $externalUserId,
        ?string $username,
        ?string $displayName,
    ): User {
        $user = User::create([
            'name' => $displayName ?? $username,
        ]);

        MessagingAccount::create([
            'user_id' => $user->id,
            'platform' => $platform,
            'external_user_id' => $externalUserId,
            'username' => $username,
            'display_name' => $displayName,
            'metadata' => [],
        ]);

        Log::channel('messaging')->info('Created internal user for new platform identity', [
            'platform' => $platform->value,
            'user_id' => $user->id,
        ]);

        return $user;
    }

    /**
     * Update display name / username when the platform reports a change,
     * without touching the internal identity (spec: unified-identity metadata).
     */
    protected function refreshProfile(MessagingAccount $account, ?string $username, ?string $displayName): void
    {
        $changed = false;

        if ($this->isDifferent($username, $account->username)) {
            $account->username = $username;
            $changed = true;
        }

        if ($this->isDifferent($displayName, $account->display_name)) {
            $account->display_name = $displayName;
            $changed = true;
        }

        if ($changed) {
            $account->save();

            Log::channel('messaging')->info('Refreshed platform profile for returning user', [
                'platform' => $account->platform->value,
                'user_id' => $account->user_id,
            ]);
        }
    }

    private function isDifferent(?string $incoming, ?string $stored): bool
    {
        // Empty/null incoming values are treated as "not reported" — never clear
        // a known value based on an absent field.
        return $incoming !== null
            && $incoming !== ''
            && $incoming !== $stored;
    }
}
