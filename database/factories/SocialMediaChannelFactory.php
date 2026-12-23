<?php

namespace Database\Factories;

use App\Models\SocialMediaAccount;
use App\Models\SocialMediaChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialMediaChannel>
 */
class SocialMediaChannelFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $pageId = (string) fake()->unique()->numberBetween(100000, 999999);

        return [
            'platform' => SocialMediaAccount::PLATFORM_FACEBOOK,
            'external_id' => $pageId,
            'page_id' => $pageId,
            'name' => fake()->company(),
            'username' => fake()->userName(),
            'access_token' => 'page-token',
            'needs_reconnect' => false,
        ];
    }

    public function instagram(): static
    {
        return $this->state(fn (): array => [
            'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM,
            'external_id' => (string) fake()->unique()->numberBetween(1000000, 9999999),
        ]);
    }
}
