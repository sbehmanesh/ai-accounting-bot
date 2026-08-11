<?php

namespace Database\Factories;

use App\Models\CounterpartyBalance;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\CounterpartyBalance>
 */
class CounterpartyBalanceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'counterparty_name' => $this->faker->name(),
            'owed_to_user' => 0,
            'owed_by_user' => 0,
        ];
    }
}
