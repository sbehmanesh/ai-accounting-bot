<?php

namespace Database\Factories;

use App\Enums\Platform;
use App\Models\MessagingAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\MessagingAccount>
 */
class MessagingAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'platform' => Platform::Telegram,
            'external_user_id' => (string) $this->faker->unique()->randomNumber(7),
            'username' => $this->faker->userName(),
            'display_name' => $this->faker->name(),
            'metadata' => null,
        ];
    }

    public function telegram(): static
    {
        return $this->state(fn (array $a) => ['platform' => Platform::Telegram]);
    }

    public function bale(): static
    {
        return $this->state(fn (array $a) => ['platform' => Platform::Bale]);
    }
}
