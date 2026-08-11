<?php

namespace Database\Factories;

use App\Enums\ConversationRole;
use App\Enums\Platform;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ConversationMessage>
 */
class ConversationMessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'user_id' => User::factory(),
            'platform' => Platform::Telegram,
            'role' => ConversationRole::User,
            'text_summary' => $this->faker->sentence(),
            'media_id' => null,
        ];
    }
}
