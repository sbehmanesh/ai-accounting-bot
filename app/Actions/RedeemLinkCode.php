<?php

namespace App\Actions;

use App\DTOs\RedeemLinkResult;
use App\Models\LinkCode;
use App\Models\MessagingAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Redeem a /link code, attaching the messaging account the user is currently
 * messaging from to the internal user that owns the code (Decision 13 / Non-Goals;
 * spec: unified-identity linking).
 *
 * The current account is re-parented to the code's user. The previous (typically
 * just-created, empty) internal user is removed only when it would otherwise be
 * left with no platform identity and no financial data — never silently merging
 * two accounts that carry real history (that richer UX is explicitly deferred).
 */
class RedeemLinkCode
{
    public function __invoke(MessagingAccount $currentAccount, string $code): RedeemLinkResult
    {
        /** @var LinkCode|null $linkCode */
        $linkCode = LinkCode::query()->where('code', $code)->first();

        if ($linkCode === null || ! $linkCode->isValid()) {
            Log::channel('messaging')->info('Rejected invalid/expired link code', [
                'platform' => $currentAccount->platform->value,
            ]);

            return RedeemLinkResult::invalid();
        }

        $targetUser = $linkCode->user;

        // Already the same person: nothing to attach.
        if ($currentAccount->user_id === $targetUser->id) {
            $this->consume($linkCode);

            return RedeemLinkResult::alreadyLinked($currentAccount);
        }

        $previousUserId = $currentAccount->user_id;

        DB::transaction(function () use ($currentAccount, $linkCode, $targetUser, $previousUserId): void {
            // Re-parent the messaging account onto the code's internal user.
            $currentAccount->user_id = $targetUser->id;
            $currentAccount->save();

            $linkCode->refresh();
            $this->consume($linkCode);

            $this->cleanupOrphanedUser($previousUserId);
        });

        Log::channel('messaging')->info('Linked platform identity via code', [
            'platform' => $currentAccount->platform->value,
            'user_id' => $targetUser->id,
        ]);

        // Reload so the model reflects its new owner.
        return RedeemLinkResult::linked($currentAccount->fresh());
    }

    protected function consume(LinkCode $linkCode): void
    {
        // Guard a double-redeem: only consume if still open.
        if ($linkCode->consumed_at === null) {
            $linkCode->consumed_at = now();
            $linkCode->save();
        }
    }

    /**
     * Remove the previous internal user only if it now has no platform identity
     * and carries no financial data; otherwise leave it intact (no silent merge).
     */
    protected function cleanupOrphanedUser(int $previousUserId): void
    {
        $orphan = User::find($previousUserId);

        if ($orphan === null) {
            return;
        }

        $hasIdentity = $orphan->messagingAccounts()->exists();
        $hasData = $orphan->transactions()->exists() || $orphan->counterpartyBalances()->exists();

        if (! $hasIdentity && ! $hasData) {
            $orphan->delete();
        }
    }
}
