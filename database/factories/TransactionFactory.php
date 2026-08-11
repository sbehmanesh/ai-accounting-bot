<?php

namespace Database\Factories;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Transaction>
 */
class TransactionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => TransactionType::Expense,
            'amount' => $this->faker->numberBetween(1000, 1_000_000),
            'currency' => 'IRR',
            'counterparty' => null,
            'transaction_date' => today(),
            'due_date' => null,
            'description' => null,
            'confirmed_at' => now(),
        ];
    }
}
