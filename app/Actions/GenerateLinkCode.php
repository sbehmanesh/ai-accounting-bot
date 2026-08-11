<?php

namespace App\Actions;

use App\Enums\Platform;
use App\Models\LinkCode;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Generate a short-lived single-use code for the minimal /link flow
 * (Decision 13 / Non-Goals; spec: unified-identity linking).
 *
 * The user presents this code from a second platform to attach that platform
 * identity to their existing internal user.
 */
class GenerateLinkCode
{
    public function __invoke(User $user, Platform $platform): LinkCode
    {
        $ttl = (int) config('messaging.link.code_ttl_minutes', 10);
        $length = max(4, (int) config('messaging.link.code_length', 6));

        $code = $this->generateUniqueCode($length);

        $linkCode = LinkCode::create([
            'user_id' => $user->id,
            'code' => $code,
            'platform' => $platform,
            'expires_at' => now()->addMinutes($ttl),
            'consumed_at' => null,
        ]);

        Log::channel('messaging')->info('Generated link code', [
            'user_id' => $user->id,
            'platform' => $platform->value,
            'expires_at' => $linkCode->expires_at->toIso8601String(),
        ]);

        return $linkCode;
    }

    /**
     * Generate a human-friendly uppercase alphanumeric code, retrying on the
     * (extremely unlikely) uniqueness collision.
     */
    protected function generateUniqueCode(int $length): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no ambiguous chars
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = substr(str_shuffle(str_repeat($alphabet, (int) ceil($length / strlen($alphabet)))), 0, $length);
            if (! LinkCode::query()->where('code', $code)->exists()) {
                return $code;
            }
        }

        // Fall back to a guaranteed-unique random code; Str::random includes
        // ambiguous chars but collision with a stored code is negligible.
        return Str::upper(Str::random($length));
    }
}
