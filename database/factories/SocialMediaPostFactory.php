<?php

namespace Database\Factories;

use App\Models\SocialMediaChannel;
use App\Models\SocialMediaPost;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialMediaPost>
 */
class SocialMediaPostFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'channel_id' => SocialMediaChannel::factory(),
            'state' => SocialMediaPost::STATE_QUEUE,
            'content' => fake()->sentence(),
            'media' => [],
            'publish_at' => now(),
        ];
    }
}
