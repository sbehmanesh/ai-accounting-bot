<?php

namespace Database\Factories;

use App\Enums\Platform;
use App\Models\LinkCode;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\LinkCode>
 */
class LinkCodeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'code' => Str::upper(Str::random(6)),
            'platform' => Platform::Telegram,
            'expires_at' => now()->addMinutes(10),
            'consumed_at' => null,
        ];
    }
}
