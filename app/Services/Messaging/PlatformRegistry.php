<?php

namespace App\Services\Messaging;

use App\Domain\Messaging\Bale\BalePlatform;
use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\Telegram\TelegramPlatform;
use App\Enums\Platform;
use RuntimeException;

/**
 * Resolves the active {@see MessagingPlatform} for the current request (Decision 5;
 * spec: messaging-platforms "Domain is platform-agnostic").
 *
 * The webhook controller marks the platform for the route; domain code then asks
 * for the active platform without ever branching on it. Bound as a scoped service
 * so the active platform never leaks across concurrent requests.
 */
class PlatformRegistry
{
    private ?Platform $active = null;

    public function __construct(
        private readonly TelegramPlatform $telegram,
        private readonly BalePlatform $bale,
    ) {
    }

    /**
     * @return list<Platform>
     */
    public function all(): array
    {
        return [Platform::Telegram, Platform::Bale];
    }

    public function for(Platform $platform): MessagingPlatform
    {
        return match ($platform) {
            Platform::Telegram => $this->telegram,
            Platform::Bale => $this->bale,
        };
    }

    public function setActive(Platform $platform): void
    {
        $this->active = $platform;
    }

    public function active(): MessagingPlatform
    {
        return $this->for($this->activePlatform());
    }

    public function activePlatform(): Platform
    {
        return $this->active ?? throw new RuntimeException('No active messaging platform has been set for this request.');
    }
}
