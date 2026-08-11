<?php

namespace Database\Factories;

use App\Models\AiRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\AiRequest>
 */
class AiRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'openai-compatible',
            'model' => 'gpt-4o-mini',
            'request_type' => 'text',
            'latency_ms' => $this->faker->numberBetween(200, 4000),
            'success' => true,
            'prompt_tokens' => $this->faker->numberBetween(50, 800),
            'completion_tokens' => $this->faker->numberBetween(20, 400),
            'total_tokens' => $this->faker->numberBetween(70, 1200),
            'estimated_cost' => $this->faker->randomFloat(6, 0, 0.01),
            'error' => null,
        ];
    }
}
