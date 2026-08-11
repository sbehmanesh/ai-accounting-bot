<?php

namespace App\Actions;

use App\DTOs\LinkResult;
use App\Enums\Platform;
use App\Models\MessagingAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Attach a platform identity to an internal user, refusing one already owned
 * by another internal user (spec: unified-identity "Connecting platform
 * identities"; "Link an already-owned identity").
 *
 * This is the general-purpose linking primitive. It never silently hijacks an
 * identity that already resolves to a different internal user — that path
 * returns {@see LinkResult::alreadyOwned()} so the caller can render the
 * Persian "already connected" message.
 */
class LinkPlatformIdentity
{
    public function __invoke(
        User $targetUser,
        Platform $platform,
        string $externalUserId,
        ?string $username = null,
        ?string $displayName = null,
    ): LinkResult {
        return DB::transaction(function () use ($targetUser, $platform, $externalUserId, $username, $displayName): LinkResult {
            /** @var MessagingAccount|null $account */
            $account = MessagingAccount::query()
                ->where('platform', $platform->value)
                ->where('external_user_id', $externalUserId)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                // Free identity — attach it to the target user.
                $account = MessagingAccount::create([
                    'user_id' => $targetUser->id,
                    'platform' => $platform,
                    'external_user_id' => $externalUserId,
                    'username' => $username,
                    'display_name' => $displayName,
                    'metadata' => [],
                ]);

                Log::channel('messaging')->info('Linked free platform identity', [
                    'platform' => $platform->value,
                    'user_id' => $targetUser->id,
                ]);

                return LinkResult::linked($account);
            }

            if ($account->user_id === $targetUser->id) {
                return LinkResult::alreadyLinked($account);
            }

            Log::channel('messaging')->warning('Refused link of already-owned platform identity', [
                'platform' => $platform->value,
                'target_user_id' => $targetUser->id,
                'owner_user_id' => $account->user_id,
            ]);

            return LinkResult::alreadyOwned();
        });
    }
}
