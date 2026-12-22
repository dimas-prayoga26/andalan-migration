<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\SocialMediaAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialMediaAccount>
 */
class SocialMediaAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $username = fake()->unique()->userName();

        return [
            'company_id' => Company::factory(),
            'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM,
            'account_name' => fake()->company(),
            'username' => $username,
            'url' => "https://www.instagram.com/{$username}",
            'is_active' => true,
        ];
    }
}
