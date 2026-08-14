<?php

namespace Database\Factories;

use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use App\Models\PendingInteraction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PendingInteraction>
 */
class PendingInteractionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => PendingInteractionType::Clarification,
            'status' => PendingInteractionStatus::Active,
            'question' => 'کی پس میده؟',
            'partial_intent' => null,
            'token' => Str::random(24),
            'pending_field' => null,
            'expires_at' => now()->addMinutes(30),
            'resolved_at' => null,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (array $a) => [
            'status' => PendingInteractionStatus::Active,
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $a) => [
            'status' => PendingInteractionStatus::Active,
            'expires_at' => now()->subMinutes(60),
        ]);
    }

    public function confirmation(): static
    {
        return $this->state(fn (array $a) => [
            'type' => PendingInteractionType::Confirmation,
        ]);
    }

    public function edit(): static
    {
        return $this->state(fn (array $a) => [
            'type' => PendingInteractionType::Edit,
            'question' => 'مبلغ جدید رو بگو (به تومان).',
            'pending_field' => 'amount',
        ]);
    }
}
