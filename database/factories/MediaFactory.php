<?php

namespace Database\Factories;

use App\Enums\MediaType;
use App\Enums\Platform;
use App\Models\Media;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Media>
 */
class MediaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'platform' => Platform::Telegram,
            'type' => MediaType::Audio,
            'mime_type' => 'audio/ogg',
            'size' => 1024,
            'duration' => 5,
            'external_file_id' => $this->faker->unique()->asciisafe(),
            'storage_path' => 'media-tmp/'.$this->faker->uuid().'.ogg',
            'metadata' => null,
        ];
    }

    public function image(): static
    {
        return $this->state(fn (array $a) => [
            'type' => MediaType::Image,
            'mime_type' => 'image/jpeg',
            'duration' => null,
        ]);
    }
}
